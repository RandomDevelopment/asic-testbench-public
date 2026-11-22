#!/usr/bin/env python3
"""Install the updater and optionally connect owner-supplied release access. Preserve application data."""
import argparse
import fcntl
import hashlib
import json
import os
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile
import time

FILES = {
    **{'appliance/' + name + '.sh': 'usr/local/sbin/testbench-' + name for name in ('start', 'console')},
    **{'appliance/' + name: 'usr/lib/testbench-release/' + name for name in ('update.py', 'feed.py')},
    **{'release/' + name: 'usr/lib/testbench-release/' + name for name in ('contract.py', 'build.py', 'candidate.py', 'build-lock.json')},
    **{'appliance/' + name: 'etc/systemd/system/' + name for name in ('testbench-update.service', 'testbench-update.timer')},
}


def connection_files(source, directory, destination):
    sys.path.insert(0, str(source / 'release'))
    sys.path.insert(0, str(source / 'appliance'))
    from contract import canonical, decode, digest, exact, integer, public_key_id, require
    from candidate import https_identifier
    from build import read_lock
    from feed import read_token

    metadata = directory.stat()
    require(not directory.is_symlink() and directory.is_dir() and metadata.st_uid == os.geteuid() and metadata.st_mode & 0o077 == 0)
    names = {'trusted-keys.json', 'policy.json', 'github-read-token'}
    require({path.name for path in directory.iterdir()} == names)
    require(all((directory / name).is_file() and not (directory / name).is_symlink() for name in names))
    for name in ('trusted-keys.json', 'policy.json'):
        metadata = (directory / name).stat()
        require(metadata.st_uid == os.geteuid() and metadata.st_mode & 0o022 == 0 and 0 < metadata.st_size <= 1024 * 1024)
    keys_raw = (directory / 'trusted-keys.json').read_bytes()
    keys = decode(keys_raw)
    require(isinstance(keys, dict) and bool(keys))
    current = False
    now = int(time.time())
    for identity, key in keys.items():
        exact(key, {'public_key', 'not_before', 'expires_at', 'revoked'})
        integer(key['not_before']); integer(key['expires_at'])
        require(public_key_id(key['public_key']) == identity and type(key['revoked']) is bool and key['not_before'] < key['expires_at'])
        current |= not key['revoked'] and key['not_before'] <= now < key['expires_at']
    require(current)
    policy_raw = (directory / 'policy.json').read_bytes()
    policy = decode(policy_raw)
    exact(policy, {'builder_id', 'revoked_digests'})
    https_identifier(policy['builder_id'])
    require(isinstance(policy['revoked_digests'], list))
    for value in policy['revoked_digests']: digest(value)
    lock = source / 'release/build-lock.json'
    read_lock(lock)
    token = read_token(directory / 'github-read-token')
    return {
        'trusted-keys.json': keys_raw, 'policy.json': policy_raw, 'build-lock.json': lock.read_bytes(),
        'github-read-token': token.encode('ascii'),
        'feed.json': canonical({'release_tag': 'development', 'automatic': True, 'token_file': str(destination / 'github-read-token')}),
    }


def install_files(source, root, instance, connect=None):
    if not all((instance / name).is_file() for name in ('instance.env', 'compose.json', 'update-status.json')):
        raise ValueError('Existing initialized appliance instance required')
    expected = json.loads((source / 'checksums.json').read_bytes())
    if set(expected) != set(FILES):
        raise ValueError('Incomplete updater kit')
    for name in FILES:
        path = source / name
        if path.is_symlink() or not path.is_file() or hashlib.sha256(path.read_bytes()).hexdigest() != expected[name]:
            raise ValueError('Updater kit checksum mismatch')
    contents = {destination: ((source / name).read_bytes(), 0o755 if destination.startswith('usr/local/sbin/') else 0o644) for name, destination in FILES.items()}
    if connect is not None:
        destination = root / 'etc/testbench-release'
        if destination.is_symlink() or destination.exists() and (not destination.is_dir() or any(destination.iterdir())):
            raise ValueError('Existing release configuration retained; connect requires an empty configuration directory')
        if destination.exists() and (destination.stat().st_uid != os.geteuid() or destination.stat().st_mode & 0o022):
            raise ValueError('Release configuration directory must belong to the installer account and not be writable by others')
        connection = connection_files(source, connect, destination)
        contents.update({'etc/testbench-release/' + name: (raw, 0o600) for name, raw in connection.items()})
    backup = instance / 'updater-recovery' / str(time.time_ns())
    backup.mkdir(mode=0o700, parents=True)
    changed = []
    try:
        for destination, (raw, mode) in contents.items():
            target = root / destination
            target.parent.mkdir(mode=0o700, parents=True, exist_ok=True)
            if target.exists():
                saved = backup / destination
                saved.parent.mkdir(parents=True, exist_ok=True)
                shutil.copy2(target, saved)
            changed.append(destination)
            with tempfile.NamedTemporaryFile(dir=target.parent, prefix='.testbench-updater-', delete=False) as stream:
                temporary = Path(stream.name)
                try:
                    stream.write(raw)
                    stream.flush()
                    os.fchmod(stream.fileno(), mode)
                    os.fsync(stream.fileno())
                    os.replace(temporary, target)
                finally:
                    temporary.unlink(missing_ok=True)
    except Exception:
        for destination in changed:
            target = root / destination
            saved = backup / destination
            if saved.exists():
                shutil.copy2(saved, target)
            else:
                target.unlink(missing_ok=True)
        raise
    return backup


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--source', type=Path, default=Path(__file__).resolve().parent)
    parser.add_argument('--connect', type=Path, help='Private owner-approved directory containing trusted-keys.json, policy.json and github-read-token; never overwrites existing release configuration')
    args = parser.parse_args()
    if os.geteuid() != 0 or not Path('/opt/testbench/compose.json').is_file():
        raise SystemExit('Run as root inside the assigned ASIC Testbench appliance')
    instance = Path('/var/lib/testbench/instance')
    with (instance / 'updater.lock').open('a') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        recovery = install_files(args.source, Path('/'), instance, connect=args.connect)
    subprocess.run(['systemctl', 'daemon-reload'], check=True)
    subprocess.run(['systemctl', 'enable', '--now', 'testbench-update.timer'], check=True)
    print('Updater installed. Prior helper files retained at ' + str(recovery))
    print('Checks run every 15 minutes. Existing application data is unchanged.')
    print('Owner-provided release access installed. The next timer check verifies the published release.' if args.connect else 'Existing release configuration is unchanged. Use --connect with approved release access for the first connection.')


if __name__ == '__main__':
    main()
