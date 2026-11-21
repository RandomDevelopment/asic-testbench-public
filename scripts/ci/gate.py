#!/usr/bin/env python3
"""Verify local evidence and aggregate current-attempt verified shard statuses."""
import argparse
from concurrent.futures import ThreadPoolExecutor
import hashlib
import json
import os
import re
import signal
import sys
import time
from pathlib import Path
import urllib.request
import xml.etree.ElementTree as ET

sys.path.insert(0, str(Path(__file__).resolve().parent))
from selection import changed_paths, select_plan

RECEIPT_TITLE = 'ci-fleet verified shard v1'


class PendingEvidence(ValueError):
    """GitHub has not published complete job status or receipt data yet."""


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
    counts = {}
    for item in ids:
        method = item.split('#', 1)[0]
        counts[method] = counts.get(method, 0) + 1
    # These proofs perform many real workflow commits despite each counting as one case.
    dedicated = [method for method in (
        r'Tests\Database\ReportTest::test_reports_page_keeps_runs_older_than_fifty_reachable_for_history_and_correction',
        r'Tests\Database\EvaluationTest::test_controlled_complete_interval_freezes_pass_with_reproducible_inputs_and_safety_pending',
        r'Tests\Database\EvaluationTest::test_final_grading_loads_nonterminal_stabilization_faults',
    ) if method in counts]
    reserved = len(dedicated)
    for method in dedicated:
        counts.pop(method)
    require(total > reserved, 'database shard count cannot cover the inventory')
    loads = [0] * (total - reserved)
    methods = sorted(counts, key=lambda item: (-counts[item], item))
    assignment = {}
    classes = [{} for _ in loads]
    for method in methods:
        position = min(range(len(loads)), key=lambda value: loads[value])
        loads[position] += counts[method]
        assignment[method] = position
        name = method.split('::', 1)[0]
        classes[position][name] = classes[position].get(name, 0) + 1
    # Independently repeat the bounded, case-count-preserving class exchanges.
    for left_index, left in enumerate(methods):
        left_class = left.split('::', 1)[0]
        for right in methods[left_index + 1:]:
            right_class = right.split('::', 1)[0]
            a, b = assignment[left], assignment[right]
            if a == b or left_class == right_class or counts[left] != counts[right]:
                continue
            change = (int(not classes[a].get(right_class, 0)) +
                      int(not classes[b].get(left_class, 0)) -
                      int(classes[a][left_class] == 1) -
                      int(classes[b][right_class] == 1))
            if change >= 0:
                continue
            classes[a][left_class] -= 1
            classes[b][right_class] -= 1
            classes[a][right_class] = classes[a].get(right_class, 0) + 1
            classes[b][left_class] = classes[b].get(left_class, 0) + 1
            assignment[left], assignment[right] = b, a
    chosen = {dedicated[index - 1]} if index <= reserved else set()
    chosen.update(method for method, position in assignment.items()
                  if position == index - 1 - reserved)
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


