#!/usr/bin/env python3
"""Regression tests for the replay fixture corpus and its validator.

Run offline with: python3 -m unittest tests.test_validate_fixtures -v
"""

import importlib.util
import json
import re
import shutil
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path

REPO_ROOT = Path(__file__).resolve().parent.parent
VALIDATOR_PATH = REPO_ROOT / "tests" / "fixtures" / "scripts" / "validate-fixtures.py"
WRAPPER_PATH = REPO_ROOT / "tests" / "scripts" / "validate-fixtures.py"
FIXTURES_DIR = REPO_ROOT / "tests" / "fixtures"


def load_validator():
    spec = importlib.util.spec_from_file_location("validate_fixtures", VALIDATOR_PATH)
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module


class TestFixtureDiscovery(unittest.TestCase):
    def test_discovers_nested_category_fixtures(self):
        """The validator must traverse category subdirectories, not just the root."""
        validator = load_validator()
        files = validator.discover_fixture_files()
        names = [p.name for p in files]
        self.assertEqual(len(files), 18, f"expected 18 fixtures, got {len(files)}: {names}")
        self.assertNotIn("manifest.json", names)
        # Every fixture lives in a category subdirectory, not the fixtures root.
        for p in files:
            self.assertNotEqual(p.parent, FIXTURES_DIR, f"{p} is not in a category directory")


class TestSourceHashRule(unittest.TestCase):
    def test_source_hash_is_canonical_and_verifiable(self):
        """sourceHash must equal SHA-256 of the fixture JSON minus the
        sourceHash field (compact, sorted keys) -- not a placeholder and not
        a self-referential whole-file hash."""
        validator = load_validator()
        for path in validator.discover_fixture_files():
            with open(path) as f:
                fixture = json.load(f)
            expected = validator.canonical_source_hash(fixture)
            self.assertEqual(
                fixture.get("sourceHash"),
                expected,
                f"{path}: sourceHash does not match canonical rule",
            )
            self.assertNotEqual(
                fixture.get("sourceHash"),
                "e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855",
                f"{path}: sourceHash is still the empty-string placeholder",
            )


class TestReplayInputs(unittest.TestCase):
    def test_every_fixture_has_concrete_replay_events(self):
        """Fixtures must carry replayable input events, not only metadata."""
        validator = load_validator()
        for path in validator.discover_fixture_files():
            with open(path) as f:
                fixture = json.load(f)
            events = fixture.get("replayInputs", {}).get("events")
            self.assertIsInstance(events, list, f"{path}: missing replayInputs.events")
            self.assertTrue(events, f"{path}: replayInputs.events is empty")
            self.assertEqual(
                [e["event"] for e in events],
                fixture["eventOrder"],
                f"{path}: replayInputs.events does not cover eventOrder",
            )
            for event in events:
                self.assertIn("payload", event, f"{path}: event {event['event']} has no payload")
                self.assertTrue(
                    event["payload"],
                    f"{path}: event {event['event']} has an empty payload",
                )

    def test_replay_timestamps_are_monotonic(self):
        """Relative event timestamps must be non-decreasing so a replay
        engine that schedules by timestamp preserves eventOrder."""
        validator = load_validator()
        for path in validator.discover_fixture_files():
            with open(path) as f:
                fixture = json.load(f)
            stamps = []
            for event in fixture.get("replayInputs", {}).get("events", []):
                m = re.fullmatch(r"\+(\d+)s", event["payload"].get("timestamp", ""))
                self.assertIsNotNone(
                    m, f"{path}: event {event['event']} has a malformed relative timestamp"
                )
                stamps.append(int(m.group(1)))
            self.assertEqual(
                stamps,
                sorted(stamps),
                f"{path}: replay timestamps are not monotonic: {stamps}",
            )


class TestAggregateConsistency(unittest.TestCase):
    def test_share_count_aggregates_match_sample_sum(self):
        """Aggregates recorded on replay events must equal what the samples
        sum to, or parser tests computing the deterministic aggregate will
        disagree with the fixture oracle."""
        healthy = json.loads((FIXTURES_DIR / "s21" / "healthy-pass.json").read_text())
        events = {e["event"]: e for e in healthy["replayInputs"]["events"]}
        sample_total = sum(
            int(s["sharesAccepted"]) for s in events["mining-samples"]["payload"]["samples"]
        )
        self.assertGreater(sample_total, 0)
        # Aggregate share counts on post-sampling events must equal the
        # sample total; the pre-test event legitimately records 0.
        for name in ("timed-test-completed", "final-pause", "stopped-state-verified",
                     "mining-samples"):
            value = events[name]["payload"].get("shareCount")
            if isinstance(value, int):
                self.assertEqual(
                    value,
                    sample_total,
                    f"event '{name}' shareCount {value} != sample total {sample_total}",
                )
        self.assertEqual(events["timed-test-started"]["payload"]["shareCount"], 0)
        self.assertEqual(healthy["dataTypes"]["shareCount"], "integer")


class TestSchemaTypeEnforcement(unittest.TestCase):
    def test_dataTypes_values_are_schema_strings(self):
        """manifest.json requires every dataTypes value to be a string; the
        validator must reject fixtures that violate the declared schema."""
        validator = load_validator()
        for path in validator.discover_fixture_files():
            with open(path) as f:
                fixture = json.load(f)
            for key, value in (fixture.get("dataTypes") or {}).items():
                self.assertIsInstance(
                    value,
                    str,
                    f"{path}: dataTypes['{key}'] must be a string per manifest.json, got {value!r}",
                )


class TestManifestInventory(unittest.TestCase):
    def test_manifest_inventory_matches_disk_bidirectionally(self):
        """The manifest must carry an actual fixture inventory that matches
        discover_fixture_files() by name and canonical hash."""
        validator = load_validator()
        errors = validator.validate_corpus()[0]
        inventory_errors = [e for e in errors if "inventory" in e]
        self.assertEqual(
            inventory_errors,
            [],
            "manifest inventory does not match the discovered corpus",
        )
 
 
class TestValidatorBehavior(unittest.TestCase):
    def test_validator_detects_tampered_fixture(self):
        """The validator must actually reach fixture files: a tampered copy
        in a temp tree must produce errors, and the real corpus must pass."""
        validator = load_validator()
        errors, checked = validator.validate_corpus()
        self.assertEqual(errors, [])
        self.assertGreaterEqual(checked, 18)

        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = Path(tmp) / "fixtures"
            shutil.copytree(FIXTURES_DIR, tmp_fixtures)
            victim = next(tmp_fixtures.rglob("healthy-pass.json"))
            with open(victim) as f:
                fixture = json.load(f)
            del fixture["expectedResult"]
            with open(victim, "w") as f:
                json.dump(fixture, f, indent=2)

            spec = importlib.util.spec_from_file_location(
                "vf_tmp", VALIDATOR_PATH
            )
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.FIXTURES_DIR = tmp_fixtures
            module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
            errors, checked = module.validate_corpus()
            self.assertTrue(errors, "tampered fixture was not detected")
            self.assertIn("expectedResult", " ".join(errors))


class TestEntryPoints(unittest.TestCase):
    def test_wrapper_entry_point_passes_on_real_corpus(self):
        result = subprocess.run(
            [sys.executable, str(WRAPPER_PATH)],
            capture_output=True,
            text=True,
            cwd=REPO_ROOT,
        )
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)

    def test_reports_do_not_claim_functional_backend(self):
        report = (REPO_ROOT / "REPORT.md").read_text()
        self.assertNotIn("FUNCTIONAL", report)


if __name__ == "__main__":
    unittest.main()
