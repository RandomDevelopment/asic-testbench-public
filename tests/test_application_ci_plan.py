"""The fleet plan consumes existing application commands and retains evidence."""
import json
from pathlib import Path
import unittest

ROOT = Path(__file__).resolve().parents[1]


class ApplicationPlan(unittest.TestCase):
    def test_plan_contains_canonical_tasks_and_deterministic_counts(self):
        tasks = {task['id']: task for task in json.loads((ROOT / 'scripts/ci/plan.json').read_text())['tasks']}
        expected = {'repository-contract': 2, 'application': 1, 'database': 1,
                    'format': 1, 'analyse': 1, 'syntax': 1, 'policy': 1,
                    'security': 1, 'browser': 1, 'containers': 1, 'lifecycle': 1}
        self.assertEqual({key: task['shards'] for key, task in tasks.items()}, expected)
        for task in tasks.values():
            self.assertIn('full', task['groups'])
            self.assertLessEqual(task['estimated_minutes_per_shard'], 4)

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
