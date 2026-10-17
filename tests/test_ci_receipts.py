"""Only complete, current-attempt verified shard statuses satisfy the final gate."""
import copy
import importlib.util
import io
import json
import os
from pathlib import Path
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
