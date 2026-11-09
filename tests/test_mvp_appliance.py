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
