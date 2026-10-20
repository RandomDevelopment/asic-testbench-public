"""Docker identity keeps exact metadata even when readable names need shortening."""
import os
from pathlib import Path
import subprocess
import unittest

ROOT = Path(__file__).resolve().parents[1]


class CiIdentityTests(unittest.TestCase):
    def identity(self, **metadata):
        env = {key: value for key, value in os.environ.items()
               if not key.startswith(('GITHUB_', 'CI_FLEET_'))}
        result = subprocess.run(
            ['bash', '-euo', 'pipefail', '-c',
             'source scripts/testing/identity.sh; set_ci_identity test 012345abcdef; '
             'printf "%s\\0" "$COMPOSE_PROJECT_NAME" "${CI_DOCKER_LABELS[@]}"'],
            cwd=ROOT, env=dict(env, **metadata), capture_output=True, check=True)
        name, *args = result.stdout.decode().rstrip('\0').split('\0')
        self.assertEqual(args[::2], ['--label'] * 5)
        labels = dict(item.split('=', 1) for item in args[1::2])
        self.assertLessEqual(len(name), 63)
        self.assertRegex(name, r'^test-[a-z0-9-]+-012345abcdef$')
        return name, {key.removeprefix('io.randomdevelopment.ci-fleet.'): value
                      for key, value in labels.items()}

    def test_full_run_attempt_and_shard_survive_readable_name(self):
        name, labels = self.identity(
            GITHUB_REPOSITORY='RandomDevelopment/asic-testbench',
            GITHUB_RUN_ID='12345678901', GITHUB_RUN_ATTEMPT='12',
            CI_FLEET_TASK='containers', CI_FLEET_SHARD_INDEX='2', CI_FLEET_SHARD_TOTAL='3')
        self.assertIn('-12345678901-12-containers-2of3-', name)
        self.assertEqual(labels, dict(repository='RandomDevelopment/asic-testbench',
                                     **{'run-id': '12345678901', 'run-attempt': '12'},
                                     task='containers', shard='2/3'))

    def test_long_identity_hashes_every_full_field(self):
        metadata = dict(GITHUB_REPOSITORY='owner/long-repository-name',
                        GITHUB_RUN_ID='12345678901234567890', GITHUB_RUN_ATTEMPT='12345',
                        CI_FLEET_TASK='repository-contract', CI_FLEET_SHARD_INDEX='1',
                        CI_FLEET_SHARD_TOTAL='4')
        name, labels = self.identity(**metadata)
        self.assertRegex(name, r'^test-long-reposit-[a-f0-9]{16}-012345abcdef$')
        self.assertEqual(labels['task'], metadata['CI_FLEET_TASK'])
        self.assertEqual(self.identity(**metadata)[0], name)
        for key in metadata:
            with self.subTest(field=key):
                updated = dict(metadata, **{key: metadata[key] + '9'})
                self.assertNotEqual(self.identity(**updated)[0], name)

    def test_defaults_identify_local_execution(self):
        name, labels = self.identity()
        self.assertIn('-local-1-local-1of1-', name)
        self.assertEqual(labels, dict(repository='local/asic-testbench',
                                     **{'run-id': 'local', 'run-attempt': '1'},
                                     task='local', shard='1/1'))

    def test_labels_preserve_values_as_single_arguments(self):
        task = 'task with spaces/$dollar;quote"'
        _, labels = self.identity(CI_FLEET_TASK=task)
        self.assertEqual(labels['task'], task)


if __name__ == '__main__':
    unittest.main()
