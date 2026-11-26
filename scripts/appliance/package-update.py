#!/usr/bin/env python3
"""Package a development OCI image or the one-time appliance updater kit."""
import argparse
import hashlib
import importlib.util
import json
from pathlib import Path
import shutil
import re
import subprocess
import sys
import tarfile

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
    (output / 'INSTALL.txt').write_text(
        'Confirm the assigned appliance and verify the supplied archive checksum before extraction.\n'
        'Run python3 install.py as root in an initialized appliance. This installs the helpers and timer.\n'
        'See the automatic-update guide for the compatible application baseline and opt-in control.\n'
    )
    archive = output.with_suffix('.tar.gz')
    with tarfile.open(archive, 'w:gz', dereference=True) as target:
        for path in sorted(output.rglob('*')):
            if path.is_file(): target.add(path, arcname=str(path.relative_to(output)))
    archive.with_suffix(archive.suffix + '.sha256').write_text(checksum(archive) + '  ' + archive.name + '\n')
    return archive


def release(image, output, revision, sequence, source=ROOT):
    from update import canonical, normalized_oci, verify_manifest
    from build import inspect_payload
    from feed import MAX_PACKAGE, MAX_UNPACKED, ASSET_NAME, require

    version = re.search(r"'version' => '([^']+)'", (source / 'config/development.php').read_text())[1]
    migrations = hashlib.sha256()
    for path in sorted((source / 'database/migrations').glob('*.php')):
        migrations.update((path.name + checksum(path)).encode())
    require(image.stat().st_size <= MAX_UNPACKED - 1024 * 1024)
    image_digest = normalized_oci(image)
    inspect_payload(image)
    manifest = canonical({'schema_version': 1, 'source_sha': revision, 'sequence': sequence, 'version': version,
                          'image_sha256': image_digest.removeprefix('sha256:'),
                          'migrations_sha256': migrations.hexdigest()})
    verify_manifest(manifest)
    name = f'testbench-update-{sequence}-{revision}.tar.gz'
    require(ASSET_NAME.fullmatch(name))
    output.mkdir(mode=0o700, parents=True, exist_ok=False)
    (output / 'manifest.json').write_bytes(manifest)
    bundle = output / name
    with tarfile.open(bundle, 'w:gz', compresslevel=1) as target:
        target.add(output / 'manifest.json', arcname='manifest.json')
        target.add(image, arcname='web.oci')
    (output / 'manifest.json').unlink()
    require(bundle.stat().st_size <= MAX_PACKAGE)
    print(f'Packaged {revision} as {name}, SHA-256 {checksum(bundle)}')
    return bundle


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--output', type=Path, required=True)
    mode = parser.add_mutually_exclusive_group(required=True)
    mode.add_argument('--kit', action='store_true')
    mode.add_argument('--image', type=Path)
    parser.add_argument('--revision')
    args = parser.parse_args()
    if args.kit:
        print(kit(args.output))
    else:
        head = subprocess.check_output(['git', '-C', ROOT, 'rev-parse', 'HEAD'], text=True).strip()
        if head != args.revision:
            parser.error('release packaging requires the exact checked-out revision')
        sequence = int(subprocess.check_output(['git', '-C', ROOT, 'rev-list', '--first-parent', '--count', head]))
        print(release(args.image, args.output, head, sequence))


if __name__ == '__main__':
    main()
