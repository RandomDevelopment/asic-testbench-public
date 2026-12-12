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
    files = installer.FILES | installer.POLICY_FILES
    for name in files:
        target = output / name
        target.parent.mkdir(parents=True, exist_ok=True)
        shutil.copyfile(installer.kit_source(ROOT, name), target)
    shutil.copyfile(ROOT / 'scripts/appliance/install-updater.py', output / 'install.py')
    (output / 'checksums.json').write_text(json.dumps({name: checksum(output / name) for name in files}, indent=2) + '\n')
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


def release(image, output, revision, sequence, source=ROOT, *, observation_image=None, proxy_image=None):
    from update import HOST_ADMISSION, canonical, normalized_oci, verify_manifest
    from build import inspect_payload, render_notices
    from feed import MAX_PACKAGE, MAX_UNPACKED, ASSET_NAME, require

    require((observation_image is None) == (proxy_image is None))
    oci_files = [('web', 'web.oci', image)]
    if observation_image is not None:
        oci_files.extend([
            ('observation-agent', 'observation-agent.oci', observation_image),
            ('proxy', 'proxy.oci', proxy_image),
        ])
    version = re.search(r"'version' => '([^']+)'", (source / 'config/development.php').read_text())[1]
    migrations = hashlib.sha256()
    migration_hashes = {}
    for path in sorted((source / 'database/migrations').glob('*.php')):
        file_hash = checksum(path)
        migration_hashes[path.name] = file_hash
        migrations.update((path.name + file_hash).encode())
    policy_path = source / 'config/automatic-update-migrations.json'
    if observation_image is not None:
        require(policy_path.exists() and not policy_path.is_symlink() and policy_path.is_file())
    if policy_path.exists() or policy_path.is_symlink():
        require(not policy_path.is_symlink() and policy_path.is_file())
        policy = json.loads(policy_path.read_bytes())
        require(isinstance(policy, dict) and set(policy) == {'schema_version', 'migrations'})
        require(type(policy['schema_version']) is int and policy['schema_version'] == 1)
        entries = policy['migrations']
        require(isinstance(entries, dict) and set(entries) == set(migration_hashes))
        for name, file_hash in migration_hashes.items():
            entry = entries[name]
            require(isinstance(entry, dict) and set(entry) == {'sha256', 'classification'})
            require(entry['sha256'] == file_hash and entry['classification'] in ('additive', 'manual_only'))
    require(sum(path.stat().st_size for _, _, path in oci_files) <= MAX_UNPACKED - 1024 * 1024)
    digests = {}
    for role, _, path in oci_files:
        digests[role] = normalized_oci(path).removeprefix('sha256:')
        inspect_payload(path, notices=render_notices(source) if role == 'observation-agent' else None)
    manifest_data = {
        'schema_version': 3,
        'host_admission': HOST_ADMISSION,
        'source_sha': revision,
        'sequence': sequence,
        'version': version,
        'image_sha256': digests['web'],
        'migrations_sha256': migrations.hexdigest(),
    }
    if observation_image is not None:
        manifest_data['images'] = {
            'web': digests['web'],
            'observation-agent': digests['observation-agent'],
            'proxy': digests['proxy'],
        }
    manifest = canonical(manifest_data)
    verify_manifest(manifest)
    name = f'testbench-update-{sequence}-{revision}.tar.gz'
    require(ASSET_NAME.fullmatch(name))
    output.mkdir(mode=0o700, parents=True, exist_ok=False)
    (output / 'manifest.json').write_bytes(manifest)
    bundle = output / name
    with tarfile.open(bundle, 'w:gz', compresslevel=1) as target:
        target.add(output / 'manifest.json', arcname='manifest.json')
        for _, arcname, path in oci_files:
            target.add(path, arcname=arcname)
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
    parser.add_argument('--observation-image', type=Path)
    parser.add_argument('--proxy-image', type=Path)
    parser.add_argument('--revision')
    args = parser.parse_args()
    if args.kit:
        if args.observation_image is not None or args.proxy_image is not None:
            parser.error('--observation-image and --proxy-image are disallowed with --kit')
        print(kit(args.output))
    else:
        if (args.observation_image is None) != (args.proxy_image is None):
            parser.error('--observation-image and --proxy-image must be provided together')
        head = subprocess.check_output(['git', '-C', ROOT, 'rev-parse', 'HEAD'], text=True).strip()
        if head != args.revision:
            parser.error('release packaging requires the exact checked-out revision')
        sequence = int(subprocess.check_output(['git', '-C', ROOT, 'rev-list', '--first-parent', '--count', head]))
        print(release(args.image, args.output, head, sequence,
                      observation_image=args.observation_image, proxy_image=args.proxy_image))


if __name__ == '__main__':
    main()
