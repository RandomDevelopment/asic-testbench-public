"""Select infrastructure scenarios from exact changed paths, defaulting to full coverage."""
import argparse
import copy
import fnmatch
import json
from pathlib import Path, PurePosixPath


def changed_paths(path):
    paths = path.read_bytes().decode('utf-8').split('\0')
    if paths[-1] != '':
        raise ValueError('changed paths must be NUL terminated')
    return paths[:-1]


def select_plan(plan, paths=None):
    # Application inputs also affect the production image and proxy probes.
    safe = ('tests/Database/*', 'tests/Feature/*', 'tests/Unit/*', 'docs/*')
    guards = ('tests/Unit/TestDatabaseGuardTest.php', 'tests/Unit/QualityPolicyTest.php',
              'tests/Database/DatabaseLifecycleTest.php', 'tests/Database/CoordinationTest.php')
    if paths and all(path not in guards and not path.startswith('/') and
                     '..' not in PurePosixPath(path).parts and
                     (('/' not in path and path.endswith('.md')) or
                      any(fnmatch.fnmatchcase(path, pattern) for pattern in safe))
                     for path in paths):
        plan = copy.deepcopy(plan)
        plan['tasks'] = [task for task in plan['tasks']
                         if task['id'] not in ('containers', 'lifecycle')]
    return plan


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--changes', type=Path)
    args = parser.parse_args()
    paths = changed_paths(args.changes) if args.changes else None
    plan = json.loads(Path('scripts/ci/plan.json').read_text())
    print(json.dumps(select_plan(plan, paths)))


if __name__ == '__main__':
    main()
