#!/usr/bin/env python3
"""Run a deterministic partition of the complete unittest discovery inventory."""
import argparse
import json
import sys
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]


def parse_shard(value):
    try:
        index, total = map(int, value.split('/'))
    except ValueError:
        raise argparse.ArgumentTypeError('shard must be INDEX/TOTAL') from None
    if total not in (1, 2, 4, 8) or not 1 <= index <= total:
        raise argparse.ArgumentTypeError('shard total must be 1, 2, 4 or 8')
    return index, total


def flatten(suite):
    for test in suite:
        if isinstance(test, unittest.TestSuite):
            yield from flatten(test)
        else:
            yield test


def discover_tests(root=ROOT):
    loader = unittest.TestLoader()
    tests = list(flatten(loader.discover(str(root / 'tests'))))
    if loader.errors:
        raise ValueError('test discovery failed:\n' + '\n'.join(loader.errors))
    tests.sort(key=lambda test: test.id())
    ids = [test.id() for test in tests]
    if not ids or len(ids) != len(set(ids)):
        raise ValueError('test discovery must contain nonempty, unique test IDs')
    return tests


def select_tests(tests, shard):
    index, total = shard
    return tests[index - 1::total]


class EvidenceResult(unittest.TextTestResult):
    def startTest(self, test):
        print('test-start: ' + test.id(), flush=True)
        super().startTest(test)


def main(argv=None):
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--shard', type=parse_shard, default=(1, 1))
    parser.add_argument('--list', action='store_true', help='print selected IDs as JSON without running')
    args = parser.parse_args(argv)
    try:
        tests = discover_tests()
    except (ValueError, ImportError) as exc:
        print(str(exc), file=sys.stderr)
        return 1
    selected = select_tests(tests, args.shard)
    ids = [test.id() for test in selected]
    if args.list:
        print(json.dumps(ids))
        return 0
    print('test-inventory: ' + json.dumps({
        'shard': '%s/%s' % args.shard, 'discovered': len(tests),
        'discovered_ids': [test.id() for test in tests], 'selected': ids,
    }), flush=True)
    result = unittest.TextTestRunner(verbosity=2, resultclass=EvidenceResult).run(
        unittest.TestSuite(selected))
    return 0 if result.wasSuccessful() and not (
        result.skipped or result.expectedFailures or result.unexpectedSuccesses) else 1


if __name__ == '__main__':
    sys.exit(main())
