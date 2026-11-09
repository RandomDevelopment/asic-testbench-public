import hashlib
import importlib.util
import json
from pathlib import Path
import tempfile
import unittest

spec = importlib.util.spec_from_file_location('installer', Path(__file__).resolve().parents[1] / 'scripts/appliance/install-updater.py')
installer = importlib.util.module_from_spec(spec); spec.loader.exec_module(installer)


class UpdaterInstallationTest(unittest.TestCase):
    def fixture(self, root):
        source = root / 'kit'; source.mkdir()
        instance = root / 'instance'; instance.mkdir()
        for name in ('instance.env', 'compose.json', 'update-status.json'):
            (instance / name).write_text('retained-instance-data')
        for name in installer.FILES:
            target = source / name; target.parent.mkdir(parents=True, exist_ok=True); target.write_text(name)
        (source / 'checksums.json').write_text(json.dumps({name: hashlib.sha256((source / name).read_bytes()).hexdigest() for name in installer.FILES}))
        return source, instance

    def test_install_preserves_instance_data_trust_and_prior_helper(self):
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary); source, instance = self.fixture(root)
            target = root / 'usr/lib/testbench-release/update.py'; target.parent.mkdir(parents=True); target.write_text('previous updater')
            trust = root / 'etc/testbench-release/trusted-keys.json'; trust.parent.mkdir(parents=True); trust.write_text('owner keys')
            recovery = installer.install_files(source, root, instance)
            self.assertEqual(target.read_text(), 'appliance/update.py')
            self.assertEqual((recovery / 'usr/lib/testbench-release/update.py').read_text(), 'previous updater')
            self.assertEqual(trust.read_text(), 'owner keys')
            self.assertEqual((root / 'usr/local/sbin/testbench-start').stat().st_mode & 0o777, 0o755)
            self.assertTrue(all((instance / name).read_text() == 'retained-instance-data' for name in ('instance.env', 'compose.json', 'update-status.json')))

    def test_tampered_kit_does_not_change_the_existing_helper(self):
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary); source, instance = self.fixture(root)
            target = root / 'usr/lib/testbench-release/update.py'; target.parent.mkdir(parents=True); target.write_text('previous updater')
            (source / 'appliance/feed.py').write_text('tampered')
            with self.assertRaises(ValueError): installer.install_files(source, root, instance)
            self.assertEqual(target.read_text(), 'previous updater')
            self.assertFalse((instance / 'updater-recovery').exists())
