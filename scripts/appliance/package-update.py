#!/usr/bin/env python3
"""Package a verified signed candidate or a one-time updater kit. No signing or publication."""
import argparse
import hashlib
import importlib.util
import json
from pathlib import Path
import shutil
import sys
import tarfile
import time

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(Path(__file__).resolve().parent))


def checksum(path):
    with path.open('rb') as stream:
        return hashlib.file_digest(stream, 'sha256').hexdigest()


def kit(output):
    spec = importlib.util.spec_from_file_location('installer', ROOT / 'scripts/appliance/install-updater.py')
    installer = importlib.util.module_from_spec(spec); spec.loader.exec_module(installer)
    output.mkdir(mode=0o700, parents=True, exist_ok=False)
    for name in installer.FILES:
        target = output / name
        target.parent.mkdir(parents=True, exist_ok=True)
        shutil.copyfile(ROOT / 'scripts' / name, target)
    shutil.copyfile(ROOT / 'scripts/appliance/install-updater.py', output / 'install.py')
    (output / 'checksums.json').write_text(json.dumps({name: checksum(output / name) for name in installer.FILES}, indent=2) + '\n')
    (output / 'INSTALL.txt').write_text('Run only inside the assigned ASIC Testbench guest after confirming its identity and dev.3-or-later installation.\nVerify the externally supplied archive checksum, extract into a private directory, then run: python3 install.py\nExisting application/data/trust files are preserved. Timer checks every 15 minutes.\nFor the first release connection, use: python3 install.py --connect /root/approved-update-access\nThat separately supplied, owner-approved directory must be private and contain only trusted-keys.json, policy.json and github-read-token. The token must be a private, regular owner-only file. Public key fingerprints, lifetimes, builder policy, revocations and the kit build lock are checked before installation. Existing release configuration is never overwritten. The kit supplies feed.json and the reviewed build lock. It contains no keys or credential. No private signing key belongs on the VM. This validates configuration only, not publication or credential scope.\nThe kit includes the corrected startup helper. It does not restart the application or upgrade its images. After the current dev.3-or-later upgrade and guest identity/idle/safety checks, the guest operator can restart testbench.service to apply missing appliance configuration and clear caches. Existing protected accounts remain protected.\nSee the automatic-update guide for approved release publication, independent trust and the required private-repository read credential.\n')
    archive = output.with_suffix('.tar.gz')
    with tarfile.open(archive, 'w:gz', dereference=True) as target:
        for path in sorted(output.rglob('*')):
            if path.is_file(): target.add(path, arcname=str(path.relative_to(output)))
    archive.with_suffix(archive.suffix + '.sha256').write_text(checksum(archive) + '  ' + archive.name + '\n')
    return archive


def release(candidate, trust, output, installed_version):
    from update import verify_candidate
    from feed import PACKAGE_FILES
    manifest = verify_candidate(candidate, trust, {'version': installed_version, 'sequence': 0}, int(time.time()))
    output.mkdir(mode=0o700, parents=True, exist_ok=False)
    shutil.copyfile(candidate / 'envelope.json', output / 'envelope.json')
    with tarfile.open(output / 'testbench-update.tar.gz', 'w:gz', dereference=True) as target:
        for name in sorted(PACKAGE_FILES):
            target.add(candidate / name, arcname=name)
    (output / 'SHA256SUMS').write_text(''.join(checksum(output / name) + '  ' + name + '\n' for name in ('envelope.json', 'testbench-update.tar.gz')))
    (output / 'PUBLICATION.txt').write_text('Prepared destination: private RandomDevelopment/asic-testbench GitHub release, tag development, prerelease.\nVersion: ' + manifest['version'] + '\nSource: ' + manifest['source_sha'] + '\nAssets: envelope.json and testbench-update.tar.gz. Publish both as a complete release.\nPublication/signing/source/CI approval is still required. Successful packaging does not approve any release or synthetic test evidence.\n')
    return output


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--output', type=Path, required=True)
    parser.add_argument('--kit', action='store_true')
    parser.add_argument('--candidate', type=Path)
    parser.add_argument('--trust', type=Path)
    parser.add_argument('--installed-version')
    args = parser.parse_args()
    if args.kit:
        print(kit(args.output))
    else:
        if not all((args.candidate, args.trust, args.installed_version)):
            parser.error('release packaging requires candidate, trust and installed-version')
        print(release(args.candidate, args.trust, args.output, args.installed_version))


if __name__ == '__main__':
    main()
