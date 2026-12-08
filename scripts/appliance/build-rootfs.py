#!/usr/bin/env python3
"""Export the existing pinned Debian bootstrap with BIOS tools for the development OVA."""
import argparse
import hashlib
import json
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / 'scripts/release'))
import bootstrap

parser = argparse.ArgumentParser()
parser.add_argument('--output', type=Path, required=True)
args = parser.parse_args()
if args.output.exists():
    raise SystemExit('Output must not exist')
definition = bootstrap.load_definition(ROOT / 'scripts/release/bootstrap.json')
with tempfile.TemporaryDirectory(prefix='asic-mvp-debian-') as temporary:
    context = Path(temporary)
    shutil.copytree(ROOT / 'scripts/release', context / 'scripts/release', ignore=shutil.ignore_patterns('__pycache__'))
    recipe = bootstrap.build_definition(definition)
    recipe = recipe[:recipe.index('RUN find /rootfs')].replace('--include=', '--include=grub-pc,docker-cli,e2fsprogs,cups,cups-client,cups-filters,avahi-daemon,avahi-utils,iproute2,python3-cups,php8.4-cli,')
    recipe += '''RUN sed -n 's/^deb /deb-src /p' /etc/apt/sources.list > /etc/apt/sources.list.d/cups-source.list \\
 && apt-get update && apt-get install -y --no-install-recommends build-essential \\
 && apt-get build-dep -y cups
RUN mkdir /tmp/testbench-cups && cd /tmp/testbench-cups && apt-get source cups=2.4.10-3+deb13u2
COPY cups-destination.patch cups-destination.h /tmp/testbench-cups/
RUN cd /tmp/testbench-cups/cups-2.4.10 && patch --fuzz=0 -p1 < ../cups-destination.patch \\
 && cp ../cups-destination.h cups/testbench-destination.h \\
 && sed -i '/^ httpCopyCredentials@Base /a\\ httpCreateTestbenchPrinter@Base 2.4.10-3+deb13u2+testbench1' debian/libcups2t64.symbols \\
 && printf '%s\\n' 'cups (2.4.10-3+deb13u2+testbench1) trixie; urgency=medium' '' \\
      '  * Enforce Testbench printer destination admission.' '' \\
      ' -- ASIC Testbench <build@asic-testbench.invalid>  Thu, 01 Oct 2026 00:00:00 +0000' '' \\
      > /tmp/testbench-cups/changelog \\
 && cat debian/changelog >> /tmp/testbench-cups/changelog \\
 && cp /tmp/testbench-cups/changelog debian/changelog \\
 && DEB_BUILD_OPTIONS=nocheck dpkg-buildpackage -us -uc -b \\
 && for package in ../*.deb; do name=$(dpkg-deb -f "$package" Package); \\
      if chroot /rootfs dpkg-query -W "$name" >/dev/null 2>&1; then cp "$package" /rootfs/tmp/; fi; done \\
 && chroot /rootfs sh -c 'dpkg -i /tmp/*+testbench1_*.deb && rm /tmp/*+testbench1_*.deb'
'''
    for source in ('cups-destination.patch', 'cups-destination.h'):
        shutil.copyfile(ROOT / 'scripts/appliance' / source, context / source)
    recipe += 'RUN python3 /opt/testbench-release/bootstrap.py inventory --root /rootfs --output /output/bootstrap.spdx.json\n'
    recipe += 'RUN tar -C /rootfs -cf /output/rootfs.tar . && cp -L /rootfs/vmlinuz /output/vmlinuz && cp -L /rootfs/initrd.img /output/initrd.img\nFROM scratch\nCOPY --from=0 /output/ /\n'
    (context / 'Dockerfile').write_text(recipe)
    subprocess.run(['docker', 'buildx', 'build', '--platform', 'linux/amd64', '--output', 'type=local,dest=' + str(args.output.resolve()), str(context)], check=True)
    evidence = {'definition': definition, 'recipe_sha256': hashlib.sha256(recipe.encode()).hexdigest(), 'development_exception': 'BIOS, Docker CLI, CUPS, Avahi, iproute2, Python CUPS bindings, PHP CLI and their dependencies resolve from the same signed snapshot. CUPS includes the repository destination-admission patch.', 'cups_patch_sha256': {name: hashlib.sha256((ROOT / 'scripts/appliance' / name).read_bytes()).hexdigest() for name in ('cups-destination.patch', 'cups-destination.h')}, 'reproducibility_tested': False}
    (args.output / 'definition.json').write_text(json.dumps(evidence, indent=2))
