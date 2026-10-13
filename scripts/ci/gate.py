#!/usr/bin/env python3
"""Verify full-plan artifacts from this run attempt and source revision."""
import argparse
import hashlib
import json
import sys
from pathlib import Path
import xml.etree.ElementTree as ET


def require(condition, message):
    if not condition:
        raise ValueError(message)


def clean_result(data, revision):
    require(data.get('revision') == revision, 'stale source revision')
    require(data.get('source_dirty') is False, 'source cleanliness is not proven')
    require(type(data.get('cleanup_exit_code')) is int and data['cleanup_exit_code'] == 0,
            'cleanup did not pass')


def verify_database(container, shard):
    source = (container / 'database-inventory.xml').read_bytes()
    require(len(source) <= 1048576 and b'<!doctype' not in source.lower(),
            'invalid database inventory')
    ids = [node.get('id') for node in ET.fromstring(source).iter()
           if node.tag.split('}')[-1] == 'testMethod']
    require(bool(ids) and all(isinstance(item, str) for item in ids) and
            len(ids) == len(set(ids)), 'database inventory must be nonempty and unique')
    selection = json.loads((container / 'database-selection.json').read_text())
    require(selection.get('shard') == shard and selection.get('discovered') == len(ids) and
            selection.get('inventory_sha256') == hashlib.sha256(source).hexdigest(),
            'database selection has stale or incomplete provenance')
    index, total = map(int, shard.split('/'))
    methods = sorted({item.split('#', 1)[0] for item in ids})
    chosen = set(methods[index - 1::total])
    expected = sorted(item for item in ids if item.split('#', 1)[0] in chosen)
    require(bool(expected) and selection.get('selected') == expected,
            'database selection does not match its deterministic shard')
    executed = []
    for case in ET.parse(container / 'junit.xml').iter('testcase'):
        name, separator, dataset = case.get('name', '').partition(' with data set ')
        suffix = (dataset if dataset.startswith('#') else '#' + dataset.strip('"')) if separator else ''
        executed.append((case.get('class', '') + '::' + name + suffix).replace('\\\\', '\\'))
    require(sorted(executed) == sorted(item.replace('\\\\', '\\') for item in expected),
            'database tests did not execute exactly once')
    return selection['inventory_sha256']


