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
        for total in (2, 4, 8):
            partitions = [[test.id() for test in runner.select_tests(tests, (i, total))]
                          for i in range(1, total + 1)]
            combined = [identifier for part in partitions for identifier in part]
            self.assertTrue(all(partitions))
            self.assertEqual(sorted(combined), all_ids)
            self.assertEqual(len(combined), len(set(combined)))
            sizes = [len(part) for part in partitions]
            self.assertLessEqual(max(sizes) - min(sizes), 1)

    def test_every_test_module_is_discovered(self):
        files = {path.stem for path in (ROOT / 'tests').glob('test_*.py')}
        discovered = {test.id().split('.')[0] for test in runner.discover_tests()}
        missing = sorted(files - discovered)
        self.assertEqual(
            missing, [],
            'scripts/ci/run-tests.py only loads unittest.TestCase modules, so these '
            'tests/test_*.py files never run in repository-contract shards. Add a '
            'TestCase to each one (a main() script is not discovered): ' + ', '.join(missing),
        )

    def test_cli_inventory_matches_discovery(self):
        for shard in ('1/1', '1/2', '2/2', '1/4', '2/4', '3/4', '4/4',
                      *(f'{index}/8' for index in range(1, 9))):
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

    def test_expected_failures_and_skips_cannot_pass_required_coverage(self):
        class ExpectedFailure(unittest.TestCase):
            @unittest.expectedFailure
            def runTest(self):
                self.fail('known failing required coverage')
        class Skipped(unittest.TestCase):
            def runTest(self):
                self.skipTest('required coverage')
        from unittest.mock import patch
        for test in (ExpectedFailure(), Skipped()):
            with self.subTest(test=test), patch.object(runner, 'discover_tests', return_value=[test]), \
                    contextlib.redirect_stdout(io.StringIO()), contextlib.redirect_stderr(io.StringIO()):
                self.assertEqual(runner.main([]), 1)

    def test_evidence_retains_complete_discovery(self):
        from unittest.mock import patch
        class Probe(unittest.TestCase):
            def test_a(self): pass
            def test_b(self): pass
            def test_c(self): pass
            def test_d(self): pass
        tests = list(runner.flatten(unittest.defaultTestLoader.loadTestsFromTestCase(Probe)))
        output = io.StringIO()
        with patch.object(runner, 'discover_tests', return_value=tests), \
                contextlib.redirect_stdout(output), contextlib.redirect_stderr(io.StringIO()):
            self.assertEqual(runner.main(['--shard', '1/2']), 0)
        inventory = json.loads(output.getvalue().splitlines()[0].removeprefix('test-inventory: '))
        self.assertEqual(inventory['discovered_ids'], [test.id() for test in tests])
        self.assertEqual(inventory['selected'], inventory['discovered_ids'][::2])

    def test_repository_evidence_uses_one_container_output_stream(self):
        import runpy
        from unittest.mock import patch
        inventory = {'discovered_ids': ['probe.' + 'a' * 50000], 'selected': ['probe']}
        record = 'test-inventory: ' + json.dumps(inventory) + '\n'
        diagnostic = 'probe ... ok\nRan 1 test\nOK\n'

        def completed(command, **kwargs):
            is_suite = str(RUNNER) in command
            return subprocess.CompletedProcess(command, 0,
                                               record if is_suite else '',
                                               diagnostic if is_suite else '')

        output, errors = io.StringIO(), io.StringIO()
        with patch.object(subprocess, 'run', side_effect=completed), \
                patch.object(sys, 'argv', ['check-repository.py', '--shard', '3/4']), \
                contextlib.redirect_stdout(output), contextlib.redirect_stderr(errors):
            runpy.run_path(str(ROOT / 'scripts/ci/check-repository.py'), run_name='__main__')
        self.assertEqual(errors.getvalue(), '')
        self.assertIn(record + diagnostic, output.getvalue())
        line, = [line for line in output.getvalue().splitlines()
                 if line.startswith('test-inventory: ')]
        self.assertEqual(json.loads(line.removeprefix('test-inventory: ')), inventory)

    def test_shared_checks_execute_once_while_all_eight_regression_partitions_execute(self):
        import runpy
        from unittest.mock import patch
        commands = []

        def completed(command, **kwargs):
            commands.append(command)
            return subprocess.CompletedProcess(command, 0, '', '')

        for index in range(1, 9):
            with patch.object(subprocess, 'run', side_effect=completed), \
                    patch.object(sys, 'argv', ['check-repository.py', '--shard', f'{index}/8']), \
                    contextlib.redirect_stdout(io.StringIO()):
                runpy.run_path(str(ROOT / 'scripts/ci/check-repository.py'), run_name='__main__')
        self.assertEqual(sum(str(ROOT / 'scripts/ci/test-contract.py') in command for command in commands), 1)
        self.assertEqual(sum(str(ROOT / 'tests/scripts/validate-fixtures.py') in command for command in commands), 1)
        self.assertEqual([command[-1] for command in commands if str(RUNNER) in command],
                         [f'{index}/8' for index in range(1, 9)])

    def test_five_minute_limit_and_container_shard_forwarding(self):
        plan = json.loads((ROOT / 'scripts/ci/plan.json').read_text())
        self.assertEqual(plan['max_job_minutes'], 5)
        self.assertEqual(plan['target_wall_clock_minutes'], 5)
        self.assertEqual(plan['tasks'][0]['shards'], 8)
        workflow = (ROOT / '.github/workflows/ci-fleet-experimental.yml').read_text()
        self.assertEqual(workflow.count('timeout-minutes: 5'), 4)
        self.assertIn('run --rm -T test --shard "$index/$total"',
                      (ROOT / 'scripts/ci/run.sh').read_text())
        self.assertIn('COPY scripts/ci /workspace/scripts/ci',
                      (ROOT / 'Dockerfile.ci').read_text())