def verify(plan, root, revision, run_id, attempt, needs, only=None, receipt=None):
    require(set(needs) == {'plan', 'test'} and
            all(job.get('result') == 'success' for job in needs.values()),
            'all prerequisite jobs must succeed')
    expected = {(task['id'], f"{index}/{task['shards']}")
                for task in plan['tasks'] if 'full' in task['groups']
                for index in range(1, task['shards'] + 1)}
    require(bool(expected), 'full plan is empty')
    if only is not None:
        require(only in expected, 'shard is not in the full plan')
        expected = {only}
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
            expected_task = {'containers': 'unit',
                             'lifecycle': 'database' if shard == '2/3' else 'unit'}.get(task, task)
            require(nested_task == expected_task, 'nested command does not match planned task')
            if nested_task == 'quality':
                for check in ('format', 'syntax', 'policy'):
                    evidence = json.loads((nested.parent / f'{check}.result.json').read_text())
                    require(type(evidence.get('exit_code')) is int and evidence['exit_code'] == 0,
                            f'quality check failed: {check}')
                    require(bool((nested.parent / f'{check}.stdout.log').read_text().strip()),
                            f'quality output is missing: {check}')
            if nested_task in ('unit', 'test', 'application', 'database', 'browser') and not (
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
        require(only is not None or sorted(ids) == discovered,
            'repository tests did not execute exactly once')
    if receipt is not None:
        receipt.update(
            repository_inventory_sha256=hashlib.sha256(json.dumps(
                inventories[0]['discovered_ids'], separators=(',', ':')).encode()).hexdigest()
            if inventories else None,
            database_inventory_sha256=database_inventories[0] if database_inventories else None)
    return len(seen)


def verify_shard(plan, root, revision, run_id, attempt, task, shard):
    receipt = dict(schema_version=1, revision=revision, run_id=run_id,
                   run_attempt=attempt, task=task, shard=shard)
    verify(plan, root, revision, run_id, attempt,
           {'plan': {'result': 'success'}, 'test': {'result': 'success'}},
           only=(task, shard), receipt=receipt)
    return receipt


def expected_jobs(plan):
    return {f"test ({task['id']}, {index}, {task['shards']}, {task['estimated_minutes_per_shard']})":
            (task['id'], f"{index}/{task['shards']}")
            for task in plan['tasks'] if 'full' in task['groups']
            for index in range(1, task['shards'] + 1)}


def verify_receipts(plan, jobs, annotations, revision, run_id, attempt):
    expected = expected_jobs(plan)
    require(bool(expected), 'full plan is empty')
    seen = set()
    fingerprints = {'repository_inventory_sha256': set(), 'database_inventory_sha256': set()}
    pending = []
    for job in jobs:
        name = job.get('name', '')
        if not name.startswith('test ('):
            continue
        require(name in expected and name not in seen, 'unexpected or duplicate shard job')
        seen.add(name)
        require(str(job.get('run_id')) == run_id and str(job.get('run_attempt')) == attempt and
                job.get('head_sha') == revision, 'stale shard job')
        require(job.get('labels') == ['docker-ci'], 'shard job did not use the fleet route')
        identity = f"{name} id={job.get('id')} status={job.get('status')} conclusion={job.get('conclusion')}"
        if job.get('status') in ('queued', 'in_progress') and job.get('conclusion') is None:
            pending.append(identity)
        else:
            require(job.get('status') == 'completed' and job.get('conclusion') == 'success',
                    'shard job did not succeed: ' + identity)
        records = [a for a in annotations.get(job['id'], []) if a.get('title') == RECEIPT_TITLE]
        if not records:
            pending.append('missing verified shard receipt: ' + identity)
            continue
        require(len(records) == 1 and records[0].get('annotation_level') == 'notice',
                'missing or duplicate verified shard receipt')
        receipt = json.loads(records[0]['message'])
        task, shard = expected[name]
        require(isinstance(receipt, dict) and set(receipt) == {
            'schema_version', 'revision', 'run_id', 'run_attempt', 'task', 'shard', *fingerprints},
            'invalid shard receipt fields')
        require(type(receipt['schema_version']) is int and receipt['schema_version'] == 1 and
                receipt['revision'] == revision and receipt['run_id'] == run_id and
                receipt['run_attempt'] == attempt and receipt['task'] == task and
                receipt['shard'] == shard, 'stale or mismatched shard receipt')
        for field, values in fingerprints.items():
            value = receipt[field]
            needed = task == ('repository-contract' if field.startswith('repository') else 'database')
            require((isinstance(value, str) and re.fullmatch('[a-f0-9]{64}', value))
                    if needed else value is None, 'invalid test inventory fingerprint')
            if needed:
                values.add(value)
    require(seen == set(expected), 'missing shard jobs')
    require(all(len(values) <= 1 for values in fingerprints.values()),
            'shards used conflicting test inventories')
    if pending:
        raise PendingEvidence('; '.join(pending))
    return len(seen)


def github_evidence(repository, run_id, attempt, *, deadline=None):
    require(re.fullmatch(r'[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+', repository) and
            run_id.isdigit() and attempt.isdigit(), 'invalid GitHub run identity')
    base = f'https://api.github.com/repos/{repository}'
    if deadline is None:
        deadline = time.monotonic() + 60

    def api(path):
        remaining = deadline - time.monotonic()
        require(remaining > 0, 'GitHub evidence observation deadline exceeded')
        request = urllib.request.Request(base + path, headers={
            'Authorization': 'Bearer ' + os.environ['CI_HELPER_TOKEN'],
            'Accept': 'application/vnd.github+json', 'X-GitHub-Api-Version': '2022-11-28',
            'Cache-Control': 'no-cache'})
        with urllib.request.urlopen(request, timeout=min(10, remaining)) as response:
            raw = response.read(2097153)
        require(time.monotonic() < deadline, 'GitHub evidence observation deadline exceeded')
        require(len(raw) <= 2097152, 'GitHub response exceeds evidence limit')
        return json.loads(raw)

    def pages(path, key=None):
        items = []
        for page in range(1, 6):
            data = api(f'{path}?per_page=100&page={page}')
            batch = data[key] if key else data
            require(isinstance(batch, list), 'invalid GitHub evidence response')
            items.extend(batch)
            if len(batch) < 100:
                return items
        raise ValueError('GitHub evidence exceeds page limit')

    def annotations(job):
        if not job.get('name', '').startswith('test ('):
            return job, None
        # Never send the token to a URL supplied in the response.
        url = job.get('check_run_url', '')
        require(url.startswith(base + '/check-runs/') and url.rsplit('/', 1)[-1].isdigit(),
                'invalid shard check identity')
        if job.get('status') in ('queued', 'in_progress') and job.get('conclusion') is None:
            require(type(job.get('id')) is int and job['id'] > 0, 'invalid shard job identity')
            current = api('/actions/jobs/' + str(job['id']))
            require(isinstance(current, dict) and all(current.get(field) == job.get(field) for field in
                        ('id', 'name', 'run_id', 'run_attempt', 'head_sha', 'labels', 'check_run_url')),
                    'refreshed shard job identity changed')
            job = current
        return job, pages('/check-runs/' + url.rsplit('/', 1)[-1] + '/annotations')

    # A socket timeout cannot bound trickled responses or executor shutdown.
    def expired(signum, frame):
        os.write(2, b'CI gate failed: GitHub evidence observation deadline exceeded\n')
        os._exit(1)

    previous_handler = signal.signal(signal.SIGALRM, expired)
    try:
        remaining = deadline - time.monotonic()
        require(remaining > 0, 'GitHub evidence observation deadline exceeded')
        signal.setitimer(signal.ITIMER_REAL, remaining)
        jobs = pages(f'/actions/runs/{run_id}/attempts/{attempt}/jobs', 'jobs')
        with ThreadPoolExecutor(max_workers=6) as pool:
            snapshots = list(pool.map(annotations, jobs))
    finally:
        signal.setitimer(signal.ITIMER_REAL, 0)
        signal.signal(signal.SIGALRM, previous_handler)
    jobs = [job for job, _ in snapshots]
    records = {job['id']: records for job, records in snapshots if records is not None}
    return jobs, records


def verify_github(plan, repository, revision, run_id, attempt):
    deadline = time.monotonic() + 60
    pending = 'incomplete publication'
    while True:
        require(time.monotonic() < deadline, 'GitHub evidence timed out: ' + str(pending))
        jobs, records = github_evidence(repository, run_id, attempt, deadline=deadline)
        try:
            count = verify_receipts(plan, jobs, records, revision, run_id, attempt)
        except PendingEvidence as exc:
            pending = exc
            print('Waiting for GitHub evidence: ' + str(exc), file=sys.stderr)
            remaining = deadline - time.monotonic()
            require(remaining > 0, 'GitHub evidence timed out: ' + str(exc))
            time.sleep(min(5, remaining))
        else:
            require(time.monotonic() < deadline, 'GitHub evidence observation deadline exceeded')
            return count


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    source = parser.add_mutually_exclusive_group(required=True)
    source.add_argument('--artifacts', type=Path)
    source.add_argument('--github-repository')
    parser.add_argument('--revision', required=True)
    parser.add_argument('--run-id', required=True)
    parser.add_argument('--attempt', required=True)
    parser.add_argument('--needs')
    parser.add_argument('--task')
    parser.add_argument('--shard')
    parser.add_argument('--changes', type=Path)
    args = parser.parse_args()
    try:
        plan = json.loads(Path('scripts/ci/plan.json').read_text())
        if args.changes:
            plan = select_plan(plan, changed_paths(args.changes))
        if args.task or args.shard:
            require(args.task and args.shard and args.artifacts, 'local shard evidence is required')
            receipt = verify_shard(plan, args.artifacts, args.revision, args.run_id,
                                   args.attempt, args.task, args.shard)
            print('::notice title=' + RECEIPT_TITLE + '::' + json.dumps(receipt, separators=(',', ':')))
            return 0
        needs = json.loads(args.needs or '{}')
        if args.github_repository:
            require(set(needs) == {'plan', 'test'} and
                    all(job.get('result') == 'success' for job in needs.values()),
                    'all prerequisite jobs must succeed')
            count = verify_github(plan, args.github_repository, args.revision, args.run_id, args.attempt)
        else:
            count = verify(plan, args.artifacts, args.revision, args.run_id, args.attempt, needs)
    except (ValueError, KeyError, TypeError, OSError, ET.ParseError) as exc:
        print(f'CI gate failed: {exc}', file=sys.stderr)
        return 1
    print(f'CI gate passed: {count} current-head shards and cleanup evidence verified')
    return 0


if __name__ == '__main__':
    sys.exit(main())
