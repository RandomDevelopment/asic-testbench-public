#!/usr/bin/env python3
"""Install the updater into an existing appliance. Never replaces application data or trust."""
import argparse
import fcntl
import hashlib
import json
import os
from pathlib import Path
import shutil
import subprocess
import time

FILES = {
    **{'appliance/' + name + '.sh': 'usr/local/sbin/testbench-' + name for name in ('start', 'console')},
    **{'appliance/' + name: 'usr/lib/testbench-release/' + name for name in ('update.py', 'feed.py')},
    **{'release/' + name: 'usr/lib/testbench-release/' + name for name in ('contract.py', 'build.py', 'candidate.py', 'build-lock.json')},
    **{'appliance/' + name: 'etc/systemd/system/' + name for name in ('testbench-update.service', 'testbench-update.timer')},
}


def install_files(source, root, instance):
    if not all((instance / name).is_file() for name in ('instance.env', 'compose.json', 'update-status.json')):
        raise ValueError('Existing initialized appliance instance required')
    expected = json.loads((source / 'checksums.json').read_bytes())
    if set(expected) != set(FILES):
        raise ValueError('Incomplete updater kit')
    for name in FILES:
        path = source / name
        if path.is_symlink() or not path.is_file() or hashlib.sha256(path.read_bytes()).hexdigest() != expected[name]:
            raise ValueError('Updater kit checksum mismatch')
    backup = instance / 'updater-recovery' / str(time.time_ns())
    backup.mkdir(mode=0o700, parents=True)
    changed = []
    try:
        for name, destination in FILES.items():
            target = root / destination
            target.parent.mkdir(parents=True, exist_ok=True)
            if target.exists():
                saved = backup / destination
                saved.parent.mkdir(parents=True, exist_ok=True)
                shutil.copyfile(target, saved)
            changed.append(destination)
            temporary = target.with_suffix(target.suffix + '.updater-new')
            shutil.copyfile(source / name, temporary)
            temporary.chmod(0o755 if destination.startswith('usr/local/sbin/') else 0o644)
            os.replace(temporary, target)
    except Exception:
        for destination in changed:
            target = root / destination
            saved = backup / destination
            if saved.exists():
                shutil.copyfile(saved, target)
            else:
                target.unlink(missing_ok=True)
        raise
    return backup


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--source', type=Path, default=Path(__file__).resolve().parent)
    args = parser.parse_args()
    if os.geteuid() != 0 or not Path('/opt/testbench/compose.json').is_file():
        raise SystemExit('Run as root inside the assigned ASIC Testbench appliance')
    instance = Path('/var/lib/testbench/instance')
    with (instance / 'updater.lock').open('a') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        recovery = install_files(args.source, Path('/'), instance)
        subprocess.run(['systemctl', 'daemon-reload'], check=True)
        subprocess.run(['systemctl', 'enable', '--now', 'testbench-update.timer'], check=True)
    print('Updater installed. Prior helper files retained at ' + str(recovery))
    print('Checks run every 15 minutes. Existing data and release credentials are unchanged.')


if __name__ == '__main__':
    main()
