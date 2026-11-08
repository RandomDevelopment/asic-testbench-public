import importlib.util
from pathlib import Path
import tempfile
import tarfile
import unittest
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


if __name__ == '__main__':
    unittest.main()