def verify(plan, root, revision, run_id, attempt, needs):
    require(set(needs) == {'plan', 'test'} and
            all(job.get('result') == 'success' for job in needs.values()),
            'all prerequisite jobs must succeed')
    expected = {(task['id'], f"{index}/{task['shards']}")
                for task in plan['tasks'] if 'full' in task['groups']
                for index in range(1, task['shards'] + 1)}
    require(bool(expected), 'full plan is empty')
    seen = set()
    inventories = []
    database_inventories = []
    for path in root.glob('*/ci/*/result.json'):
        data = json.loads(path.read_text())
        key = (data.get('task'), data.get('shard'))
        require(key in expected and key not in seen, f'unexpected or duplicate shard: {key}')
        seen.add(key)
        task, shard = key
        bundle = path.parents[2]
        require(bundle.name == f"results-{task}-{shard.split('/')[0]}-{attempt}",
                'artifact name does not match task and attempt')
        clean_result(data, revision)
        require(data.get('run_id') == run_id and data.get('run_attempt') == attempt,
                'stale run attempt')
        require(type(data.get('exit_code')) is int and data['exit_code'] == 0,
                f'task failed: {key}')
        require(type(data.get('duration_seconds')) is int and
                0 <= data['duration_seconds'] < 270, 'task exceeded its reserved budget')
        require((path.parent / 'output.log').is_file(), 'task output is missing')
        output = (path.parent / 'output.log').read_text()
        require(bool(output.strip()), 'task output is missing')
        if task == 'repository-contract':
            entries = [json.loads(line.removeprefix('test-inventory: '))
                       for line in output.splitlines() if line.startswith('test-inventory: ')]
            require(len(entries) == 1 and entries[0].get('shard') == shard,
                    'repository inventory is missing or mismatched')
            inventory = entries[0]
            discovered = inventory.get('discovered_ids')
            require(isinstance(discovered, list) and bool(discovered) and
                    all(isinstance(item, str) and bool(item) for item in discovered) and
                    discovered == sorted(set(discovered)) and
                    type(inventory.get('discovered')) is int and
                    inventory['discovered'] == len(discovered),
                    'repository discovery inventory is missing or invalid')
            index, total = map(int, shard.split('/'))
            require(inventory.get('selected') == discovered[index - 1::total],
                    'repository selection does not match its deterministic shard')
            starts = [line.removeprefix('test-start: ') for line in output.splitlines()
                      if line.startswith('test-start: ')]
            require(bool(starts) and starts == inventory.get('selected') and
                    not any(marker in output for marker in (
                        'skipped=', 'expected failures=', 'unexpected successes=')),
                    'repository tests were missing, skipped or unsuccessful')
            inventories.append(inventory)
        if task != 'repository-contract':
            require((path.parent / 'cleanup.log').is_file(), 'cleanup log is missing')
        nested_count = len(list(bundle.glob('testing/*/result.json')))
        if task != 'repository-contract':
            require(nested_count == (2 if task == 'lifecycle' and shard == '2/3' else 1),
                    'nested result coverage is incomplete')
        for nested in bundle.glob('testing/*/result.json'):
            result = json.loads(nested.read_text())
            clean_result(result, revision)
            code = result.get('exit_code')
            require(type(code) is int, 'missing nested task exit code')
            nested_task = result.get('task')
            expected_task = {'application': 'test', 'containers': 'unit',
                             'lifecycle': 'database' if shard == '2/3' else 'unit'}.get(task, task)
            require(nested_task == expected_task, 'nested command does not match planned task')
            if nested_task in ('unit', 'test', 'database', 'browser') and not (
                    task == 'lifecycle' and shard == '3/3'):
                name = 'browser-junit.xml' if nested_task == 'browser' else 'junit.xml'
                junit = ET.parse(nested.parent / 'container' / name)
                cases = list(junit.iter('testcase'))
                require(bool(cases) and not list(junit.iter('skipped')),
                        'required test coverage is missing or skipped')
                if not (task == 'lifecycle' and shard == '1/3'):
                    require(not list(junit.iter('failure')) and not list(junit.iter('error')),
                            'JUnit reports unsuccessful tests')
                if task == 'database':
                    database_inventories.append(verify_database(nested.parent / 'container', shard))
            if task == 'lifecycle' and shard == '1/3':
                require(result.get('task') == 'unit' and code == 1,
                        'failure fixture must fail with exit 1')
                junit = ET.parse(nested.parent / 'container/junit.xml')
                cases = [case for case in junit.iter('testcase')
                         if case.get('name') == 'test_controlled_failure']
                require(len(cases) == 1 and any(
                    'Expected lifecycle failure probe.' in ''.join(failure.itertext())
                    for failure in cases[0].iter('failure')), 'expected fixture failure is missing')
                require(len(list(junit.iter('failure'))) == 1 and
                        not list(junit.iter('error')), 'unexpected lifecycle failure or error')
            elif task == 'lifecycle' and shard == '3/3':
                require(result.get('task') == 'unit' and code == 143 and
                        'Cancellation probe ready' in output and
                        'Cancellation returned exit 143 and removed all project resources.' in output,
                        'cancellation and cleanup proof is missing')
                junit = nested.parent / 'container/junit.xml'
                require('Cancellation never arrived.' not in output and
                        (not junit.is_file() or 'Cancellation never arrived.' not in junit.read_text()),
                        'cancellation probe reached its backstop failure')
            else:
                require(code == 0, f'nested task failed: {nested}')
    require(seen == expected, f'missing task shards: {sorted(expected - seen)}')
    require(len(set(database_inventories)) <= 1, 'database shards used conflicting inventories')
    if inventories:
        discovered = inventories[0]['discovered_ids']
        require(all(inventory['discovered_ids'] == discovered for inventory in inventories),
                'repository shards used conflicting inventories')
        ids = [identifier for inventory in inventories for identifier in inventory['selected']]
        require(sorted(ids) == discovered,
            'repository tests did not execute exactly once')
    return len(seen)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--artifacts', type=Path, required=True)
    parser.add_argument('--revision', required=True)
    parser.add_argument('--run-id', required=True)
    parser.add_argument('--attempt', required=True)
    parser.add_argument('--needs', required=True)
    args = parser.parse_args()
    try:
        plan = json.loads(Path('scripts/ci/plan.json').read_text())
        count = verify(plan, args.artifacts, args.revision, args.run_id, args.attempt,
                       json.loads(args.needs))
    except (ValueError, KeyError, TypeError, OSError, ET.ParseError) as exc:
        print(f'CI gate failed: {exc}', file=sys.stderr)
        return 1
    print(f'CI gate passed: {count} current-head shards and cleanup evidence verified')
    return 0


if __name__ == '__main__':
    sys.exit(main())
