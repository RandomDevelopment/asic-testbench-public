"""Only complete, current-attempt verified shard statuses satisfy the final gate."""
import copy
import importlib.util
import io
import json
import os
from pathlib import Path
import subprocess
import sys
import textwrap
import unittest
from unittest.mock import patch

ROOT = Path(__file__).resolve().parents[1]
spec = importlib.util.spec_from_file_location('receipt_gate', ROOT / 'scripts/ci/gate.py')
gate = importlib.util.module_from_spec(spec)
spec.loader.exec_module(gate)


class ReceiptTests(unittest.TestCase):
    def setUp(self):
        self.plan = {'tasks': [dict(id='repository-contract', shards=2,
                                   estimated_minutes_per_shard=2, groups=['full'])]}
        self.jobs, self.annotations = [], {}
        for index in (1, 2):
            self.jobs.append(dict(id=index, name=f'test (repository-contract, {index}, 2, 2)',
                                  status='completed', conclusion='success', run_id=123,
                                  run_attempt=2, head_sha='a' * 40, labels=['docker-ci']))
            receipt = dict(schema_version=1, revision='a' * 40, run_id='123',
                           run_attempt='2', task='repository-contract', shard=f'{index}/2',
                           repository_inventory_sha256='b' * 64, database_inventory_sha256=None)
            self.annotations[index] = [dict(title='ci-fleet verified shard v1',
                                             annotation_level='notice', message=json.dumps(receipt))]

    def verify(self):
        return gate.verify_receipts(self.plan, self.jobs, self.annotations,
                                    'a' * 40, '123', '2')

    def test_complete_verified_statuses_pass(self):
        self.assertEqual(self.verify(), 2)

    def test_refreshes_pending_jobs_then_missing_receipts_before_acceptance(self):
        pending = copy.deepcopy(self.jobs)
        pending[0].update(status='in_progress', conclusion=None)
        absent = {**self.annotations, 1: []}
        clock = [100.0]

        def fetch(*args, deadline):
            self.assertEqual(deadline, 160.0)
            clock[0] += 2
            return snapshots.pop(0)

        snapshots = [(pending, absent), (self.jobs, absent), (self.jobs, self.annotations)]
        with patch.object(gate, 'github_evidence', side_effect=fetch) as api, \
                patch.object(gate.time, 'monotonic', side_effect=lambda: clock[0]), \
                patch.object(gate.time, 'sleep', side_effect=lambda delay: clock.__setitem__(0, clock[0] + delay)):
            self.assertEqual(gate.verify_github(self.plan, 'example/project', 'a' * 40, '123', '2'), 2)
        self.assertEqual(api.call_count, 3)
        self.assertLess(clock[0], 160.0)

    def test_persistent_pending_jobs_or_absent_receipts_expire(self):
        pending = copy.deepcopy(self.jobs)
        pending[0].update(status='in_progress', conclusion=None)
        for jobs, annotations, reason in [
            (pending, self.annotations, 'in_progress'),
            (self.jobs, {**self.annotations, 1: []}, 'receipt'),
        ]:
            with self.subTest(reason=reason):
                clock = [0.0]
                with patch.object(gate, 'github_evidence', return_value=(jobs, annotations)) as api, \
                        patch.object(gate.time, 'monotonic', side_effect=lambda: clock[0]), \
                        patch.object(gate.time, 'sleep', side_effect=lambda delay: clock.__setitem__(0, clock[0] + delay)):
                    with self.assertRaisesRegex(ValueError, 'timed out.*' + reason):
                        gate.verify_github(self.plan, 'example/project', 'a' * 40, '123', '2')
                self.assertEqual(clock[0], 60.0)
                self.assertLessEqual(api.call_count, 13)

    def test_evidence_arriving_after_observation_deadline_cannot_pass(self):
        clock = [0.0]

        def fetch(*args, deadline):
            clock[0] = deadline + 1
            return self.jobs, self.annotations

        with patch.object(gate, 'github_evidence', side_effect=fetch), \
                patch.object(gate.time, 'monotonic', side_effect=lambda: clock[0]), \
                patch.object(gate.time, 'sleep') as sleep:
            with self.assertRaisesRegex(ValueError, 'deadline'):
                gate.verify_github(self.plan, 'example/project', 'a' * 40, '123', '2')
            sleep.assert_not_called()

    def test_invalid_or_failed_evidence_is_not_retried(self):
        pending = copy.deepcopy(self.jobs)
        pending[0].update(status='in_progress', conclusion=None)
        failed = copy.deepcopy(pending)
        failed[1]['conclusion'] = 'failure'
        stale = copy.deepcopy(self.jobs)
        stale[0]['run_attempt'] = 1
        for jobs, annotations in [
            (failed, self.annotations), (stale, self.annotations),
            (self.jobs, {**self.annotations, 1: self.annotations[1] * 2}),
        ]:
            with self.subTest(jobs=jobs, annotations=annotations):
                with patch.object(gate, 'github_evidence', return_value=(jobs, annotations)) as api, \
                        patch.object(gate.time, 'sleep') as sleep:
                    with self.assertRaises(ValueError):
                        gate.verify_github(self.plan, 'example/project', 'a' * 40, '123', '2')
                    self.assertEqual(api.call_count, 1)
                    sleep.assert_not_called()

    def test_api_errors_are_not_retried(self):
        with patch.object(gate, 'github_evidence', side_effect=OSError('synthetic API error')) as api, \
                patch.object(gate.time, 'sleep') as sleep:
            with self.assertRaisesRegex(OSError, 'synthetic API error'):
                gate.verify_github(self.plan, 'example/project', 'a' * 40, '123', '2')
            self.assertEqual(api.call_count, 1)
            sleep.assert_not_called()

    def test_pending_shard_diagnostic_identifies_the_job(self):
        self.jobs[0].update(status='in_progress', conclusion=None)
        with self.assertRaisesRegex(ValueError, r'repository-contract, 1, 2, 2.*id=1.*in_progress'):
            self.verify()

    def test_database_shards_require_matching_inventory_fingerprints(self):
        self.plan['tasks'][0]['id'] = 'database'
        for index, job in enumerate(self.jobs, 1):
            job['name'] = f'test (database, {index}, 2, 2)'
            annotation = self.annotations[index][0]
            receipt = json.loads(annotation['message'])
            receipt.update(task='database', repository_inventory_sha256=None,
                           database_inventory_sha256='b' * 64)
            annotation['message'] = json.dumps(receipt)
        self.assertEqual(self.verify(), 2)
        for fingerprint in (None, 'c' * 64):
            receipt['database_inventory_sha256'] = fingerprint
            self.annotations[2][0]['message'] = json.dumps(receipt)
            with self.assertRaises(ValueError):
                self.verify()

    def test_missing_duplicate_failed_stale_or_misrouted_jobs_fail(self):
        original = copy.deepcopy(self.jobs)
        for field, value in [('conclusion', 'failure'), ('conclusion', 'skipped'),
                             ('conclusion', 'cancelled'), ('status', 'in_progress'),
                             ('run_id', 122), ('run_attempt', 1), ('head_sha', 'c' * 40),
                             ('labels', ['ubuntu-latest']), ('name', 'test (unexpected)')]:
            with self.subTest(field=field, value=value):
                self.jobs = copy.deepcopy(original)
                self.jobs[0][field] = value
                with self.assertRaises(ValueError):
                    self.verify()
        for jobs in (original[:1], original + original[:1]):
            self.jobs = jobs
            with self.assertRaises(ValueError):
                self.verify()

    def test_missing_duplicate_malformed_or_stale_receipts_fail(self):
        original = copy.deepcopy(self.annotations)
        receipt = json.loads(original[1][0]['message'])
        bad_messages = ['not json'] + [json.dumps({**receipt, key: value}) for key, value in [
            ('revision', 'c' * 40), ('run_id', '122'), ('run_attempt', '1'),
            ('shard', '2/2'), ('schema_version', 2), ('repository_inventory_sha256', None),
            ('repository_inventory_sha256', 'c' * 64), ('database_inventory_sha256', 'c' * 64)]]
        for message in bad_messages:
            with self.subTest(message=message):
                self.annotations = copy.deepcopy(original)
                self.annotations[1][0]['message'] = message
                with self.assertRaises(ValueError):
                    self.verify()
        for annotations in ([], original[1] * 2):
            self.annotations = {**original, 1: annotations}
            with self.assertRaises(ValueError):
                self.verify()

    def test_workflows_do_not_transfer_artifacts(self):
        for name in ('ci-fleet-experimental.yml', 'conventional-commits.yml'):
            source = (ROOT / '.github/workflows' / name).read_text()
            self.assertNotIn('actions/upload-artifact', source)
            self.assertNotIn('actions/download-artifact', source)

    def test_api_uses_attempt_scoped_jobs_and_checked_annotation_urls(self):
        jobs = copy.deepcopy(self.jobs)
        for job in jobs:
            job['check_run_url'] = 'https://api.github.com/repos/example/project/check-runs/' + str(job['id'])
        urls = []

        def urlopen(request, timeout):
            self.assertEqual(request.get_header('Authorization'), 'Bearer synthetic-token')
            self.assertEqual(request.get_header('Cache-control'), 'no-cache')
            self.assertEqual(timeout, 10)
            url = request.full_url
            urls.append(url)
            if '/actions/runs/123/attempts/2/jobs?' in url:
                data = {'jobs': jobs}
            else:
                index = int(url.split('/check-runs/')[1].split('/')[0])
                data = self.annotations[index]
            return io.BytesIO(json.dumps(data).encode())

        with patch.dict(os.environ, CI_HELPER_TOKEN='synthetic-token'), \
                patch.object(gate.urllib.request, 'urlopen', side_effect=urlopen):
            actual_jobs, annotations = gate.github_evidence('example/project', '123', '2')
            self.assertEqual(gate.verify_receipts(self.plan, actual_jobs, annotations,
                                                 'a' * 40, '123', '2'), 2)
            jobs[0]['check_run_url'] = 'https://other.invalid/steal-token/1'
            with self.assertRaisesRegex(ValueError, 'check identity'):
                gate.github_evidence('example/project', '123', '2')
        self.assertTrue(all(url.startswith('https://api.github.com/repos/example/project/') for url in urls))

    def test_pending_listing_can_refresh_only_the_same_job(self):
        job = {**self.jobs[0], 'check_run_url': 'https://api.github.com/repos/example/project/check-runs/1'}
        pending = {**job, 'status': 'in_progress', 'conclusion': None}
        direct = copy.deepcopy(job)
        urls = []

        def urlopen(request, timeout):
            urls.append(request.full_url)
            if '/jobs?' in request.full_url:
                data = {'jobs': [pending]}
            elif request.full_url.endswith('/actions/jobs/1'):
                data = direct
            else:
                data = self.annotations[1]
            return io.BytesIO(json.dumps(data).encode())

        with patch.dict(os.environ, CI_HELPER_TOKEN='synthetic-token'), \
                patch.object(gate.urllib.request, 'urlopen', side_effect=urlopen):
            jobs, _ = gate.github_evidence('example/project', '123', '2')
            self.assertEqual(jobs[0]['status'], 'completed')
            self.assertTrue(any(url.endswith('/actions/jobs/1') for url in urls))
            for field, value in [('id', 2), ('run_attempt', 1), ('head_sha', 'c' * 40),
                                 ('check_run_url', 'https://other.invalid/check-runs/1')]:
                with self.subTest(field=field):
                    direct = {**job, field: value}
                    with self.assertRaisesRegex(ValueError, 'job identity'):
                        gate.github_evidence('example/project', '123', '2')

    def test_api_requests_share_the_observation_deadline(self):
        job = {**self.jobs[0], 'check_run_url': 'https://api.github.com/repos/example/project/check-runs/1'}
        clock, timeouts = [0.0], []

        def urlopen(request, timeout):
            timeouts.append(timeout)
            clock[0] += 2
            data = {'jobs': [job]} if '/jobs?' in request.full_url else self.annotations[1]
            return io.BytesIO(json.dumps(data).encode())

        with patch.dict(os.environ, CI_HELPER_TOKEN='synthetic-token'), \
                patch.object(gate.time, 'monotonic', side_effect=lambda: clock[0]), \
                patch.object(gate.urllib.request, 'urlopen', side_effect=urlopen):
            with self.assertRaisesRegex(ValueError, 'deadline'):
                gate.github_evidence('example/project', '123', '2', deadline=3.0)
        self.assertEqual(timeouts, [3.0, 1.0])

    def test_trickled_response_cannot_hold_the_process_past_deadline(self):
        source = textwrap.dedent('''
            import importlib.util, io, json, os, signal, sys, time
            from unittest.mock import patch
            spec = importlib.util.spec_from_file_location('gate', sys.argv[1])
            gate = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(gate)
            if sys.argv[2] == 'pid1':
                # Namespace PID 1 ignores default-disposition termination signals.
                gate.signal.SIG_DFL = signal.SIG_IGN
            class Trickle(io.BytesIO):
                def read(self, size):
                    for _ in range(1200):
                        time.sleep(0.025)
                    return super().read(size)
            def urlopen(request, timeout):
                if '/jobs?' in request.full_url:
                    return io.BytesIO(json.dumps({'jobs': [{
                        'id': 1, 'name': 'test (application, 1, 1, 2)',
                        'status': 'completed', 'conclusion': 'success',
                        'check_run_url': 'https://api.github.com/repos/example/project/check-runs/1'
                    }]}).encode())
                return Trickle(b'[]')
            with patch.dict(os.environ, CI_HELPER_TOKEN='synthetic-token'), \\
                    patch.object(gate.urllib.request, 'urlopen', side_effect=urlopen):
                gate.github_evidence('example/project', '123', '2', deadline=time.monotonic() + 0.1)
        ''')
        for mode in ('child', 'pid1'):
            with self.subTest(mode=mode):
                # Allow slow interpreter startup; the evidence deadline stays at 0.1 seconds.
                result = subprocess.run([sys.executable, '-c', source, str(ROOT / 'scripts/ci/gate.py'), mode],
                                        capture_output=True, text=True, timeout=10)
                self.assertEqual(result.returncode, 1, result.stdout + result.stderr)
                self.assertIn('GitHub evidence observation deadline exceeded', result.stderr)

    def test_api_paginates_jobs_and_annotations_and_bounds_responses(self):
        urls = []
        job = {**self.jobs[0], 'check_run_url': 'https://api.github.com/repos/example/project/check-runs/1'}

        def urlopen(request, timeout):
            url = request.full_url
            urls.append(url)
            if '/jobs?' in url:
                batch = [job] + [{'id': i, 'name': 'unrelated'} for i in range(2, 101)] if url.endswith('page=1') else []
                data = {'jobs': batch}
            else:
                data = [{'title': 'unrelated'}] * 100 if url.endswith('page=1') else self.annotations[1]
            return io.BytesIO(json.dumps(data).encode())

        with patch.dict(os.environ, CI_HELPER_TOKEN='synthetic-token'), \
                patch.object(gate.urllib.request, 'urlopen', side_effect=urlopen):
            jobs, annotations = gate.github_evidence('example/project', '123', '2')
            self.assertEqual(len(jobs), 100)
            self.assertEqual(len(annotations[1]), 101)
            self.assertTrue(any('page=2' in url for url in urls))
        with patch.dict(os.environ, CI_HELPER_TOKEN='synthetic-token'), \
                patch.object(gate.urllib.request, 'urlopen', return_value=io.BytesIO(b' ' * 2097153)):
            with self.assertRaisesRegex(ValueError, 'exceeds evidence limit'):
                gate.github_evidence('example/project', '123', '2')
