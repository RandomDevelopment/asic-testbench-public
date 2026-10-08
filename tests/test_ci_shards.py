"""Exact-once inventory and failure contracts for the sharded runner."""
import contextlib
import io
import importlib.util
import json
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
RUNNER = ROOT / 'scripts/ci/run-tests.py'
spec = importlib.util.spec_from_file_location('ci_shards', RUNNER)
runner = importlib.util.module_from_spec(spec)
spec.loader.exec_module(runner)


class ShardTests(unittest.TestCase):
    def test_all_discovered_tests_belong_to_exactly_one_shard(self):
        tests = runner.discover_tests()
        all_ids = [test.id() for test in tests]
        for total in (2, 4):
            partitions = [[test.id() for test in runner.select_tests(tests, (i, total))]
                          for i in range(1, total + 1)]
            combined = [identifier for part in partitions for identifier in part]
            self.assertTrue(all(partitions))
            self.assertEqual(sorted(combined), all_ids)
            self.assertEqual(len(combined), len(set(combined)))
            sizes = [len(part) for part in partitions]
            self.assertLessEqual(max(sizes) - min(sizes), 1)

    def test_cli_inventory_matches_discovery(self):
        for shard in ('1/1', '1/2', '2/2', '1/4', '2/4', '3/4', '4/4'):
            completed = subprocess.run(
                [sys.executable, str(RUNNER), '--shard', shard, '--list'],
                cwd=ROOT, capture_output=True, text=True, check=True)
            self.assertEqual(json.loads(completed.stdout), [
                test.id() for test in runner.select_tests(
                    runner.discover_tests(), runner.parse_shard(shard))])

    def test_discovery_import_errors_fail_closed(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            (root / 'tests').mkdir()
            (root / 'tests/test_broken.py').write_text('raise ImportError("probe")\n')
            with self.assertRaisesRegex(ValueError, 'test discovery failed'):
                runner.discover_tests(root)

    def test_bad_shards_fail_before_execution(self):
        for shard in ('0/2', '3/2', '1/3', '1/0', 'bad', '1/2/3'):
            completed = subprocess.run(
                [sys.executable, str(RUNNER), '--shard', shard],
                cwd=ROOT, capture_output=True, text=True)
            self.assertEqual(completed.returncode, 2)
            self.assertNotIn('test-start:', completed.stdout)

    def test_failed_test_propagates_failure(self):
        class FailingTest(unittest.TestCase):
            def runTest(self):
                self.fail('expected probe failure')
        from unittest.mock import patch
        with patch.object(runner, 'discover_tests', return_value=[FailingTest()]), \
                contextlib.redirect_stdout(io.StringIO()), \
                contextlib.redirect_stderr(io.StringIO()):
            self.assertEqual(runner.main([]), 1)

    def test_five_minute_limit_and_container_shard_forwarding(self):
        plan = json.loads((ROOT / 'scripts/ci/plan.json').read_text())
        self.assertEqual(plan['max_job_minutes'], 5)
        self.assertEqual(plan['target_wall_clock_minutes'], 5)
        self.assertEqual(plan['tasks'][0]['shards'], 4)
        workflow = (ROOT / '.github/workflows/ci-fleet-experimental.yml').read_text()
        self.assertEqual(workflow.count('timeout-minutes: 5'), 2)
        self.assertIn('run --rm -T test --shard "$index/$total"',
                      (ROOT / 'scripts/ci/run.sh').read_text())
        self.assertIn('COPY scripts/ci/run-tests.py /workspace/scripts/ci/run-tests.py',
                      (ROOT / 'Dockerfile.ci').read_text())
