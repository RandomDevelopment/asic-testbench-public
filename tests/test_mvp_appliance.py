import importlib.util
import json
from pathlib import Path
import tempfile
import tarfile
import unittest
from unittest.mock import patch
import xml.etree.ElementTree as ET

spec = importlib.util.spec_from_file_location('mvp', Path(__file__).resolve().parents[1] / 'scripts/appliance/build-mvp.py')
mvp = importlib.util.module_from_spec(spec)
spec.loader.exec_module(mvp)


class AppliancePackageTest(unittest.TestCase):
    def test_web_image_with_the_same_version_must_match_the_appliance_notice_lock(self):
        version = '0.1.0-dev.5'
        revision = 'a' * 40
        lock_hash = mvp.sha(mvp.ROOT / 'composer.lock')
        with patch.object(mvp.subprocess, 'check_output', return_value=f'{version}\n{revision}\n{lock_hash}'):
            self.assertEqual(mvp.verify_web_image('image-id', version), revision)
        with patch.object(mvp.subprocess, 'check_output', return_value=f'{version}\n{revision}\n' + '0' * 64):
            with self.assertRaisesRegex(ValueError, 'Composer lock does not match'):
                mvp.verify_web_image('image-id', version)

    def prepare_instance(self, instance):
        import subprocess
        source = (Path(__file__).resolve().parents[1] / 'scripts/appliance/start.sh').read_text()
        configuration = source.split('# Bundled images', 1)[0]
        configuration = configuration.replace('cd /opt/testbench', 'cd ' + str(instance.parent))
        configuration = configuration.replace('/var/lib/testbench/instance', str(instance))
        subprocess.run(['bash', '-e'], input=configuration, text=True, check=True)

    def web_mounts(self, instance):
        return [
            '/run/testbench-debug:/run/testbench-debug:ro',
            f'{instance}/update-public:/run/testbench-update:ro',
            f'{instance}/update-preferences:/run/testbench-update-preferences:rw',
        ]

    def test_legacy_instance_gains_appliance_mode_without_replacing_secrets_or_data(self):
        with tempfile.TemporaryDirectory() as temporary:
            instance = Path(temporary) / 'instance'; instance.mkdir()
            original = 'APP_KEY=retained-instance-key\nDB_PASSWORD=retained-database-password\nTESTBENCH_SETUP_CODE=retained-old-code'
            (instance / 'instance.env').write_text(original)
            document = {'services': {role: {'image': 'retained-image', 'environment': {'RETAINED': 'value'}} for role in ['web', 'worker', 'scheduler', 'proxy']}, 'volumes': {'retained-data': {}}}
            (instance / 'compose.json').write_text(json.dumps(document))
            self.prepare_instance(instance)
            self.assertEqual((instance / 'instance.env').read_text(), original + '\nTESTBENCH_APPLIANCE_MODE=true\n')
            upgraded = json.loads((instance / 'compose.json').read_bytes())
            for role in ['web', 'worker', 'scheduler']:
                self.assertEqual(upgraded['services'][role]['environment'].pop('TESTBENCH_APPLIANCE_MODE'), '${TESTBENCH_APPLIANCE_MODE:-false}')
            self.assertEqual(upgraded['services']['web'].pop('volumes'), self.web_mounts(instance))
            self.assertEqual(upgraded, document)
            preferences = instance / 'update-preferences/preferences.json'
            self.assertEqual(json.loads(preferences.read_bytes()), {'automatic': False})
            self.assertEqual(preferences.stat().st_mode & 0o777, 0o660)
            self.assertEqual(preferences.parent.stat().st_mode & 0o777, 0o755)
            self.assertEqual((instance / 'update-public').stat().st_mode & 0o777, 0o755)
            preferences.write_text('{"automatic":true}')
            (instance / 'update-status.json').write_text('{"state":"current","owner":"root-only","checked_at":123}')
            before = {name: (instance / name).read_bytes() for name in ['instance.env', 'compose.json']}
            self.prepare_instance(instance)
            self.assertEqual(before, {name: (instance / name).read_bytes() for name in before})
            self.assertEqual(json.loads(preferences.read_bytes()), {'automatic': True})
            self.assertEqual(json.loads((instance / 'update-public/status.json').read_bytes()), {'state': 'current', 'checked_at': 123})

    def test_existing_explicit_protection_settings_are_preserved(self):
        with tempfile.TemporaryDirectory() as temporary:
            instance = Path(temporary) / 'instance'; instance.mkdir()
            original = 'APP_KEY=retained-key\nexport TESTBENCH_APPLIANCE_MODE="false"\n'
            (instance / 'instance.env').write_text(original)
            document = {'services': {role: {'environment': {'TESTBENCH_APPLIANCE_MODE': 'false'}} for role in ['web', 'worker', 'scheduler']}}
            (instance / 'compose.json').write_text(json.dumps(document))
            self.prepare_instance(instance)
            self.assertEqual((instance / 'instance.env').read_text(), original)
            document['services']['web']['volumes'] = self.web_mounts(instance)
            self.assertEqual(json.loads((instance / 'compose.json').read_bytes()), document)

    def test_packager_installs_bounded_persistent_journal_and_debug_timer(self):
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            units = root / 'etc/systemd/system'
            (units / 'timers.target.wants').mkdir(parents=True)
            (root / 'usr/lib/testbench-release').mkdir(parents=True)
            mvp.install_debug_logs(root)
            self.assertIn('/var/lib/testbench/journal /var/log/journal', (root / 'etc/fstab').read_text())
            self.assertIn('x-systemd.requires-mounts-for=/var/lib/testbench', (root / 'etc/fstab').read_text())
            journal = (root / 'etc/systemd/journald.conf.d/testbench.conf').read_text()
            self.assertIn('Storage=persistent', journal)
            self.assertIn('SystemMaxUse=128M', journal)
            self.assertTrue((units / 'timers.target.wants/testbench-debug-logs.timer').is_file())

    def test_descriptor_has_disk_and_resources_but_no_fixed_mac(self):
        source = mvp.descriptor(100)
        tree = ET.fromstring(source)
        self.assertEqual(tree.tag, '{http://schemas.dmtf.org/ovf/envelope/1}Envelope')
        self.assertIn('21474836480', source)
        self.assertIn('4096', source)
        self.assertNotIn('<rasd:Address>', source.split('<rasd:Caption>Miner LAN')[1])

    def test_incomplete_ova_is_rejected(self):
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / 'invalid.ova'
            with tarfile.open(path, 'w'):
                pass
            with self.assertRaises(ValueError):
                mvp.validate(path)

    def test_console_collects_ipv4_without_an_optional_ip_command(self):
        import ipaddress
        import subprocess
        source = (Path(__file__).resolve().parents[1] / 'scripts/appliance/console.sh').read_text()
        code = source.split("<<'PYADDR'\n", 1)[1].split('\nPYADDR', 1)[0]
        result = subprocess.run(['python3', '-B', '-c', code], capture_output=True, text=True, check=True)
        for address in result.stdout.split():
            self.assertEqual(ipaddress.ip_address(address).version, 4)
        self.assertNotIn('$(ip ', source)

    def test_appliance_database_retains_the_pinned_base_and_bounded_wait(self):
        source = (Path(__file__).resolve().parents[1] / 'Dockerfile.appliance-database').read_text()
        self.assertIn('mariadb:11.4@sha256:1292844148b311e4ed4300022a996d39083f415a963e970cf47cad1b3b18e3a6', source)
        self.assertIn('for i in {300..0}; do', source)
        self.assertIn('test "$(grep -Fc', source)

    def test_packaging_rejects_a_disk_still_being_built(self):
        with tempfile.TemporaryDirectory() as directory:
            with self.assertRaisesRegex(ValueError, 'not completed'):
                mvp.package(Path(directory))

    def test_package_uses_the_completed_disk_version(self):
        with tempfile.TemporaryDirectory() as temporary:
            directory = Path(temporary)
            (directory / 'build.json').write_text(json.dumps({'version': '0.1.0-dev.42'}))
            def convert(_):
                (directory / 'testbench.vmdk').write_bytes(b'synthetic disk')
            with patch.object(mvp, 'run', side_effect=convert):
                mvp.package(directory)
            ova = directory / 'asic-testbench-0.1.0-dev.42-amd64.ova'
            self.assertTrue(mvp.validate(ova)['archive_valid'])
            self.assertTrue((directory / (ova.name + '.sha256')).is_file())

    def test_package_rejects_a_missing_or_unsafe_version(self):
        with tempfile.TemporaryDirectory() as temporary:
            directory = Path(temporary)
            for version in ['', '../unsafe']:
                (directory / 'build.json').write_text(json.dumps({'version': version}))
                with self.assertRaisesRegex(ValueError, 'valid version'):
                    mvp.package(directory)

    def test_fresh_appliance_enables_local_access_without_generating_a_setup_code(self):
        source = (Path(__file__).resolve().parents[1] / 'scripts/appliance/start.sh').read_text()
        code = source.split("<<'PY'\n", 1)[1].split('\nPY', 1)[0]
        with tempfile.TemporaryDirectory() as temporary:
            code = code.replace('/var/lib/testbench/instance', temporary)
            exec(compile(code, 'first-boot', 'exec'), {})
            environment = (Path(temporary) / 'instance.env').read_text()
            self.assertIn('TESTBENCH_APPLIANCE_MODE=true\n', environment)
            self.assertNotIn('SETUP_CODE', environment)

    def test_guest_dhcp_does_not_match_docker_interfaces(self):
        import fnmatch
        source = (Path(__file__).resolve().parents[1] / 'scripts/appliance/build-mvp.py').read_text()
        names = source.split('Name=', 1)[1].split('\\n', 1)[0].split()
        for name in ['enp0s3', 'ens3', 'eth0']:
            self.assertTrue(any(fnmatch.fnmatchcase(name, pattern) for pattern in names))
        for name in ['veth123abc', 'docker0', 'br-123abc']:
            self.assertFalse(any(fnmatch.fnmatchcase(name, pattern) for pattern in names))


if __name__ == '__main__':
    unittest.main()
