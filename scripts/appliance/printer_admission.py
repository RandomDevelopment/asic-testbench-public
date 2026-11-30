"""Check the host package boundary before enabling the managed CUPS bridge."""
from pathlib import Path


CUPS_VERSION = '2.4.10-3+deb13u2+testbench1'


def patched_cups(root=Path('/')):
    try:
        status = (root / 'var/lib/dpkg/status').read_text()
    except OSError:
        return False
    installed = set()
    for block in status.split('\n\n'):
        if ('\nStatus: install ok installed\n' in block
                and f'\nVersion: {CUPS_VERSION}\n' in block):
            package = block.split('\n', 1)[0].removeprefix('Package: ')
            installed.add(package)
    return {'cups-daemon', 'libcups2t64'} <= installed
