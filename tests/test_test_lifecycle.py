"""Mock lifecycle checks never open a database or run application services."""
import json
import os
from pathlib import Path
import subprocess
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[1]


class TestLifecycle(unittest.TestCase):
    def run_task(self, task, failure=''):
        with tempfile.TemporaryDirectory() as tmp:
            tmp = Path(tmp)
            fake = tmp / 'docker'
            fake.write_text('''#!/usr/bin/env python3
import json, os, sys
with open(os.environ['MOCK_LOG'], 'a') as log:
    log.write(json.dumps({'project': os.environ.get('COMPOSE_PROJECT_NAME'), 'args': sys.argv[1:]}) + '\\n')
if os.environ.get('MOCK_FAILURE') == 'existing-stopped' and sys.argv[1:4] == ['container', 'ls', '-a']:
    print('synthetic-existing-container')
if os.environ.get('MOCK_FAILURE') and os.environ['MOCK_FAILURE'] in ' '.join(sys.argv[1:]):
    sys.exit(17)
''')
            fake.chmod(0o755)
            env = dict(os.environ, PATH=f'{tmp}:{os.environ["PATH"]}',
                       MOCK_LOG=str(tmp / 'log'), MOCK_FAILURE=failure,
                       SOURCE_REVISION='synthetic-mock', CI_ARTIFACT_ROOT=str(tmp / 'artifacts'))
            result = subprocess.run(['bash', 'scripts/testing/run.sh', task], cwd=ROOT,
                                    env=env, capture_output=True, text=True)
            calls = [json.loads(line) for line in (tmp / 'log').read_text().splitlines()]
            return result, calls

    def test_success_and_failure_remove_resources_and_verify_cleanup(self):
        for failure, expected in [('', 0), ('run --rm', 17), ('up -d', 17), ('down --remove', 1)]:
            result, calls = self.run_task('database', failure)
            self.assertEqual(result.returncode, expected, result.stderr)
            self.assertTrue(any('down' in call['args'] for call in calls))
            for kind in ('container', 'network', 'volume'):
                self.assertTrue(any(call['args'][:2] == [kind, 'ls'] for call in calls))

    def test_artifacts_use_a_disposable_volume_and_copy_before_cleanup(self):
        compose = (ROOT / 'compose.test.yaml').read_text()
        self.assertNotIn('${TEST_ARTIFACT_DIR', compose)
        self.assertIn('artifacts:/artifacts', compose)
        result, calls = self.run_task('unit')
        self.assertEqual(result.returncode, 0, result.stderr)
        copy = next(i for i, call in enumerate(calls) if call['args'][0] == 'cp')
        down = next(i for i, call in enumerate(calls) if 'down' in call['args'])
        self.assertLess(copy, down)

    def test_guards_run_before_database_starts(self):
        result, calls = self.run_task('database', 'run --rm')
        self.assertEqual(result.returncode, 17)
        self.assertFalse(any('up' in call['args'] for call in calls))

    def test_repeat_invocations_have_distinct_names(self):
        projects = [self.run_task('unit')[1][0]['project'] for _ in range(2)]
        self.assertNotEqual(*projects)
        for project in projects:
            self.assertRegex(project, r'^test-[a-z0-9-]+-[a-f0-9]{12}$')
            self.assertLessEqual(len(project), 63)

    def test_stopped_existing_container_blocks_provisioning_without_cleanup(self):
        result, calls = self.run_task('database', 'existing-stopped')
        self.assertEqual(result.returncode, 1)
        self.assertFalse(any('build' in call['args'] or 'up' in call['args'] or 'down' in call['args'] for call in calls))

    def test_guard_probes_do_not_start_database(self):
        for task in ('unit', 'health', 'format', 'analyse'):
            result, calls = self.run_task(task)
            self.assertEqual(result.returncode, 0)
            self.assertFalse(any('up' in call['args'] for call in calls))


if __name__ == '__main__':
    unittest.main()
