import fcntl
import hashlib
import importlib.util
import json
from pathlib import Path
import shutil
import subprocess
import tempfile
import time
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
        for name in installer.FILES:
            target = source / name; target.parent.mkdir(parents=True, exist_ok=True); target.write_text(name)
        (source / 'checksums.json').write_text(json.dumps({name: hashlib.sha256((source / name).read_bytes()).hexdigest() for name in installer.FILES}))
        return source, instance

    def connection_fixture(self, root, source):
        scripts = Path(__file__).resolve().parents[1] / 'scripts'
        for name in installer.FILES:
            shutil.copyfile(scripts / name, source / name)
        (source / 'checksums.json').write_text(json.dumps({name: hashlib.sha256((source / name).read_bytes()).hexdigest() for name in installer.FILES}))
        connection = root / 'approved-access'; connection.mkdir(mode=0o700)
        private = root / 'disposable-test-key.pem'
        subprocess.run(['openssl', 'genpkey', '-algorithm', 'ED25519', '-out', str(private)], check=True, capture_output=True)
        public = subprocess.check_output(['openssl', 'pkey', '-in', str(private), '-pubout']).decode()
        der = subprocess.check_output(['openssl', 'pkey', '-in', str(private), '-pubout', '-outform', 'DER'])
        private.unlink()
        now = int(time.time())
        (connection / 'trusted-keys.json').write_text(json.dumps({hashlib.sha256(der).hexdigest(): {'public_key': public, 'not_before': now - 1, 'expires_at': now + 3600, 'revoked': False}}))
        (connection / 'policy.json').write_text(json.dumps({'builder_id': 'https://example.invalid/disposable-test-builder', 'revoked_digests': ['a' * 64]}))
        (connection / 'github-read-token').write_text('disposable-test-only-token')
        (connection / 'github-read-token').chmod(0o600)
        return connection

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

    def test_explicit_connection_installs_validated_access_without_changing_instance_data(self):
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary); source, instance = self.fixture(root)
            connection = self.connection_fixture(root, source)
            installer.install_files(source, root, instance, connect=connection)
            trust = root / 'etc/testbench-release'
            self.assertEqual(json.loads((trust / 'feed.json').read_text()), {'release_tag': 'development', 'automatic': True, 'token_file': str(trust / 'github-read-token')})
            self.assertEqual((trust / 'trusted-keys.json').read_bytes(), (connection / 'trusted-keys.json').read_bytes())
            self.assertEqual((trust / 'policy.json').read_bytes(), (connection / 'policy.json').read_bytes())
            self.assertEqual((trust / 'build-lock.json').read_bytes(), (source / 'release/build-lock.json').read_bytes())
            self.assertEqual((trust / 'github-read-token').read_text(), 'disposable-test-only-token')
            self.assertTrue(all(path.stat().st_mode & 0o777 == 0o600 for path in trust.iterdir()))
            self.assertTrue(all((instance / name).read_text() == 'retained-instance-data' for name in ('instance.env', 'compose.json', 'update-status.json')))

    def test_existing_release_configuration_is_never_overwritten_by_connect(self):
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary); source, instance = self.fixture(root)
            connection = self.connection_fixture(root, source)
            target = root / 'usr/lib/testbench-release/update.py'; target.parent.mkdir(parents=True); target.write_text('previous updater')
            trust = root / 'etc/testbench-release'; trust.mkdir(parents=True)
            (trust / 'policy.json').write_text('retained policy and revocations')
            with self.assertRaises(ValueError): installer.install_files(source, root, instance, connect=connection)
            self.assertEqual((trust / 'policy.json').read_text(), 'retained policy and revocations')
            self.assertEqual(target.read_text(), 'previous updater')
            self.assertFalse((instance / 'updater-recovery').exists())

    def test_invalid_connection_is_rejected_before_any_helper_or_trust_change(self):
        for invalid in ('public_token', 'symlink_token', 'expired_keys', 'mismatched_key', 'bad_builder', 'bad_revocation', 'unreviewed_lock'):
            with self.subTest(invalid=invalid), tempfile.TemporaryDirectory() as temporary:
                root = Path(temporary); source, instance = self.fixture(root)
                connection = self.connection_fixture(root, source)
                if invalid == 'public_token': (connection / 'github-read-token').chmod(0o644)
                if invalid == 'symlink_token':
                    (connection / 'github-read-token').rename(root / 'token')
                    (connection / 'github-read-token').symlink_to(root / 'token')
                if invalid == 'expired_keys':
                    keys = json.loads((connection / 'trusted-keys.json').read_text())
                    next(iter(keys.values()))['expires_at'] = int(time.time()) - 1
                    (connection / 'trusted-keys.json').write_text(json.dumps(keys))
                if invalid == 'mismatched_key':
                    keys = json.loads((connection / 'trusted-keys.json').read_text())
                    (connection / 'trusted-keys.json').write_text(json.dumps({'0' * 64: next(iter(keys.values()))}))
                if invalid == 'bad_builder':
                    (connection / 'policy.json').write_text('{"builder_id":"https://user:secret@example.invalid/","revoked_digests":[]}')
                if invalid == 'bad_revocation':
                    (connection / 'policy.json').write_text('{"builder_id":"https://example.invalid/builder","revoked_digests":["invalid"]}')
                if invalid == 'unreviewed_lock':
                    (source / 'release/build-lock.json').write_text('{}')
                    (source / 'checksums.json').write_text(json.dumps({name: hashlib.sha256((source / name).read_bytes()).hexdigest() for name in installer.FILES}))
                with self.assertRaises((ValueError, OSError)): installer.install_files(source, root, instance, connect=connection)
                self.assertFalse((root / 'usr/lib/testbench-release/update.py').exists())
                self.assertFalse((root / 'etc/testbench-release').exists())
                self.assertFalse((instance / 'updater-recovery').exists())

    def test_failed_connection_restores_helpers_and_permissions_and_removes_new_access(self):
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary); source, instance = self.fixture(root)
            connection = self.connection_fixture(root, source)
            old = root / 'usr/local/sbin/testbench-start'; old.parent.mkdir(parents=True); old.write_text('old executable helper'); old.chmod(0o700)
            replace = installer.os.replace
            def fail_feed(source, destination):
                if Path(destination).name == 'feed.json': raise OSError('injected write failure')
                return replace(source, destination)
            with patch.object(installer.os, 'replace', side_effect=fail_feed):
                with self.assertRaises(OSError): installer.install_files(source, root, instance, connect=connection)
            self.assertEqual(old.read_text(), 'old executable helper')
            self.assertEqual(old.stat().st_mode & 0o777, 0o700)
            self.assertFalse(any((root / 'etc/testbench-release').iterdir()))
            self.assertEqual((connection / 'github-read-token').read_text(), 'disposable-test-only-token')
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
