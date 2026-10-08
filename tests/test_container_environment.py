"""Static container safety checks precede lifecycle execution."""
from pathlib import Path
import unittest

ROOT = Path(__file__).resolve().parents[1]


class ContainerEnvironment(unittest.TestCase):
    def test_application_services_and_disabled_adapter_boundaries_exist(self):
        compose = (ROOT / 'compose.yaml').read_text()
        for service in ('web', 'worker', 'scheduler', 'database', 'proxy', 'miner-agent', 'firmware-worker'):
            self.assertIn('  '+service+':', compose)
        self.assertIn('profiles: [disabled-adapters]', compose)
        self.assertIn('internal: true', compose)
        for unsafe in ('container_name:', 'network_mode: host', 'privileged:', 'devices:', 'ports:', 'external:', '/var/run/docker.sock'):
            self.assertNotIn(unsafe, compose)

    def test_runtime_is_pinned_and_non_root(self):
        dockerfile = (ROOT / 'Dockerfile').read_text()
        self.assertIn('@sha256:', dockerfile)
        self.assertIn('USER 65534:65534', dockerfile)
        self.assertIn('composer install', dockerfile)
        self.assertIn('--no-dev', dockerfile)


if __name__ == '__main__':
    unittest.main()
