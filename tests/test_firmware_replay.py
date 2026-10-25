"""Validate the typed firmware replay inventory alongside the Phase 0 corpus."""

import hashlib
import importlib.util
import json
from pathlib import Path
import unittest


ROOT = Path(__file__).resolve().parent.parent
SPEC = importlib.util.spec_from_file_location(
    "firmware_fixture_validator",
    ROOT / "tests/fixtures/scripts/validate-fixtures.py",
)
VALIDATOR = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(VALIDATOR)


class FirmwareReplayInventoryTest(unittest.TestCase):
    def test_firmware_inventory_hashes_provenance_and_redaction(self):
        path = ROOT / "tests/firmware-replay/manifest.json"
        manifest = json.loads(
            path.read_text(), object_pairs_hook=VALIDATOR.reject_duplicate_object_members
        )
        self.assertEqual(manifest["schema_version"], "firmware-replay-1.0")
        self.assertEqual(manifest["source_class"], "synthetic")
        self.assertIs(manifest["hardware_validated"], False)
        self.assertEqual(len(manifest["cases"]), 24)
        self.assertEqual(len(manifest["capture_gaps"]), 6)
        names = [case["name"] for case in manifest["cases"]]
        self.assertEqual(names, sorted(set(names)))
        for case in manifest["cases"]:
            with self.subTest(case=case["name"]):
                body = {key: value for key, value in case.items() if key != "source_sha256"}
                self.assertEqual(
                    case["source_sha256"], VALIDATOR.canonical_json_hash(body)
                )
                self.assertEqual(case["source_class"], "synthetic")
                self.assertEqual(
                    VALIDATOR.validate_redacted_content(case, case["name"]), []
                )
                if case["kind"] == "classification":
                    self.assertEqual(
                        case["raw_sha256"],
                        hashlib.sha256(case["payload"].encode()).hexdigest(),
                    )
                else:
                    self.assertEqual(case["driver_version"], "fake-firmware-1.0")
                    self.assertTrue(case["tool_versions"])


if __name__ == "__main__":
    unittest.main()
