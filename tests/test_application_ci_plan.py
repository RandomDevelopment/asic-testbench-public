"""The fleet plan consumes existing application commands and retains evidence."""
import json
import os
import subprocess
import tempfile
from pathlib import Path
import unittest

ROOT = Path(__file__).resolve().parents[1]


class ApplicationPlan(unittest.TestCase):
    def test_plan_contains_canonical_tasks_and_deterministic_counts(self):
        tasks = {task['id']: task for task in json.loads((ROOT / 'scripts/ci/plan.json').read_text())['tasks']}
        expected = {'repository-contract': 4, 'application': 1, 'database': 1,
                    'format': 1, 'analyse': 1, 'syntax': 1, 'policy': 1,
                    'security': 1, 'browser': 1, 'containers': 1, 'lifecycle': 3}
        self.assertEqual({key: task['shards'] for key, task in tasks.items()}, expected)
        for task in tasks.values():
            self.assertIn('full', task['groups'])
            self.assertLessEqual(task['estimated_minutes_per_shard'], 4)

    def test_payload_timeout_is_failing_and_retains_result(self):
        with tempfile.TemporaryDirectory() as directory:
            directory = Path(directory)
            timeout = directory / 'timeout'
            timeout.write_text('#!/bin/sh\nexit 124\n')
            timeout.chmod(0o755)
            env = dict(os.environ, PATH=f'{directory}:{os.environ["PATH"]}',
                       CI_ARTIFACT_ROOT=str(directory / 'artifacts'), SOURCE_REVISION='timeout-probe')
            result = subprocess.run(['bash', 'scripts/ci/run.sh', 'format', '--shard', '1/1'],
                                    cwd=ROOT, env=env, capture_output=True, text=True)
            self.assertEqual(result.returncode, 124, result.stderr)
            artifacts = list((directory / 'artifacts/ci').glob('*/result.json'))
            self.assertEqual(len(artifacts), 1)
            recorded = json.loads(artifacts[0].read_text())
            self.assertEqual(recorded['exit_code'], 124)
            self.assertEqual(recorded['revision'], 'timeout-probe')

    def test_task_results_and_artifacts_are_required(self):
        runner = (ROOT / 'scripts/ci/run.sh').read_text()
        self.assertIn('result.json', runner)
        self.assertIn('duration_seconds', runner)
        self.assertIn('CI_FLEET_SHARD_INDEX', runner)
        self.assertNotIn('max-parallel', (ROOT / '.github/workflows/ci-fleet-experimental.yml').read_text())
        self.assertIn('upload-artifact', (ROOT / '.github/workflows/ci-fleet-experimental.yml').read_text())
        self.assertIn('if: always()', (ROOT / '.github/workflows/ci-fleet-experimental.yml').read_text())


if __name__ == '__main__':
    unittest.main()
