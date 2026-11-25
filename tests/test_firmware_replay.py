"""Validate the typed firmware replay inventory alongside the Phase 0 corpus."""

import hashlib
import importlib.util
import json
from collections import Counter
from datetime import datetime
from pathlib import Path
import unittest


ROOT = Path(__file__).resolve().parent.parent
SPEC = importlib.util.spec_from_file_location(
    "firmware_fixture_validator",
    ROOT / "tests/fixtures/scripts/validate-fixtures.py",
)
VALIDATOR = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(VALIDATOR)

CAPTURE_FIELDS = {
    "observation": {"model", "firmware_version", "firmware_build"},
    "vnish-info": {"fw_name", "fw_version", "build_name", "model", "platform"},
}


class FirmwareReplayInventoryTest(unittest.TestCase):
    def test_firmware_inventory_hashes_provenance_and_redaction(self):
        path = ROOT / "tests/firmware-replay/manifest.json"
        manifest = json.loads(
            path.read_text(), object_pairs_hook=VALIDATOR.reject_duplicate_object_members
        )
        self.assertEqual(manifest["schema_version"], "firmware-replay-1.0")
        self.assertEqual(manifest["source_class"], "mixed")
        self.assertIs(manifest["hardware_validated"], False)
        self.assertEqual(
            Counter(case["source_class"] for case in manifest["cases"]),
            {"synthetic": 24, "sanitized-capture": 2},
        )
        self.assertTrue({
            "stock-full-response",
            "megaminer-asicrs-wrapper-response",
            "braiins-restore-success-and-failure",
            "hashcore-install-success-and-failure",
            "interrupted-and-ambiguous-vendor-output",
            "post-reboot-mismatch",
        }.issubset(manifest["capture_gaps"]))
        names = [case["name"] for case in manifest["cases"]]
        self.assertEqual(names, sorted(set(names)))
        for case in manifest["cases"]:
            with self.subTest(case=case["name"]):
                body = {key: value for key, value in case.items() if key != "source_sha256"}
                self.assertEqual(
                    case["source_sha256"], VALIDATOR.canonical_json_hash(body)
                )
                self.assertEqual(
                    VALIDATOR.validate_redacted_content(case, case["name"]), []
                )
                if case["kind"] == "classification":
                    self.assertEqual(
                        case["raw_sha256"],
                        hashlib.sha256(case["payload"].encode()).hexdigest(),
                    )
                else:
                    self.assertEqual(case["source_class"], "synthetic")
                    self.assertEqual(case["driver_version"], "fake-firmware-1.0")
                    self.assertTrue(case["tool_versions"])
                if case["source_class"] == "sanitized-capture":
                    self.assertEqual(case["kind"], "classification")
                    self.assertIs(case["hardware_validated"], False)
                    self.assertTrue(case["tool_versions"])
                    self.assertTrue(case["driver_version"])
                    provenance = case["provenance"]
                    self.assertRegex(provenance["original_source_sha256"], r"^[0-9a-f]{64}$")
                    self.assertNotEqual(provenance["original_source_sha256"], case["raw_sha256"])
                    self.assertTrue(provenance["source_parser_version"])
                    self.assertTrue(provenance["sanitization"])
                    times = [datetime.fromisoformat(event["at"]) for event in provenance["events"]]
                    self.assertTrue(times)
                    self.assertTrue(all(time.utcoffset() is not None for time in times))
                    self.assertEqual(times, sorted(times))
                    # Check parsed member names as well as the JSON string in the manifest.
                    payload = json.loads(
                        case["payload"], object_pairs_hook=VALIDATOR.reject_duplicate_object_members
                    )
                    self.assertEqual(payload.keys(), CAPTURE_FIELDS[case["format"]])
                    self.assertEqual(VALIDATOR.validate_redacted_content(payload, case["name"]), [])


if __name__ == "__main__":
    unittest.main()
