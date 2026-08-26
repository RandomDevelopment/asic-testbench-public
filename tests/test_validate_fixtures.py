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
 
 
class TestReportOracle(unittest.TestCase):
    def test_report_rendered_carries_expected_report_contents(self):
        """The reporting/pass-and-fail oracle must contain deterministic
        expected report contents (text/PDF), normalized faults, and raw
        evidence references, so a renderer dropping fields or producing
        wrong content cannot satisfy the fixture."""
        fixture = json.loads((FIXTURES_DIR / "reporting" / "pass-and-fail.json").read_text())
        events = {e["event"]: e for e in fixture["replayInputs"]["events"]}
        rendered = events["report-rendered"]["payload"]
        expected = rendered.get("expectedReport")
        self.assertIsInstance(expected, dict, "report-rendered lacks expectedReport")
        text_lines = expected.get("text")
        self.assertIsInstance(text_lines, list)
        self.assertTrue(text_lines, "expectedReport.text is empty")
        self.assertTrue(all(isinstance(line, str) and line for line in text_lines))
        pdf = expected.get("pdf")
        self.assertIsInstance(pdf, dict, "expectedReport.pdf missing")
        self.assertIn("title", pdf)
        # Normalized faults and raw-evidence references must be present.
        self.assertIsInstance(rendered.get("normalizedFaults"), list)
        refs = rendered.get("rawEvidenceRefs")
        self.assertIsInstance(refs, list)
        self.assertTrue(refs, "rawEvidenceRefs is empty")
        # The oracle must pin identity fields so content can be compared.
        self.assertEqual(rendered.get("runId"), "run-synthetic-201")
        self.assertEqual(rendered.get("profileVersion"), "profile-synthetic-1")
        self.assertEqual(rendered.get("shareCount"), 240)
        # Every new payload key must still be declared in dataTypes.
        for key in ("expectedReport", "normalizedFaults", "rawEvidenceRefs"):
            self.assertIn(key, fixture["dataTypes"])


class TestMiningSampleTelemetry(unittest.TestCase):
    def test_mining_samples_carry_board_chip_and_fan_data(self):
        """The s21/healthy-pass time series must include per-sample board,
        chip, and fan observations as required by the replay fixture plan,
        so telemetry parsing regressions are replayable."""
        fixture = json.loads((FIXTURES_DIR / "s21" / "healthy-pass.json").read_text())
        events = {e["event"]: e for e in fixture["replayInputs"]["events"]}
        samples = events["mining-samples"]["payload"]["samples"]
        self.assertGreater(len(samples), 0)
        total_chips = 0
        for sample in samples:
            boards = sample.get("boards")
            self.assertIsInstance(
                boards, list, f"sample {sample['t']} lacks per-board observations"
            )
            self.assertEqual(len(boards), 3, f"sample {sample['t']} must cover 3 boards")
            for board in boards:
                self.assertIsInstance(board.get("boardId"), int)
                self.assertIsInstance(board.get("chipCount"), int)
                self.assertGreater(board["chipCount"], 0)
                fans = board.get("fanRpm")
                self.assertIsInstance(fans, list, f"board lacks fan observations: {board}")
                self.assertTrue(all(isinstance(rpm, int) and rpm > 0 for rpm in fans))
                total_chips += board["chipCount"]
        # Per-sample chip counts must agree with the recorded aggregate.
        self.assertEqual(total_chips / len(samples), events["mining-samples"]["payload"]["chipCount"])


class TestValidatorDuplicateAndTimestampGates(unittest.TestCase):
    def _tmp_validator(self, tmp_fixtures):
        spec = importlib.util.spec_from_file_location("vf_tmp_case", VALIDATOR_PATH)
        module = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(module)
        module.FIXTURES_DIR = tmp_fixtures
        module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
        return module

    def _copy_corpus(self, tmp):
        tmp_fixtures = Path(tmp) / "fixtures"
        shutil.copytree(FIXTURES_DIR, tmp_fixtures)
        return tmp_fixtures

    def test_validator_rejects_duplicate_fixture_names(self):
        """A fixture copied into another category keeps its internal name;
        the inventory must flag the collision instead of silently
        overwriting one map entry."""
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = self._copy_corpus(tmp)
            shutil.copy(tmp_fixtures / "s21" / "dead-chip.json",
                        tmp_fixtures / "control" / "dead-chip-copy.json")
            module = self._tmp_validator(tmp_fixtures)
            errors, checked = module.validate_corpus()
            joined = " ".join(errors)
            self.assertTrue(any("duplicate" in e.lower() for e in errors),
                            f"no duplicate-name error raised: {joined}")
            self.assertEqual(checked, 19)

    def test_validator_enforces_timestamp_syntax_and_order(self):
        """The standalone validator must reject malformed (+not-a-time) and
        out-of-order timestamps, not only the unit-test assertion."""
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = self._copy_corpus(tmp)
            victim = next(tmp_fixtures.rglob("already-paused.json"))
            fixture = json.loads(victim.read_text())
            fixture["replayInputs"]["events"][1]["payload"]["timestamp"] = "+not-a-time"
            victim.write_text(json.dumps(fixture, indent=2))
            module = self._tmp_validator(tmp_fixtures)
            errors, _ = module.validate_corpus()
            self.assertTrue(any("timestamp" in e for e in errors),
                            f"malformed timestamp not rejected: {errors}")

        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = self._copy_corpus(tmp)
            victim = next(tmp_fixtures.rglob("resume-remains-paused.json"))
            fixture = json.loads(victim.read_text())
            stamps = ["+10s", "+5s"]
            for event, stamp in zip(fixture["replayInputs"]["events"][:2], stamps):
                event["payload"]["timestamp"] = stamp
                event["payload"]["source"] = event["payload"].get("source", "x")
            victim.write_text(json.dumps(fixture, indent=2))
            module = self._tmp_validator(tmp_fixtures)
            errors, _ = module.validate_corpus()
            self.assertTrue(any("monotonic" in e.lower() or "nondecreasing" in e.lower() for e in errors),
                            f"out-of-order timestamps not rejected: {errors}")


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
