import fcntl
import hashlib
import importlib.util
import json
import shutil
import subprocess
import sys
from pathlib import Path
import tempfile
import unittest
from unittest.mock import patch

spec = importlib.util.spec_from_file_location('installer', Path(__file__).resolve().parents[1] / 'scripts/appliance/install-updater.py')
installer = importlib.util.module_from_spec(spec); spec.loader.exec_module(installer)


class UpdaterInstallationTest(unittest.TestCase):
    def fixture(self, root):
        source = root / 'kit'; source.mkdir()
        instance = root / 'instance'; instance.mkdir()
        for name in ('instance.env', 'compose.json', 'update-status.json'):
            (instance / name).write_text('retained-instance-data')
        for name in (installer.FILES | installer.POLICY_FILES):
            target = source / name; target.parent.mkdir(parents=True, exist_ok=True); target.write_text(name)
        (source / 'checksums.json').write_text(json.dumps({name: hashlib.sha256((source / name).read_bytes()).hexdigest() for name in (installer.FILES | installer.POLICY_FILES)}))
        return source, instance

    def test_install_preserves_instance_data_preferences_and_prior_helper(self):
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary); source, instance = self.fixture(root)
            target = root / 'usr/lib/testbench-release/update.py'; target.parent.mkdir(parents=True); target.write_text('previous updater')
            preferences = instance / 'update-preferences/preferences.json'
            preferences.parent.mkdir()
            preferences.write_text('{"automatic":false}')
            recovery = installer.install_files(source, root, instance)
            self.assertEqual(target.read_text(), 'appliance/update.py')
            self.assertEqual((recovery / 'usr/lib/testbench-release/update.py').read_text(), 'previous updater')
            self.assertEqual(preferences.read_text(), '{"automatic":false}')
            self.assertFalse((root / 'etc/testbench-release').exists())
            self.assertTrue((root / 'usr/lib/testbench-release/debug-logs.py').is_file())
            self.assertTrue((root / 'usr/lib/testbench-release/cups-sync.py').is_file())
            self.assertTrue((root / 'usr/lib/testbench-release/console_banner.py').is_file())
            self.assertTrue((root / 'etc/systemd/system/testbench-cups-sync.service').is_file())
            self.assertTrue((root / 'etc/systemd/system/testbench-cups-sync.path').is_file())
            self.assertEqual((root / 'usr/local/sbin/testbench-start').stat().st_mode & 0o777, 0o755)
            self.assertTrue(all((instance / name).read_text() == 'retained-instance-data' for name in ('instance.env', 'compose.json', 'update-status.json')))

    def test_installed_updater_loads_from_the_kit_layout(self):
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            source, instance = self.fixture(root)
            for name in (installer.FILES | installer.POLICY_FILES):
                if not name.startswith('app/'):
                    shutil.copyfile(installer.kit_source(Path(__file__).resolve().parents[1], name), source / name)
            (source / 'checksums.json').write_text(json.dumps({
                name: hashlib.sha256((source / name).read_bytes()).hexdigest() for name in (installer.FILES | installer.POLICY_FILES)
            }))
            installer.install_files(source, root, instance)
            result = subprocess.run([sys.executable, '-B', str(root / 'usr/lib/testbench-release/update.py'), '--help'],
                                    capture_output=True, text=True)
            self.assertEqual(result.returncode, 0, result.stderr)
            self.assertIn('--recover-only', result.stdout)

    def test_tampered_kit_does_not_change_the_existing_helper(self):
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary); source, instance = self.fixture(root)
            target = root / 'usr/lib/testbench-release/update.py'; target.parent.mkdir(parents=True); target.write_text('previous updater')
            (source / 'appliance/feed.py').write_text('tampered')
            with self.assertRaises(ValueError): installer.install_files(source, root, instance)
            self.assertEqual(target.read_text(), 'previous updater')
            self.assertFalse((instance / 'updater-recovery').exists())

    def test_host_with_an_unpatched_local_cups_bridge_keeps_its_prior_helpers(self):
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            source, instance = self.fixture(root)
            bridge = root / 'etc/systemd/system/multi-user.target.wants/testbench-cups-sync.path'
            bridge.parent.mkdir(parents=True)
            bridge.touch()
            with self.assertRaisesRegex(ValueError, 'requires the patched appliance root filesystem'):
                installer.install_files(source, root, instance)
            self.assertFalse((instance / 'updater-recovery').exists())

    def test_failed_install_restores_prior_helpers_without_enabling_updates(self):
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            source, instance = self.fixture(root)
            old = root / 'usr/local/sbin/testbench-start'
            old.parent.mkdir(parents=True)
            old.write_text('old executable helper')
            old.chmod(0o700)
            replace = installer.os.replace

            def fail_unit(staged, destination):
                if Path(destination).name == 'testbench-update.timer':
                    raise OSError('injected write failure')
                return replace(staged, destination)

            with patch.object(installer.os, 'replace', side_effect=fail_unit), self.assertRaises(OSError):
                installer.install_files(source, root, instance)
            self.assertEqual(old.read_text(), 'old executable helper')
            self.assertEqual(old.stat().st_mode & 0o777, 0o700)
            self.assertFalse((root / 'usr/lib/testbench-release/update.py').exists())
            self.assertFalse((instance / 'update-preferences').exists())

    def test_timer_starts_only_after_the_installer_releases_its_updater_lock(self):
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary); source, instance = self.fixture(root)
            def guest_path(value):
                return {'/': root, '/var/lib/testbench/instance': instance, '/opt/testbench/compose.json': instance / 'compose.json'}.get(str(value), Path(value))
            calls = []
            def systemctl(command, **options):
                with (instance / 'updater.lock').open('a') as lock:
                    fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
                calls.append(command)
            with patch.object(installer, 'Path', side_effect=guest_path), patch.object(installer.os, 'geteuid', return_value=0), patch.object(installer.subprocess, 'run', side_effect=systemctl), patch('sys.argv', ['install.py', '--source', str(source)]):
                installer.main()
            self.assertEqual(calls[-1], ['systemctl', 'enable', '--now', 'testbench-update.timer'])
