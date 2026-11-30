#!/usr/bin/env python3
"""Install the development updater on an initialized appliance."""
import argparse
import fcntl
import hashlib
import json
import os
from pathlib import Path
import shutil
import subprocess
import tempfile
import time

FILES = {
    **{'appliance/' + name + '.sh': 'usr/local/sbin/testbench-' + name for name in ('start', 'console')},
    **{'appliance/' + name: 'usr/lib/testbench-release/' + name for name in ('update.py', 'feed.py', 'debug-logs.py', 'cups-sync.py')},
    **{'release/' + name: 'usr/lib/testbench-release/' + name for name in ('contract.py', 'build.py', 'notices.py')},
    **{'appliance/' + name: 'etc/systemd/system/' + name for name in (
        'testbench-update.service', 'testbench-update.timer',
        'testbench-cups-sync.service', 'testbench-cups-sync.path',
    )},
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
    contents = {destination: ((source / name).read_bytes(), 0o755 if destination.startswith('usr/local/sbin/') else 0o644) for name, destination in FILES.items()}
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
    print('Checks run every 15 minutes. Existing application data is unchanged.')


if __name__ == '__main__':
    main()
