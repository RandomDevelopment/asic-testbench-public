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
    recipe = recipe[:recipe.index('RUN find /rootfs')].replace('--include=', '--include=grub-pc,')
    extra = 'RUN rm -f /rootfs/etc/resolv.conf && cp /etc/resolv.conf /rootfs/etc/resolv.conf && chroot /rootfs apt-get -o Acquire::http::Timeout=20 -o Acquire::Retries=1 -o Acquire::http::Pipeline-Depth=0 update && chroot /rootfs apt-get -o Acquire::http::Timeout=20 -o Acquire::Retries=1 -o Acquire::http::Pipeline-Depth=0 install -y --no-install-recommends docker-cli e2fsprogs && chroot /rootfs apt-get -o Acquire::http::Timeout=20 -o Acquire::Retries=1 -o Acquire::http::Pipeline-Depth=0 clean\n'
    recipe = recipe.replace('RUN python3 /opt/testbench-release/bootstrap.py prepare-rootfs --root /rootfs', extra + 'RUN python3 /opt/testbench-release/bootstrap.py prepare-rootfs --root /rootfs')
    recipe += 'RUN tar -C /rootfs -cf /output/rootfs.tar . && cp -L /rootfs/vmlinuz /output/vmlinuz && cp -L /rootfs/initrd.img /output/initrd.img\nFROM scratch\nCOPY --from=0 /output/ /\n'
    (context / 'Dockerfile').write_text(recipe)
    subprocess.run(['docker', 'buildx', 'build', '--platform', 'linux/amd64', '--output', 'type=local,dest=' + str(args.output.resolve()), str(context)], check=True)
    evidence = {'definition': definition, 'recipe_sha256': hashlib.sha256(recipe.encode()).hexdigest(), 'development_exception': 'grub-pc and dependencies resolve from the same signed snapshot; initial application images are bundled separately', 'reproducibility_tested': False}
    (args.output / 'definition.json').write_text(json.dumps(evidence, indent=2))
