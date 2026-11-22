#!/usr/bin/env python3
"""Regression tests for the replay fixture corpus and its validator.

Run offline with: python3 -m unittest discover -s tests -v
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
        self.assertEqual(len(files), 19, f"expected 19 fixtures, got {len(files)}: {names}")
        self.assertNotIn("manifest.json", names)
        self.assertNotIn("schema.json", names)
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

    def test_cli_prints_complete_canonical_source_hash(self):
        fixture_path = FIXTURES_DIR / "s21" / "healthy-pass.json"
        expected = load_validator().canonical_source_hash(json.loads(fixture_path.read_text()))

        completed = subprocess.run(
            [sys.executable, str(WRAPPER_PATH), "--source-hash", str(fixture_path)],
            cwd=REPO_ROOT,
            text=True,
            stdout=subprocess.PIPE,
            stderr=subprocess.PIPE,
        )

        self.assertEqual(completed.returncode, 0, completed.stderr)
        self.assertEqual(completed.stdout.strip(), expected)
        self.assertRegex(completed.stdout.strip(), r"^[0-9a-f]{64}$")


    def test_source_hash_cli_rejects_invalid_inputs(self):
        with tempfile.TemporaryDirectory() as tmp:
            directory = Path(tmp)
            invalid = directory / "invalid.json"
            for contents in ('{', '[]', '{"field":1,"field":2}'):
                invalid.write_text(contents)
                completed = subprocess.run(
                    [sys.executable, str(WRAPPER_PATH), "--source-hash", str(invalid)],
                    cwd=REPO_ROOT, text=True, capture_output=True,
                )
                self.assertEqual(completed.returncode, 2, completed.stderr)
                self.assertEqual(completed.stdout, "")
            for args in (
                ["--unknown"], ["--source-hash"],
                ["--source-hash", str(directory / "missing.json")],
            ):
                completed = subprocess.run(
                    [sys.executable, str(WRAPPER_PATH), *args],
                    cwd=REPO_ROOT, text=True, capture_output=True,
                )
                self.assertEqual(completed.returncode, 2, completed.stderr)
                self.assertEqual(completed.stdout, "")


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
            for index, event in enumerate(fixture["replayInputs"]["events"]):
                samples = event["payload"].get("samples")
                if not isinstance(samples, list):
                    continue
                nested = []
                for sample in samples:
                    match = re.fullmatch(r"\+(\d+)s", sample.get("t", ""))
                    self.assertIsNotNone(match, f"{path}: malformed nested sample time")
                    nested.append(int(match.group(1)))
                self.assertEqual(nested, sorted(nested), f"{path}: nested times unordered")
                self.assertGreaterEqual(nested[0], stamps[index - 1], str(path))
                self.assertLessEqual(nested[-1], stamps[index], str(path))

    def test_thirty_minute_sample_windows_reach_the_duration_boundary(self):
        cases = (
            (FIXTURES_DIR / "s21" / "healthy-pass.json",
             "timed-test-started", "mining-samples"),
            (FIXTURES_DIR / "reporting" / "pass-and-fail.json",
             "timed-test-sampling", "samples-collected"),
        )
        for path, start_name, samples_name in cases:
            fixture = json.loads(path.read_text())
            events = {event["event"]: event for event in fixture["replayInputs"]["events"]}
            start = int(events[start_name]["payload"]["timestamp"][1:-1])
            collected = events[samples_name]["payload"]
            sample_times = [int(sample["t"][1:-1]) for sample in collected["samples"]]
            enclosing = int(collected["timestamp"][1:-1])
            self.assertEqual(len(sample_times), 30, str(path))
            self.assertEqual(sample_times[0] - start, 60, str(path))
            self.assertEqual(sample_times[-1] - start, 30 * 60, str(path))
            self.assertGreaterEqual(enclosing, sample_times[-1], str(path))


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

        samples = events["mining-samples"]["payload"]["samples"]
        expected_average_hashrate = (
            f"{sum(float(sample['hashrate'].split()[0]) for sample in samples) / len(samples):.1f} TH/s"
        )
        expected_average_power = (
            f"{sum(float(sample['power'].split()[0]) for sample in samples) / len(samples):.1f} W"
        )
        expected_maximum_temperature = f"{max(sample['temperature'] for sample in samples)} C"
        expected_final_hashrate = samples[-1]["hashrate"]
        expected_final_power = samples[-1]["power"]
        expected_final_temperature = f"{samples[-1]['temperature']} C"
        for oracle in (
            healthy["normalizedResults"],
            events["timed-test-completed"]["payload"],
            events["stopped-state-verified"]["payload"],
        ):
            self.assertEqual(oracle["averageHashrate"], expected_average_hashrate)
            self.assertEqual(oracle["averagePower"], expected_average_power)
            self.assertEqual(oracle["maximumTemperature"], expected_maximum_temperature)
            self.assertEqual(oracle["finalHashrate"], expected_final_hashrate)
            self.assertEqual(oracle["finalPower"], expected_final_power)
            self.assertEqual(oracle["finalTemperature"], expected_final_temperature)

    def test_healthy_evaluation_oracle_is_profile_driven_and_complete(self):
        fixture = json.loads((FIXTURES_DIR / "s21" / "healthy-pass.json").read_text())
        events = {event["event"]: event for event in fixture["replayInputs"]["events"]}
        samples = events["mining-samples"]["payload"]["samples"]
        evaluation = events["timed-test-completed"]["payload"]
        rules = evaluation["evaluationRules"]
        hashrates = [float(sample["hashrate"].split()[0]) for sample in samples]
        powers = [float(sample["power"].split()[0]) for sample in samples]
        temperatures = [sample["temperature"] for sample in samples]
        fan_speeds = [
            rpm for sample in samples for board in sample["boards"] for rpm in board["fanRpm"]
        ]
        average = sum(hashrates) / len(hashrates)
        variability = round((max(hashrates) - min(hashrates)) / average * 100, 1)
        average_power = sum(powers) / len(powers)
        power_variability = round(
            (max(powers) - min(powers)) / average_power * 100, 1
        )
        minutes_in_hashrate_range = sum(
            rules["minimumSampleHashrateThs"] <= value <= rules["maximumSampleHashrateThs"]
            for value in hashrates
        )
        minutes_in_temperature_range = sum(
            rules["minimumTemperatureC"] <= value <= rules["maximumAllowedTemperatureC"]
            for value in temperatures
        )
        minutes_in_power_range = sum(
            rules["minimumPowerWatts"] <= value <= rules["maximumPowerWatts"]
            for value in powers
        )
        minutes_in_all_rules = sum(
            rules["minimumSampleHashrateThs"] <= hashrate <= rules["maximumSampleHashrateThs"]
            and rules["minimumPowerWatts"] <= power <= rules["maximumPowerWatts"]
            and rules["minimumTemperatureC"] <= sample["temperature"]
            <= rules["maximumAllowedTemperatureC"]
            and len(sample["boards"]) == rules["requiredBoardCount"]
            and sum(board["chipCount"] for board in sample["boards"])
            == rules["requiredChipCount"]
            and min(rpm for board in sample["boards"] for rpm in board["fanRpm"])
            >= rules["minimumFanRpm"]
            and sample["sharesRejected"] <= rules["allowedRejectedShares"]
            for sample, hashrate, power in zip(samples, hashrates, powers)
        )

        self.assertEqual(evaluation["profileVersion"], "profile-synthetic-1")
        self.assertEqual(evaluation["minimumHashrate"], f"{min(hashrates):.0f} TH/s")
        self.assertEqual(evaluation["maximumHashrate"], f"{max(hashrates):.0f} TH/s")
        self.assertEqual(evaluation["hashrateVariabilityPercent"], variability)
        self.assertEqual(evaluation["minimumPower"], f"{min(powers):.0f} W")
        self.assertEqual(evaluation["maximumPower"], f"{max(powers):.0f} W")
        self.assertEqual(evaluation["powerVariabilityPercent"], power_variability)
        self.assertEqual(
            evaluation["minimumTemperature"], f"{min(temperatures)} C"
        )
        self.assertEqual(
            evaluation["temperatureRangeC"], max(temperatures) - min(temperatures)
        )
        self.assertEqual(evaluation["minutesWithinHashrateThreshold"], minutes_in_hashrate_range)
        self.assertEqual(evaluation["minutesWithinPowerThreshold"], minutes_in_power_range)
        self.assertEqual(
            evaluation["minutesWithinTemperatureThreshold"],
            minutes_in_temperature_range,
        )
        self.assertEqual(
            evaluation["minutesWithinRequiredThresholds"],
            minutes_in_all_rules,
        )
        self.assertEqual(evaluation["minimumObservedFanRpm"], min(fan_speeds))
        self.assertGreaterEqual(average, rules["minimumAverageHashrateThs"])
        self.assertLessEqual(variability, rules["maximumHashrateVariabilityPercent"])
        self.assertGreaterEqual(min(fan_speeds), rules["minimumFanRpm"])
        self.assertEqual(rules["requiredBoardCount"], 3)
        self.assertEqual(rules["requiredChipCount"], 324)
        self.assertEqual(rules["requiredContinuousHealthyMinutes"], 30)
        self.assertEqual(rules["requiredMinutesWithinHashrateThreshold"], 30)
        self.assertEqual(rules["requiredMinutesWithinRequiredThresholds"], 30)
        derived_pass = all((
            average >= rules["minimumAverageHashrateThs"],
            variability <= rules["maximumHashrateVariabilityPercent"],
            minutes_in_hashrate_range >= rules["requiredMinutesWithinHashrateThreshold"],
            minutes_in_all_rules >= rules["requiredMinutesWithinRequiredThresholds"],
            evaluation["continuousHealthyMinutes"]
            >= rules["requiredContinuousHealthyMinutes"],
        ))
        self.assertEqual(evaluation["evaluationPassed"], derived_pass)
        self.assertTrue(evaluation["passReason"].startswith("PASS: 30/30 minutes"))
        for key in (
            "profileVersion", "evaluationPassed", "minimumHashrate", "maximumHashrate",
            "hashrateVariabilityPercent", "minimumPower", "maximumPower",
            "powerVariabilityPercent", "minimumTemperature", "temperatureRangeC",
            "minutesWithinRequiredThresholds",
            "minimumObservedFanRpm", "passReason",
        ):
            self.assertEqual(fixture["normalizedResults"][key], evaluation[key])


class TestSchemaTypeEnforcement(unittest.TestCase):
    def test_dataTypes_values_are_schema_strings(self):
        """schema.json requires every dataTypes value to be a string; the
        validator must reject fixtures that violate the declared schema."""
        validator = load_validator()
        for path in validator.discover_fixture_files():
            with open(path) as f:
                fixture = json.load(f)
            for key, value in (fixture.get("dataTypes") or {}).items():
                self.assertIsInstance(
                    value,
                    str,
                    f"{path}: dataTypes['{key}'] must be a string per schema.json, got {value!r}",
                )

    def test_manifest_requires_the_complete_fixture_contract(self):
        """The embedded schema must cover every required corpus field and
        reject unreviewed top-level additions."""
        validator = load_validator()
        manifest = json.loads((FIXTURES_DIR / "manifest.json").read_text())
        corpus_schema = json.loads((FIXTURES_DIR / "schema.json").read_text())
        fixture_schema = corpus_schema["$defs"]["fixture"]
        self.assertEqual(
            set(fixture_schema["required"]), set(validator.REQUIRED_FIXTURE_FIELDS)
        )
        self.assertIs(fixture_schema["additionalProperties"], False)
        self.assertEqual(
            fixture_schema["properties"]["sourceHash"]["pattern"], "^[0-9a-f]{64}$"
        )
        self.assertEqual(set(corpus_schema["required"]), set(manifest))
        self.assertIs(corpus_schema["additionalProperties"], False)
        self.assertEqual(validator.validate_schema_value(manifest, corpus_schema, "manifest"), [])
        fixture_results = set(fixture_schema["properties"]["expectedResult"]["enum"])
        inventory_results = set(
            corpus_schema["properties"]["fixtureInventory"]["items"]["properties"]
            ["expectedResult"]["enum"]
        )
        for result in ("ABORTED", "CONTAMINATED", "FAILED"):
            self.assertIn(result, validator.VALID_RESULTS)
            self.assertIn(result, fixture_results)
            self.assertIn(result, inventory_results)

    def test_manifest_instance_metadata_is_validated_against_the_corpus(self):
        for field, bad_value, expected_text in (
            ("schemaVersion", 1, "schema type must be string"),
            ("sourceClass", "sanitized-capture", "disagrees with corpus"),
        ):
            with self.subTest(field=field), tempfile.TemporaryDirectory() as tmp:
                tmp_fixtures = Path(tmp) / "fixtures"
                shutil.copytree(FIXTURES_DIR, tmp_fixtures)
                manifest_path = tmp_fixtures / "manifest.json"
                manifest = json.loads(manifest_path.read_text())
                manifest[field] = bad_value
                manifest_path.write_text(json.dumps(manifest, indent=2))
                spec = importlib.util.spec_from_file_location(
                    f"vf_manifest_{field}", VALIDATOR_PATH
                )
                module = importlib.util.module_from_spec(spec)
                spec.loader.exec_module(module)
                module.FIXTURES_DIR = tmp_fixtures
                module.MANIFEST_PATH = manifest_path
                errors = module.validate_manifest()
                self.assertTrue(
                    any(expected_text in error for error in errors),
                    errors,
                )


class TestNormalizedResultTypes(unittest.TestCase):
    def test_validator_rejects_mistyped_normalized_result(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = Path(tmp) / "fixtures"
            shutil.copytree(FIXTURES_DIR, tmp_fixtures)
            manifest_path = tmp_fixtures / "manifest.json"
            spec = importlib.util.spec_from_file_location(
                "vf_normalized_type_case", VALIDATOR_PATH
            )
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.FIXTURES_DIR = tmp_fixtures
            module.MANIFEST_PATH = manifest_path

            victim = tmp_fixtures / "s21" / "healthy-pass.json"
            fixture = json.loads(victim.read_text())
            fixture["normalizedResults"]["averageHashrate"] = 193
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))

            manifest = json.loads(manifest_path.read_text())
            entry = next(
                item for item in manifest["fixtureInventory"]
                if item["name"] == fixture["name"]
            )
            entry["sourceHash"] = fixture["sourceHash"]
            manifest_path.write_text(json.dumps(manifest, indent=2))

            errors, _ = module.validate_corpus()
            self.assertTrue(
                any(
                    "normalizedResults.averageHashrate declares string" in error
                    and "contains int" in error
                    for error in errors
                ),
                errors,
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

    def test_manifest_inventory_rejects_stale_metadata(self):
        """Inventory checks must cover review metadata as well as hashes."""
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = Path(tmp) / "fixtures"
            shutil.copytree(FIXTURES_DIR, tmp_fixtures)
            manifest_path = tmp_fixtures / "manifest.json"
            manifest = json.loads(manifest_path.read_text())
            entry = next(
                item
                for item in manifest["fixtureInventory"]
                if item["name"] == "control/already-paused"
            )
            entry["expectedResult"] = "FAIL"
            entry["redacted"] = True
            manifest_path.write_text(json.dumps(manifest, indent=2))

            spec = importlib.util.spec_from_file_location("vf_inventory_case", VALIDATOR_PATH)
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.FIXTURES_DIR = tmp_fixtures
            module.MANIFEST_PATH = manifest_path
            errors, _ = module.validate_corpus()
            self.assertTrue(
                any("expectedResult" in error and "inventory" in error for error in errors),
                errors,
            )
            self.assertTrue(
                any("redacted" in error and "inventory" in error for error in errors),
                errors,
            )

    def test_manifest_inventory_rejects_stale_replay_metadata(self):
        """Selection and audit metadata must not drift from fixture truth."""
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = Path(tmp) / "fixtures"
            shutil.copytree(FIXTURES_DIR, tmp_fixtures)
            manifest_path = tmp_fixtures / "manifest.json"
            manifest = json.loads(manifest_path.read_text())
            entry = next(
                item
                for item in manifest["fixtureInventory"]
                if item["name"] == "control/already-paused"
            )
            entry["firmwareFamily"] = "S19-synthetic"
            entry["firmwareVersion"] = "stale-synthetic-version"
            entry["expectedParserOutput"]["pass"] = False
            entry["redactionChecklist"] = entry["redactionChecklist"][1:]
            entry["provenance"] = {
                "origin": "sanitized-capture",
                "captureHash": "0" * 64,
            }
            entry["sourceHashReferences"] = ["0" * 64]
            manifest_path.write_text(json.dumps(manifest, indent=2))

            spec = importlib.util.spec_from_file_location(
                "vf_inventory_replay_metadata_case", VALIDATOR_PATH
            )
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.FIXTURES_DIR = tmp_fixtures
            module.MANIFEST_PATH = manifest_path
            errors, _ = module.validate_corpus()
            for field in (
                "firmwareFamily",
                "firmwareVersion",
                "expectedParserOutput",
                "redactionChecklist",
                "provenance",
                "sourceHashReferences",
            ):
                self.assertTrue(
                    any(field in error and "inventory" in error for error in errors),
                    (field, errors),
                )

    def test_manifest_firmware_metadata_names_software_family(self):
        validator = load_validator()
        manifest = json.loads((FIXTURES_DIR / "manifest.json").read_text())
        inventory = {
            entry["name"]: entry for entry in manifest["fixtureInventory"]
        }
        exceptions = {
            "firmware/braiins-restore-failure": "Braiins",
            "firmware/braiins-to-stock-success": "stock",
            "firmware/post-reboot-identity-mismatch": "UNKNOWN",
            "firmware/stock-to-vnish-failure": "UNKNOWN",
            "firmware/stock-to-vnish-success": "VNish",
        }
        for path in validator.discover_fixture_files():
            fixture = json.loads(path.read_text())
            expected = exceptions.get(fixture["name"], "VNish")
            self.assertEqual(fixture["firmwareFamily"], expected, fixture["name"])
            self.assertNotEqual(fixture["firmwareFamily"], "S21", fixture["name"])
            self.assertEqual(
                inventory[fixture["name"]]["firmwareFamily"], expected
            )
            self.assertEqual(
                inventory[fixture["name"]]["firmwareVersion"],
                fixture["firmwareVersion"],
            )
            identity = next(
                (
                    event["payload"]
                    for event in fixture["replayInputs"]["events"]
                    if event["event"] == "identity-verified"
                ),
                None,
            )
            if identity and "observedIdentity" in identity:
                self.assertTrue(
                    identity["observedIdentity"]["model"].startswith("S21"),
                    fixture["name"],
                )


class TestProvenanceRules(unittest.TestCase):
    def test_validator_rejects_unredacted_private_content(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = Path(tmp) / "fixtures"
            shutil.copytree(FIXTURES_DIR, tmp_fixtures)
            victim = tmp_fixtures / "control" / "already-paused.json"
            fixture = json.loads(victim.read_text())
            fixture["sourceClass"] = "sanitized-capture"
            fixture["provenance"]["origin"] = "sanitized-capture"
            fixture["provenance"]["captureHash"] = "a" * 64
            fixture["redacted"] = True
            discovery = next(
                event["payload"]
                for event in fixture["replayInputs"]["events"]
                if event["event"] == "discovery"
            )
            discovery["address"] = "10.0.3.88"
            discovery["source"] = (
                "https://operator:private-password@10.0.3.88/"
                "firmware?token=private-token"
            )

            spec = importlib.util.spec_from_file_location(
                "vf_unredacted_private_content_case", VALIDATOR_PATH
            )
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.FIXTURES_DIR = tmp_fixtures
            module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
            module.SCHEMA_PATH = tmp_fixtures / "schema.json"
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any("operational IP address" in error for error in errors),
                errors,
            )
            self.assertTrue(
                any("URL credentials" in error for error in errors),
                errors,
            )
            self.assertTrue(
                any(
                    "URL credential parameter" in error
                    for error in errors
                ),
                errors,
            )
            self.assertNotIn("private-password", "\n".join(errors))
            self.assertNotIn("private-token", "\n".join(errors))

    def test_validator_rejects_private_ipv6_in_free_text(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = Path(tmp) / "fixtures"
            shutil.copytree(FIXTURES_DIR, tmp_fixtures)
            victim = tmp_fixtures / "control" / "already-paused.json"
            fixture = json.loads(victim.read_text())
            fixture["relativeTiming"] += (
                "; private endpoint fd12:3456:789a::88"
            )

            spec = importlib.util.spec_from_file_location(
                "vf_private_ipv6_content_case", VALIDATOR_PATH
            )
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.FIXTURES_DIR = tmp_fixtures
            module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
            module.SCHEMA_PATH = tmp_fixtures / "schema.json"
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any(
                    "operational IPv6 address" in error
                    for error in errors
                ),
                errors,
            )
            self.assertNotIn("fd12:3456:789a::88", "\n".join(errors))

    def test_sanitized_capture_requires_redaction_and_capture_hash(self):
        """A capture cannot pass validation without explicit sanitization
        state and a verifiable reference to its private source artifact."""
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = Path(tmp) / "fixtures"
            shutil.copytree(FIXTURES_DIR, tmp_fixtures)
            manifest_path = tmp_fixtures / "manifest.json"

            spec = importlib.util.spec_from_file_location("vf_provenance_case", VALIDATOR_PATH)
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.FIXTURES_DIR = tmp_fixtures
            module.MANIFEST_PATH = manifest_path

            victim = tmp_fixtures / "control" / "already-paused.json"
            fixture = json.loads(victim.read_text())
            fixture["sourceClass"] = "sanitized-capture"
            fixture["provenance"]["origin"] = "sanitized-capture"
            fixture["redacted"] = False
            fixture["provenance"]["captureHash"] = ""
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))

            manifest = json.loads(manifest_path.read_text())
            entry = next(
                item
                for item in manifest["fixtureInventory"]
                if item["name"] == "control/already-paused"
            )
            entry["sourceHash"] = fixture["sourceHash"]
            entry["redacted"] = False
            manifest_path.write_text(json.dumps(manifest, indent=2))

            errors, _ = module.validate_corpus()
            self.assertTrue(
                any("sanitized-capture" in error and "redacted" in error for error in errors),
                errors,
            )
            self.assertTrue(
                any("sanitized-capture" in error and "captureHash" in error for error in errors),
                errors,
            )

    def test_synthetic_fixture_rejects_redaction_and_capture_hash(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = Path(tmp) / "fixtures"
            shutil.copytree(FIXTURES_DIR, tmp_fixtures)
            manifest_path = tmp_fixtures / "manifest.json"
            spec = importlib.util.spec_from_file_location(
                "vf_synthetic_provenance_case", VALIDATOR_PATH
            )
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.FIXTURES_DIR = tmp_fixtures
            module.MANIFEST_PATH = manifest_path

            victim = tmp_fixtures / "control" / "already-paused.json"
            fixture = json.loads(victim.read_text())
            fixture["redacted"] = True
            fixture["provenance"]["captureHash"] = "0" * 64
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))

            manifest = json.loads(manifest_path.read_text())
            entry = next(
                item for item in manifest["fixtureInventory"]
                if item["name"] == "control/already-paused"
            )
            entry["sourceHash"] = fixture["sourceHash"]
            entry["redacted"] = True
            manifest_path.write_text(json.dumps(manifest, indent=2))

            errors, _ = module.validate_corpus()
            self.assertTrue(
                any("synthetic fixtures must set redacted to false" in error for error in errors),
                errors,
            )
            self.assertTrue(
                any("synthetic fixtures must use an empty" in error for error in errors),
                errors,
            )


    def test_mixed_source_classes_are_supported(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = Path(tmp) / "fixtures"
            shutil.copytree(FIXTURES_DIR, tmp_fixtures)
            manifest_path = tmp_fixtures / "manifest.json"
            spec = importlib.util.spec_from_file_location(
                "vf_mixed_provenance_case", VALIDATOR_PATH
            )
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.FIXTURES_DIR = tmp_fixtures
            module.MANIFEST_PATH = manifest_path
            module.SCHEMA_PATH = tmp_fixtures / "schema.json"

            victim = tmp_fixtures / "control" / "already-paused.json"
            fixture = json.loads(victim.read_text())
            capture_hash = "0" * 64
            fixture["sourceClass"] = "sanitized-capture"
            fixture["provenance"]["origin"] = "sanitized-capture"
            fixture["redacted"] = True
            fixture["provenance"]["captureHash"] = capture_hash
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))

            manifest = json.loads(manifest_path.read_text())
            manifest["sourceClass"] = "mixed"
            entry = next(
                item for item in manifest["fixtureInventory"]
                if item["name"] == fixture["name"]
            )
            entry["sourceHash"] = fixture["sourceHash"]
            entry["redacted"] = True
            entry["provenance"] = fixture["provenance"]
            entry["sourceHashReferences"] = [capture_hash]
            manifest_path.write_text(json.dumps(manifest, indent=2))

            errors, _ = module.validate_corpus()
            self.assertEqual(errors, [])

    def test_capture_hash_is_required_even_for_synthetic_fixtures(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = Path(tmp) / "fixtures"
            shutil.copytree(FIXTURES_DIR, tmp_fixtures)
            manifest_path = tmp_fixtures / "manifest.json"
            spec = importlib.util.spec_from_file_location(
                "vf_missing_capture_hash_case", VALIDATOR_PATH
            )
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.FIXTURES_DIR = tmp_fixtures
            module.MANIFEST_PATH = manifest_path

            victim = tmp_fixtures / "control" / "already-paused.json"
            fixture = json.loads(victim.read_text())
            fixture["provenance"].pop("captureHash")
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))

            manifest = json.loads(manifest_path.read_text())
            entry = next(
                item for item in manifest["fixtureInventory"]
                if item["name"] == fixture["name"]
            )
            entry["sourceHash"] = fixture["sourceHash"]
            manifest_path.write_text(json.dumps(manifest, indent=2))

            errors, _ = module.validate_corpus()
            self.assertTrue(
                any(
                    "provenance" in error
                    and "missing required field 'captureHash'" in error
                    for error in errors
                ),
                errors,
            )


class TestExpectedResultOracles(unittest.TestCase):
    def test_every_terminal_result_has_defined_pass_semantics(self):
        validator = load_validator()
        self.assertEqual(
            set(validator.EXPECTED_PASS_BY_RESULT),
            set(validator.VALID_RESULTS),
        )
        for path in validator.discover_fixture_files():
            fixture = json.loads(path.read_text())
            expected = validator.EXPECTED_PASS_BY_RESULT[fixture["expectedResult"]]
            self.assertIs(fixture["normalizedResults"]["pass"], expected, fixture["name"])

        cases = (
            ("control/pause-verification-failure.json", True),
            ("printing/completed.json", False),
        )
        for relative_path, contradictory_pass in cases:
            with self.subTest(relative_path=relative_path), tempfile.TemporaryDirectory() as tmp:
                tmp_fixtures = Path(tmp) / "fixtures"
                shutil.copytree(FIXTURES_DIR, tmp_fixtures)
                manifest_path = tmp_fixtures / "manifest.json"
                spec = importlib.util.spec_from_file_location(
                    "vf_pass_semantics_case", VALIDATOR_PATH
                )
                module = importlib.util.module_from_spec(spec)
                spec.loader.exec_module(module)
                module.FIXTURES_DIR = tmp_fixtures
                module.MANIFEST_PATH = manifest_path

                victim = tmp_fixtures / relative_path
                fixture = json.loads(victim.read_text())
                fixture["normalizedResults"]["pass"] = contradictory_pass
                fixture["sourceHash"] = module.canonical_source_hash(fixture)
                victim.write_text(json.dumps(fixture, indent=2))

                manifest = json.loads(manifest_path.read_text())
                entry = next(
                    item for item in manifest["fixtureInventory"]
                    if item["name"] == fixture["name"]
                )
                entry["sourceHash"] = fixture["sourceHash"]
                manifest_path.write_text(json.dumps(manifest, indent=2))

                errors, _ = module.validate_corpus()
                self.assertTrue(
                    any(
                        "normalizedResults.pass must be" in error
                        and fixture["expectedResult"] in error
                        for error in errors
                    ),
                    errors,
                )

    def test_every_normalized_oracle_names_exact_terminal_result(self):
        validator = load_validator()
        for path in validator.discover_fixture_files():
            fixture = json.loads(path.read_text())
            self.assertEqual(
                fixture["normalizedResults"]["result"],
                fixture["expectedResult"],
                fixture["name"],
            )

        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = Path(tmp) / "fixtures"
            shutil.copytree(FIXTURES_DIR, tmp_fixtures)
            manifest_path = tmp_fixtures / "manifest.json"
            victim = tmp_fixtures / "s21" / "healthy-pass.json"
            fixture = json.loads(victim.read_text())
            del fixture["normalizedResults"]["result"]

            spec = importlib.util.spec_from_file_location(
                "vf_missing_normalized_result_case", VALIDATOR_PATH
            )
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.FIXTURES_DIR = tmp_fixtures
            module.MANIFEST_PATH = manifest_path
            module.SCHEMA_PATH = tmp_fixtures / "schema.json"
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))

            manifest = json.loads(manifest_path.read_text())
            entry = next(
                item for item in manifest["fixtureInventory"]
                if item["name"] == fixture["name"]
            )
            entry["sourceHash"] = fixture["sourceHash"]
            entry["expectedParserOutput"] = fixture["normalizedResults"]
            manifest_path.write_text(json.dumps(manifest, indent=2))
            errors, _ = module.validate_corpus()
            self.assertTrue(
                any(
                    "normalizedResults" in error
                    and "missing required field 'result'" in error
                    for error in errors
                ),
                errors,
            )

    def test_successful_already_paused_workflow_is_pass(self):
        fixture = json.loads(
            (FIXTURES_DIR / "control" / "already-paused.json").read_text()
        )
        self.assertEqual(fixture["expectedResult"], "PASS")
        self.assertIs(fixture["normalizedResults"]["pass"], True)
        self.assertEqual(fixture["normalizedResults"]["result"], "PASS")

    def test_control_mutations_have_exact_target_preflight_and_both_leases(self):
        mutation_events = {
            "already-paused.json": "resume-command",
            "resume-remains-paused.json": "resume-command-sent",
            "pause-verification-failure.json": "pause-command",
        }
        required_fields = {"model", "macAddress", "serialNumber", "controllerId"}
        for fixture_name, mutation_name in mutation_events.items():
            fixture = json.loads((FIXTURES_DIR / "control" / fixture_name).read_text())
            events = {event["event"]: event for event in fixture["replayInputs"]["events"]}
            identity = events["identity-verified"]["payload"]
            expected = identity["expectedIdentityManifest"]
            self.assertEqual(set(expected), required_fields, fixture_name)
            self.assertEqual(identity["observedIdentity"], expected, fixture_name)
            preflight = events["preflight-exact-target"]["payload"]
            self.assertEqual(preflight["expectedIdentityManifest"], expected, fixture_name)
            self.assertEqual(preflight["observedIdentity"], expected, fixture_name)
            self.assertIs(preflight["passed"], True, fixture_name)
            miner_lease = events["miner-lease-acquired"]["payload"]
            slot_lease = events["slot-lease-acquired"]["payload"]
            self.assertIs(miner_lease["exclusive"], True, fixture_name)
            self.assertIs(miner_lease["leaseVerified"], True, fixture_name)
            self.assertIs(slot_lease["exclusive"], True, fixture_name)
            self.assertIs(slot_lease["leaseVerified"], True, fixture_name)
            self.assertEqual(slot_lease["minerLeaseId"], miner_lease["minerLeaseId"])
            mutation = events[mutation_name]["payload"]
            self.assertEqual(
                mutation["expectedIdentityManifest"], expected, fixture_name
            )
            self.assertEqual(mutation["observedIdentity"], expected, fixture_name)
            self.assertEqual(
                set(mutation["matchingFields"]), required_fields, fixture_name
            )
            self.assertIs(mutation["passed"], True, fixture_name)
            self.assertEqual(mutation["targetCount"], 1, fixture_name)
            self.assertEqual(
                mutation["minerLeaseId"], miner_lease["minerLeaseId"], fixture_name
            )
            self.assertEqual(
                mutation["slotLeaseId"], slot_lease["slotLeaseId"], fixture_name
            )

            order = fixture["eventOrder"]
            for prerequisite in (
                "preflight-exact-target", "miner-lease-acquired", "slot-lease-acquired"
            ):
                self.assertLess(order.index(prerequisite), order.index(mutation_name), fixture_name)

    def test_control_post_operation_evidence_is_target_and_lease_bound(self):
        cases = {
            "already-paused.json": (
                "resume-command",
                ("resume-success", "mining-evidence"),
            ),
            "resume-remains-paused.json": (
                "resume-command-sent",
                (
                    "resume-acknowledged",
                    "repeated-pause-readback",
                    "no-rise-in-hashrate",
                    "no-rise-in-power",
                ),
            ),
            "pause-verification-failure.json": (
                "pause-command",
                (
                    "pause-acknowledged",
                    "post-pause-readback",
                    "non-zero-hashrate",
                    "non-zero-power",
                ),
            ),
        }
        for fixture_name, (mutation_name, evidence_names) in cases.items():
            fixture = json.loads((FIXTURES_DIR / "control" / fixture_name).read_text())
            events = {event["event"]: event for event in fixture["replayInputs"]["events"]}
            mutation = events[mutation_name]["payload"]
            for evidence_name in evidence_names:
                evidence = events[evidence_name]["payload"]
                self.assertEqual(
                    evidence["expectedIdentityManifest"],
                    mutation["expectedIdentityManifest"],
                    f"{fixture_name}:{evidence_name}",
                )
                self.assertEqual(
                    evidence["observedIdentity"],
                    mutation["expectedIdentityManifest"],
                    f"{fixture_name}:{evidence_name}",
                )
                self.assertEqual(
                    evidence["minerLeaseId"], mutation["minerLeaseId"],
                    f"{fixture_name}:{evidence_name}",
                )
                self.assertEqual(
                    evidence["slotLeaseId"], mutation["slotLeaseId"],
                    f"{fixture_name}:{evidence_name}",
                )

    def test_conclusive_dead_chip_workflow_is_fail(self):
        fixture = json.loads((FIXTURES_DIR / "s21" / "dead-chip.json").read_text())
        self.assertEqual(fixture["expectedResult"], "FAIL")
        self.assertIs(fixture["normalizedResults"]["pass"], False)
        self.assertEqual(fixture["normalizedResults"]["result"], "FAIL")
        events = {e["event"]: e for e in fixture["replayInputs"]["events"]}
        self.assertTrue(
            events["profile-dependent-threshold"]["payload"]["policyOutcome"].startswith("FAIL")
        )
        threshold = events["profile-dependent-threshold"]["payload"]
        self.assertEqual(threshold["allowedMissingChipsPerChain"], 0)
        self.assertEqual(
            threshold["minimumPassingChipsPerChain"],
            threshold["expectedChipCount"] - threshold["allowedMissingChipsPerChain"],
        )
        self.assertEqual(
            threshold["pass"],
            threshold["actualChipCount"] >= threshold["minimumPassingChipsPerChain"],
        )
        self.assertEqual(
            fixture["normalizedResults"]["minimumPassingChipsPerChain"],
            threshold["minimumPassingChipsPerChain"],
        )

    def test_tolerant_profile_accepts_the_same_missing_chip_observation(self):
        validator = load_validator()
        strict = json.loads((FIXTURES_DIR / "s21" / "dead-chip.json").read_text())
        tolerant = json.loads(
            (FIXTURES_DIR / "s21" / "dead-chip-tolerated.json").read_text()
        )
        strict_events = {
            event["event"]: event for event in strict["replayInputs"]["events"]
        }
        tolerant_events = {
            event["event"]: event for event in tolerant["replayInputs"]["events"]
        }
        self.assertEqual(
            strict_events["chip-count-readback"]["payload"]["perChainChips"],
            tolerant_events["chip-count-readback"]["payload"]["perChainChips"],
        )
        self.assertEqual(
            strict["replayInputs"]["rawArtifacts"][0]["payload"],
            tolerant["replayInputs"]["rawArtifacts"][0]["payload"],
        )
        for fixture, events in (
            (strict, strict_events),
            (tolerant, tolerant_events),
        ):
            threshold = events["profile-dependent-threshold"]["payload"]
            derived_minimum = (
                threshold["expectedChipCount"]
                - threshold["allowedMissingChipsPerChain"]
            )
            derived_pass = threshold["actualChipCount"] >= derived_minimum
            self.assertEqual(
                threshold["minimumPassingChipsPerChain"], derived_minimum
            )
            self.assertEqual(threshold["pass"], derived_pass)
            self.assertEqual(fixture["normalizedResults"]["pass"], derived_pass)
            artifact = fixture["replayInputs"]["rawArtifacts"][0]
            self.assertEqual(
                artifact["sha256"],
                validator.canonical_json_hash(artifact["payload"]),
            )
        self.assertEqual(strict["expectedResult"], "FAIL")
        self.assertEqual(tolerant["expectedResult"], "PASS")
        self.assertEqual(
            strict_events["profile-dependent-threshold"]["payload"][
                "actualChipCount"
            ],
            tolerant_events["profile-dependent-threshold"]["payload"][
                "actualChipCount"
            ],
        )
        self.assertEqual(
            strict_events["profile-dependent-threshold"]["payload"][
                "allowedMissingChipsPerChain"
            ],
            0,
        )
        self.assertEqual(
            tolerant_events["profile-dependent-threshold"]["payload"][
                "allowedMissingChipsPerChain"
            ],
            1,
        )

    def test_successful_resume_acknowledgement_can_still_be_blocked(self):
        """The deceptive success response must not override repeated evidence
        that the miner remained paused."""
        fixture = json.loads(
            (FIXTURES_DIR / "control" / "resume-remains-paused.json").read_text()
        )
        events = {event["event"]: event for event in fixture["replayInputs"]["events"]}
        self.assertEqual(fixture["expectedResult"], "BLOCKED")
        self.assertIs(fixture["normalizedResults"]["resumeAcknowledged"], True)
        self.assertIs(
            events["resume-acknowledged"]["payload"]["resumeAcknowledged"], True
        )
        self.assertIs(events["repeated-pause-readback"]["payload"]["isPaused"], True)
        self.assertEqual(events["no-rise-in-hashrate"]["payload"]["postResumeHashrate"], "0 TH/s")
        self.assertEqual(events["no-rise-in-power"]["payload"]["postResumePower"], "0 W")
        self.assertIs(fixture["normalizedResults"]["safetyAttentionRequired"], False)
        self.assertNotIn("safety-attention-required", events)
        self.assertEqual(events["resume-blocked"]["payload"]["classification"], "BLOCKED")
        self.assertIs(events["final-pause"]["payload"]["pauseCommanded"], True)
        stopped = events["stopped-state-verified"]["payload"]
        self.assertIs(stopped["freshEvidence"], True)
        self.assertIs(stopped["verified"], True)
        self.assertIs(stopped["isPaused"], True)
        self.assertEqual(stopped["hashrate"], "0 TH/s")
        self.assertEqual(stopped["power"], "0 W")
        self.assertIs(stopped["safetyAttentionRequired"], False)

    def test_validator_propagates_verified_stopped_state(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = Path(tmp) / "fixtures"
            shutil.copytree(FIXTURES_DIR, tmp_fixtures)
            victim = tmp_fixtures / "s21" / "dead-fan-startup.json"
            fixture = json.loads(victim.read_text())
            fixture["normalizedResults"]["finalPauseVerified"] = False

            spec = importlib.util.spec_from_file_location(
                "vf_stopped_state_propagation_case", VALIDATOR_PATH
            )
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.FIXTURES_DIR = tmp_fixtures
            module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
            module.SCHEMA_PATH = tmp_fixtures / "schema.json"
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any(
                    "verified stopped state must normalize to "
                    "finalPauseVerified true" in error
                    for error in errors
                ),
                errors,
            )

    def test_terminal_startup_failures_end_with_verified_pause_evidence(self):
        """Every terminal startup failure must attempt and freshly verify
        the final pause, independent of its FAIL result."""
        fixture_names = (
            "dead-hashboard-startup.json",
            "failed-asic-chain.json",
            "dead-chip.json",
            "dead-fan-startup.json",
        )
        for fixture_name in fixture_names:
            fixture = json.loads((FIXTURES_DIR / "s21" / fixture_name).read_text())
            self.assertEqual(fixture["expectedResult"], "FAIL", fixture_name)
            events = {event["event"]: event for event in fixture["replayInputs"]["events"]}
            self.assertIs(events["final-pause"]["payload"]["pauseCommanded"], True)
            stopped = events["stopped-state-verified"]["payload"]
            self.assertIs(stopped["freshEvidence"], True, fixture_name)
            self.assertIs(stopped["verified"], True, fixture_name)
            self.assertIs(stopped["isPaused"], True, fixture_name)
            self.assertEqual(stopped["hashrate"], "0 TH/s", fixture_name)
            self.assertEqual(stopped["power"], "0 W", fixture_name)
            self.assertIs(stopped["safetyAttentionRequired"], False, fixture_name)
            self.assertIs(fixture["normalizedResults"]["finalPauseVerified"], True)

    def test_startup_vendor_faults_resolve_to_hashed_raw_artifacts(self):
        cases = {
            "dead-fan-startup.json": ("vendor-message", "2004"),
            "failed-asic-chain.json": ("vendor-code-1005", "1005"),
        }
        validator = load_validator()
        for fixture_name, (event_name, vendor_code) in cases.items():
            fixture = json.loads((FIXTURES_DIR / "s21" / fixture_name).read_text())
            events = {event["event"]: event for event in fixture["replayInputs"]["events"]}
            refs = events[event_name]["payload"]["rawObservationRefs"]
            self.assertEqual(len(refs), 1, fixture_name)
            raw_by_ref = {
                artifact["ref"]: artifact
                for artifact in fixture["replayInputs"]["rawArtifacts"]
            }
            scenario_refs = {
                ref for ref in raw_by_ref
                if ref != "raw-final-stopped-state-001"
            }
            self.assertTrue(set(refs).issubset(scenario_refs), fixture_name)
            artifact = raw_by_ref[refs[0]]
            self.assertEqual(
                artifact["sha256"],
                validator.canonical_json_hash(artifact["payload"]),
                fixture_name,
            )
            messages = artifact["payload"]["minerStatus"]["messages"]
            self.assertTrue(
                any(message["code"] == vendor_code for message in messages),
                fixture_name,
            )
            report_refs = events["report-evidence"]["payload"]["rawEvidenceRefs"]
            self.assertEqual(report_refs, refs, fixture_name)

    def test_terminal_firmware_failures_end_with_verified_pause_evidence(self):
        fixture_names = (
            "stock-to-vnish-failure.json",
            "braiins-restore-failure.json",
        )
        for fixture_name in fixture_names:
            fixture = json.loads((FIXTURES_DIR / "firmware" / fixture_name).read_text())
            self.assertEqual(fixture["expectedResult"], "BLOCKED", fixture_name)
            events = {event["event"]: event for event in fixture["replayInputs"]["events"]}
            self.assertIs(events["final-pause"]["payload"]["pauseCommanded"], True)
            stopped = events["stopped-state-verified"]["payload"]
            self.assertIs(stopped["freshEvidence"], True, fixture_name)
            self.assertIs(stopped["verified"], True, fixture_name)
            self.assertIs(stopped["isPaused"], True, fixture_name)
            self.assertEqual(stopped["hashrate"], "0 TH/s", fixture_name)
            self.assertEqual(stopped["power"], "0 W", fixture_name)
            self.assertIs(stopped["safetyAttentionRequired"], False, fixture_name)
            self.assertIs(fixture["normalizedResults"]["finalPauseVerified"], True)

    def test_identity_mismatch_is_derived_from_concrete_identity_records(self):
        fixture = json.loads(
            (FIXTURES_DIR / "firmware" / "post-reboot-identity-mismatch.json").read_text()
        )
        events = {event["event"]: event for event in fixture["replayInputs"]["events"]}
        expected = events["identity-verified"]["payload"]["expectedIdentityManifest"]
        observed = events["rediscovery"]["payload"]["observedIdentity"]
        conflict = events["identity-conflict"]["payload"]
        required_fields = {"model", "macAddress", "serialNumber", "controllerId"}
        self.assertEqual(set(expected), required_fields)
        self.assertEqual(set(observed), required_fields)
        self.assertEqual(conflict["expectedIdentityManifest"], expected)
        self.assertEqual(conflict["observedIdentity"], observed)
        actual_conflicts = {
            field for field in required_fields if expected[field] != observed[field]
        }
        self.assertEqual(set(conflict["conflictingFields"]), actual_conflicts)
        self.assertNotIn("identityMismatch", conflict)
        self.assertIs(fixture["normalizedResults"]["identityMismatch"], True)
        self.assertEqual(fixture["expectedResult"], "SAFETY_ATTENTION_REQUIRED")
        self.assertIs(fixture["normalizedResults"]["finalPauseVerified"], False)
        self.assertIs(fixture["normalizedResults"]["safetyAttentionRequired"], True)
        blocked = events["final-pause-blocked"]["payload"]
        self.assertIs(blocked["attempted"], False)
        self.assertIs(blocked["blockedByIdentityConflict"], True)
        self.assertEqual(blocked["expectedIdentityManifest"], expected)
        self.assertEqual(blocked["observedIdentity"], observed)
        safety = events["safety-attention-required"]["payload"]
        self.assertIs(safety["safetyAttentionRequired"], True)
        self.assertIs(safety["verified"], False)
        self.assertNotIn("stopped-state-verified", events)

    def test_successful_firmware_identity_matches_are_derived_from_records(self):
        fixture_names = (
            "stock-to-vnish-success.json",
            "braiins-to-stock-success.json",
        )
        required_fields = {"model", "macAddress", "serialNumber", "controllerId"}
        for fixture_name in fixture_names:
            fixture = json.loads((FIXTURES_DIR / "firmware" / fixture_name).read_text())
            events = {event["event"]: event for event in fixture["replayInputs"]["events"]}
            expected = events["identity-verified"]["payload"]["expectedIdentityManifest"]
            match = events["identity-match"]["payload"]
            observed = match["observedIdentity"]
            self.assertEqual(set(expected), required_fields, fixture_name)
            self.assertEqual(set(observed), required_fields, fixture_name)
            self.assertEqual(match["expectedIdentityManifest"], expected, fixture_name)
            self.assertEqual(expected, observed, fixture_name)
            self.assertEqual(set(match["matchingFields"]), required_fields, fixture_name)
            self.assertNotIn("identityMatch", match, fixture_name)
            self.assertIs(fixture["normalizedResults"]["identityConfirmed"], True)

    def test_target_firmware_approval_is_derived_from_complete_readback(self):
        fixture = json.loads(
            (FIXTURES_DIR / "firmware" / "stock-to-vnish-success.json").read_text()
        )
        events = {event["event"]: event for event in fixture["replayInputs"]["events"]}
        readback = events["target-firmware-readback"]["payload"]
        final = events["final-verification"]["payload"]
        comparisons = {
            "buildVerified": readback["expectedBuildName"] == readback["observedBuildName"],
            "firmwareFamilyVerified": (
                readback["expectedFirmwareFamily"] == readback["observedFirmwareFamily"]
            ),
            "versionVerified": (
                readback["expectedFirmwareVersion"] == readback["observedFirmwareVersion"]
            ),
            "apiReady": (
                readback["expectedApiReady"] is True
                and readback["observedApiReady"] is True
            ),
            "controlBoardCompatible": (
                readback["expectedControlBoard"] == readback["observedControlBoard"]
            ),
        }
        for field, derived in comparisons.items():
            self.assertIs(derived, True, field)
            self.assertEqual(final[field], derived, field)
            self.assertEqual(fixture["normalizedResults"][field], derived, field)
        self.assertEqual(final["firmwareVerified"], all(comparisons.values()))

    def test_braiins_stock_approval_is_derived_from_readback(self):
        fixture = json.loads(
            (FIXTURES_DIR / "firmware" / "braiins-to-stock-success.json").read_text()
        )
        events = {event["event"]: event for event in fixture["replayInputs"]["events"]}
        readback = events["stock-firmware-readback"]["payload"]
        final = events["final-verification"]["payload"]
        comparisons = {
            "buildVerified": (
                readback["expectedBuildName"] == readback["observedBuildName"]
            ),
            "firmwareFamilyVerified": (
                readback["expectedFirmwareFamily"]
                == readback["observedFirmwareFamily"]
            ),
            "versionVerified": (
                readback["expectedFirmwareVersion"]
                == readback["observedFirmwareVersion"]
            ),
        }
        for field, derived in comparisons.items():
            self.assertIs(derived, True, field)
            self.assertEqual(final[field], derived, field)
            self.assertEqual(fixture["normalizedResults"][field], derived, field)
        self.assertEqual(final["firmwareVerified"], all(comparisons.values()))

    def test_firmware_observations_resolve_to_hashed_vendor_artifacts(self):
        cases = {
            "stock-to-vnish-success.json": (
                ("target-firmware-readback", "synthetic-vnish-firmware-v1"),
            ),
            "stock-to-vnish-failure.json": (
                ("failure-output", "synthetic-hashcore-runner-v1"),
            ),
            "braiins-to-stock-success.json": (
                ("stock-firmware-readback", "synthetic-stock-firmware-v1"),
            ),
            "braiins-restore-failure.json": (
                ("failure-output", "synthetic-braiins-toolbox-v1"),
                (
                    "post-operation-firmware-readback",
                    "synthetic-braiins-firmware-readback-v1",
                ),
            ),
            "post-reboot-identity-mismatch.json": (
                ("rediscovery", "synthetic-discovery-v1"),
            ),
        }
        validator = load_validator()
        for fixture_name, observations in cases.items():
            fixture = json.loads(
                (FIXTURES_DIR / "firmware" / fixture_name).read_text()
            )
            events = {event["event"]: event for event in fixture["replayInputs"]["events"]}
            raw_by_ref = {
                artifact["ref"]: artifact
                for artifact in fixture["replayInputs"]["rawArtifacts"]
            }
            referenced = set()
            for event_name, api_version in observations:
                refs = events[event_name]["payload"]["rawObservationRefs"]
                self.assertEqual(len(refs), 1, f"{fixture_name}:{event_name}")
                referenced.update(refs)
                artifact = raw_by_ref[refs[0]]
                self.assertEqual(
                    artifact["payload"]["apiVersion"],
                    api_version,
                    f"{fixture_name}:{event_name}",
                )
                self.assertEqual(
                    artifact["sha256"],
                    validator.canonical_json_hash(artifact["payload"]),
                    f"{fixture_name}:{event_name}",
                )
            scenario_refs = {
                ref for ref in raw_by_ref
                if ref != "raw-final-stopped-state-001"
            }
            self.assertTrue(referenced.issubset(scenario_refs), fixture_name)

    def test_firmware_mutations_have_identity_preflight_and_both_leases(self):
        mutation_events = {
            "stock-to-vnish-success.json": "command-plan-executed",
            "braiins-to-stock-success.json": "tool-executed",
            "stock-to-vnish-failure.json": "command-executed",
            "braiins-restore-failure.json": "tool-executed",
            "post-reboot-identity-mismatch.json": "reboot",
        }
        required_fields = {"model", "macAddress", "serialNumber", "controllerId"}
        for fixture_name, mutation_name in mutation_events.items():
            fixture = json.loads((FIXTURES_DIR / "firmware" / fixture_name).read_text())
            events = {event["event"]: event for event in fixture["replayInputs"]["events"]}
            identity = events["identity-verified"]["payload"]
            expected = identity["expectedIdentityManifest"]
            self.assertEqual(set(expected), required_fields, fixture_name)
            self.assertEqual(identity["observedIdentity"], expected, fixture_name)

            preflight = events["preflight-exact-target"]["payload"]
            self.assertEqual(preflight["expectedIdentityManifest"], expected, fixture_name)
            self.assertEqual(preflight["observedIdentity"], expected, fixture_name)
            self.assertEqual(set(preflight["matchingFields"]), required_fields, fixture_name)
            self.assertIs(preflight["passed"], True, fixture_name)

            initial_miner = events["miner-lease-acquired"]["payload"]
            initial_slot = events["slot-lease-acquired"]["payload"]
            self.assertIs(initial_miner["exclusive"], True, fixture_name)
            self.assertIs(initial_slot["exclusive"], True, fixture_name)

            execution_preflight = events[
                "execution-preflight-exact-target"
            ]["payload"]
            miner_lease = events["execution-miner-lease-acquired"]["payload"]
            slot_lease = events["execution-slot-lease-acquired"]["payload"]
            mutation = events[mutation_name]["payload"]
            self.assertEqual(execution_preflight["expectedIdentityManifest"], expected)
            self.assertEqual(execution_preflight["observedIdentity"], expected)
            self.assertEqual(set(execution_preflight["matchingFields"]), required_fields)
            self.assertIs(execution_preflight["passed"], True)
            self.assertEqual(execution_preflight["targetCount"], 1)
            self.assertEqual(execution_preflight["timestamp"], mutation["timestamp"])
            self.assertEqual(miner_lease["timestamp"], mutation["timestamp"])
            self.assertEqual(slot_lease["timestamp"], mutation["timestamp"])
            self.assertIs(miner_lease["exclusive"], True, fixture_name)
            self.assertIs(miner_lease["leaseVerified"], True, fixture_name)
            self.assertIs(slot_lease["exclusive"], True, fixture_name)
            self.assertIs(slot_lease["leaseVerified"], True, fixture_name)
            self.assertEqual(slot_lease["minerLeaseId"], miner_lease["minerLeaseId"])
            self.assertNotEqual(miner_lease["minerLeaseId"], initial_miner["minerLeaseId"])
            self.assertNotEqual(slot_lease["slotLeaseId"], initial_slot["slotLeaseId"])

            self.assertEqual(mutation["expectedIdentityManifest"], expected, fixture_name)
            self.assertEqual(mutation["observedIdentity"], expected, fixture_name)
            self.assertEqual(set(mutation["matchingFields"]), required_fields, fixture_name)
            expected_execution_pass = fixture_name not in {
                "stock-to-vnish-failure.json",
                "braiins-restore-failure.json",
            }
            self.assertIs(
                mutation["passed"], expected_execution_pass, fixture_name
            )
            self.assertEqual(mutation["targetCount"], 1, fixture_name)
            self.assertEqual(mutation["minerLeaseId"], miner_lease["minerLeaseId"])
            self.assertEqual(mutation["slotLeaseId"], slot_lease["slotLeaseId"])

            order = fixture["eventOrder"]
            for prerequisite in (
                "execution-preflight-exact-target",
                "execution-miner-lease-acquired",
                "execution-slot-lease-acquired",
            ):
                self.assertLess(
                    order.index(prerequisite), order.index(mutation_name), fixture_name
                )

    def test_firmware_execution_leases_are_fresh_and_live(self):
        mutation_events = {
            "stock-to-vnish-success.json": "command-plan-executed",
            "braiins-to-stock-success.json": "tool-executed",
            "stock-to-vnish-failure.json": "command-executed",
            "braiins-restore-failure.json": "tool-executed",
            "post-reboot-identity-mismatch.json": "reboot",
        }
        for fixture_name, mutation_name in mutation_events.items():
            fixture = json.loads((FIXTURES_DIR / "firmware" / fixture_name).read_text())
            events = {event["event"]: event["payload"]
                      for event in fixture["replayInputs"]["events"]}
            mutation = events[mutation_name]
            miner = events["execution-miner-lease-acquired"]
            slot = events["execution-slot-lease-acquired"]
            mutation_second = int(mutation["timestamp"][1:-1])
            miner_expiry = int(miner["expiresAt"][1:-1])
            slot_expiry = int(slot["expiresAt"][1:-1])
            self.assertEqual(miner["heartbeatAt"], mutation["timestamp"], fixture_name)
            self.assertEqual(slot["heartbeatAt"], mutation["timestamp"], fixture_name)
            self.assertEqual(miner["heartbeatIntervalSeconds"], 30, fixture_name)
            self.assertEqual(slot["heartbeatIntervalSeconds"], 30, fixture_name)
            self.assertGreater(miner_expiry, mutation_second, fixture_name)
            self.assertGreater(slot_expiry, mutation_second, fixture_name)
            self.assertIs(mutation["leaseLivenessVerified"], True, fixture_name)
            self.assertEqual(mutation["leaseHeartbeatAt"], mutation["timestamp"])
            self.assertEqual(mutation["minerLeaseExpiresAt"], miner["expiresAt"])
            self.assertEqual(mutation["slotLeaseExpiresAt"], slot["expiresAt"])
            self.assertEqual(mutation["minerLeaseId"], miner["minerLeaseId"])
            self.assertEqual(mutation["slotLeaseId"], slot["slotLeaseId"])

    def test_failed_flash_captures_concrete_identity_before_command(self):
        fixture = json.loads(
            (FIXTURES_DIR / "firmware" / "stock-to-vnish-failure.json").read_text()
        )
        events = {event["event"]: event for event in fixture["replayInputs"]["events"]}
        pre = events["pre-identity-evidence"]["payload"]
        expected = events["identity-verified"]["payload"]["expectedIdentityManifest"]
        self.assertEqual(pre["expectedIdentityManifest"], expected)
        self.assertEqual(pre["observedIdentity"], expected)
        self.assertEqual(
            set(pre["matchingFields"]),
            {"model", "macAddress", "serialNumber", "controllerId"},
        )
        self.assertLess(
            fixture["eventOrder"].index("pre-identity-evidence"),
            fixture["eventOrder"].index("command-executed"),
        )
        self.assertLess(
            int(pre["timestamp"][1:-1]),
            int(events["command-executed"]["payload"]["timestamp"][1:-1]),
        )

    def test_unverified_pause_remains_safety_attention_required(self):
        fixture = json.loads(
            (FIXTURES_DIR / "control" / "pause-verification-failure.json").read_text()
        )
        self.assertEqual(fixture["expectedResult"], "SAFETY_ATTENTION_REQUIRED")
        self.assertIs(fixture["normalizedResults"]["safetyAttentionRequired"], True)
        events = {event["event"]: event for event in fixture["replayInputs"]["events"]}
        final_pause = events["final-pause-not-sent"]["payload"]
        self.assertIs(final_pause["attempted"], False)
        self.assertIs(final_pause["blockedByUnverifiableTarget"], True)
        self.assertIs(final_pause["verified"], False)
        self.assertNotIn("minerLeaseId", final_pause)
        self.assertNotIn("slotLeaseId", final_pause)


class TestLeaseLifecycle(unittest.TestCase):
    def test_every_mutation_uses_owned_live_recoverable_leases(self):
        validator = load_validator()
        lease_count = 0
        mutation_count = 0
        for path in validator.discover_fixture_files():
            fixture = json.loads(path.read_text())
            events = {
                event["event"]: event["payload"]
                for event in fixture["replayInputs"]["events"]
            }
            miner_leases = {}
            slot_leases = {}
            for name, payload in events.items():
                if not name.endswith("lease-acquired"):
                    continue
                for field in validator.REQUIRED_LEASE_LIFECYCLE_FIELDS:
                    self.assertIn(field, payload, (fixture["name"], name, field))
                self.assertTrue(payload["leaseOwner"])
                self.assertEqual(payload["leaseState"], "active")
                self.assertEqual(
                    payload["recoveryPolicy"], validator.LEASE_RECOVERY_POLICY
                )
                self.assertGreater(payload["heartbeatIntervalSeconds"], 0)
                heartbeat = int(payload["heartbeatAt"][1:-1])
                acquired = int(payload["timestamp"][1:-1])
                expiry = int(payload["expiresAt"][1:-1])
                self.assertLessEqual(heartbeat, acquired)
                self.assertLess(acquired, expiry)
                if name.endswith("miner-lease-acquired"):
                    miner_leases[payload["minerLeaseId"]] = payload
                else:
                    slot_leases[payload["slotLeaseId"]] = payload
                lease_count += 1

            for name, payload in events.items():
                if name not in validator.MUTATION_EVENT_NAMES:
                    continue
                if "minerLeaseId" not in payload or "slotLeaseId" not in payload:
                    continue
                miner = miner_leases[payload["minerLeaseId"]]
                slot = slot_leases[payload["slotLeaseId"]]
                self.assertEqual(payload["leaseOwner"], miner["leaseOwner"])
                self.assertEqual(payload["leaseOwner"], slot["leaseOwner"])
                self.assertIs(payload["leaseLivenessVerified"], True)
                self.assertEqual(payload["leaseState"], "active")
                self.assertEqual(payload["leaseHeartbeatAt"], miner["heartbeatAt"])
                self.assertEqual(payload["minerLeaseExpiresAt"], miner["expiresAt"])
                self.assertEqual(payload["slotLeaseExpiresAt"], slot["expiresAt"])
                self.assertEqual(
                    payload["recoveryPolicy"], validator.LEASE_RECOVERY_POLICY
                )
                when = int(payload["timestamp"][1:-1])
                self.assertLess(when, int(payload["minerLeaseExpiresAt"][1:-1]))
                self.assertLess(when, int(payload["slotLeaseExpiresAt"][1:-1]))
                mutation_count += 1
        self.assertEqual(lease_count, 66)
        self.assertEqual(mutation_count, 28)

    def test_validator_rejects_incomplete_or_expired_mutation_leases(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = Path(tmp) / "fixtures"
            shutil.copytree(FIXTURES_DIR, tmp_fixtures)
            victim = tmp_fixtures / "s21" / "healthy-pass.json"
            fixture = json.loads(victim.read_text())
            events = {
                event["event"]: event["payload"]
                for event in fixture["replayInputs"]["events"]
            }
            del events["pool-miner-lease-acquired"]["leaseOwner"]
            events["pool-slot-lease-acquired"]["expiresAt"] = "+3s"
            events["pool-applied"]["slotLeaseExpiresAt"] = "+3s"

            spec = importlib.util.spec_from_file_location(
                "vf_lease_lifecycle_case", VALIDATOR_PATH
            )
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.FIXTURES_DIR = tmp_fixtures
            module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
            module.SCHEMA_PATH = tmp_fixtures / "schema.json"
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            manifest = json.loads(module.MANIFEST_PATH.read_text())
            entry = next(
                item for item in manifest["fixtureInventory"]
                if item["name"] == fixture["name"]
            )
            entry["sourceHash"] = fixture["sourceHash"]
            module.MANIFEST_PATH.write_text(json.dumps(manifest, indent=2))
            errors, _ = module.validate_corpus()
            self.assertTrue(
                any("missing lease lifecycle fields" in error for error in errors),
                errors,
            )
            self.assertTrue(
                any(
                    "live at acquisition" in error
                    or "outside live lease window" in error
                    for error in errors
                ),
                errors,
            )

    def test_validator_rejects_mutation_without_both_lease_ids(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = Path(tmp) / "fixtures"
            shutil.copytree(FIXTURES_DIR, tmp_fixtures)
            victim = tmp_fixtures / "s21" / "dead-chip.json"
            fixture = json.loads(victim.read_text())
            mutation = next(
                event["payload"]
                for event in fixture["replayInputs"]["events"]
                if event["event"] == "final-pause"
            )
            del mutation["minerLeaseId"]
            del mutation["slotLeaseId"]

            spec = importlib.util.spec_from_file_location(
                "vf_missing_mutation_leases_case", VALIDATOR_PATH
            )
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.FIXTURES_DIR = tmp_fixtures
            module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
            module.SCHEMA_PATH = tmp_fixtures / "schema.json"
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            manifest = json.loads(module.MANIFEST_PATH.read_text())
            entry = next(
                item for item in manifest["fixtureInventory"]
                if item["name"] == fixture["name"]
            )
            entry["sourceHash"] = fixture["sourceHash"]
            module.MANIFEST_PATH.write_text(json.dumps(manifest, indent=2))
            errors, _ = module.validate_corpus()
            self.assertTrue(
                any(
                    "mutation 'final-pause' requires both lease IDs" in error
                    for error in errors
                ),
                errors,
            )


    def test_validator_rejects_leases_acquired_after_mutation(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = Path(tmp) / "fixtures"
            shutil.copytree(FIXTURES_DIR, tmp_fixtures)
            victim = tmp_fixtures / "s21" / "dead-chip.json"
            fixture = json.loads(victim.read_text())
            lease_names = {
                "final-pause-miner-lease-acquired",
                "final-pause-slot-lease-acquired",
            }
            leases = [
                event for event in fixture["replayInputs"]["events"]
                if event["event"] in lease_names
            ]
            retained = [
                event for event in fixture["replayInputs"]["events"]
                if event["event"] not in lease_names
            ]
            mutation_index = next(
                index for index, event in enumerate(retained)
                if event["event"] == "final-pause"
            )
            for lease in leases:
                lease["payload"]["timestamp"] = "+15s"
                lease["payload"]["heartbeatAt"] = "+15s"
            retained[mutation_index]["payload"]["leaseHeartbeatAt"] = "+15s"
            fixture["replayInputs"]["events"] = (
                retained[:mutation_index + 1]
                + leases
                + retained[mutation_index + 1:]
            )
            fixture["eventOrder"] = [
                event["event"] for event in fixture["replayInputs"]["events"]
            ]

            spec = importlib.util.spec_from_file_location(
                "vf_future_lease_case", VALIDATOR_PATH
            )
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.FIXTURES_DIR = tmp_fixtures
            module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
            module.SCHEMA_PATH = tmp_fixtures / "schema.json"
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            manifest = json.loads(module.MANIFEST_PATH.read_text())
            entry = next(
                item for item in manifest["fixtureInventory"]
                if item["name"] == fixture["name"]
            )
            entry["sourceHash"] = fixture["sourceHash"]
            module.MANIFEST_PATH.write_text(json.dumps(manifest, indent=2))
            errors, _ = module.validate_corpus()
            self.assertTrue(
                any(
                    "lease acquisition must precede" in error
                    for error in errors
                ),
                errors,
            )

    def test_validator_enforces_lease_heartbeat_interval(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = Path(tmp) / "fixtures"
            shutil.copytree(FIXTURES_DIR, tmp_fixtures)
            victim = tmp_fixtures / "s21" / "dead-chip.json"
            fixture = json.loads(victim.read_text())
            events = {
                event["event"]: event["payload"]
                for event in fixture["replayInputs"]["events"]
            }
            for name in (
                "final-pause-miner-lease-acquired",
                "final-pause-slot-lease-acquired",
            ):
                events[name]["heartbeatAt"] = "+0s"
                events[name]["heartbeatIntervalSeconds"] = 1
            events["final-pause"]["leaseHeartbeatAt"] = "+0s"

            spec = importlib.util.spec_from_file_location(
                "vf_stale_heartbeat_case", VALIDATOR_PATH
            )
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.FIXTURES_DIR = tmp_fixtures
            module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
            module.SCHEMA_PATH = tmp_fixtures / "schema.json"
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            manifest = json.loads(module.MANIFEST_PATH.read_text())
            entry = next(
                item for item in manifest["fixtureInventory"]
                if item["name"] == fixture["name"]
            )
            entry["sourceHash"] = fixture["sourceHash"]
            module.MANIFEST_PATH.write_text(json.dumps(manifest, indent=2))
            errors, _ = module.validate_corpus()
            self.assertTrue(
                any(
                    "heartbeat is older than heartbeatIntervalSeconds" in error
                    for error in errors
                ),
                errors,
            )



    def test_validator_requires_preflight_before_mutation(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = Path(tmp) / "fixtures"
            shutil.copytree(FIXTURES_DIR, tmp_fixtures)
            victim = tmp_fixtures / "s21" / "healthy-pass.json"
            fixture = json.loads(victim.read_text())
            events = fixture["replayInputs"]["events"]
            preflight_index = next(
                index for index, event in enumerate(events)
                if event["event"] == "pool-preflight"
            )
            preflight = events.pop(preflight_index)
            mutation_index = next(
                index for index, event in enumerate(events)
                if event["event"] == "pool-applied"
            )
            events.insert(mutation_index + 1, preflight)
            fixture["eventOrder"] = [event["event"] for event in events]

            spec = importlib.util.spec_from_file_location(
                "vf_late_preflight_case", VALIDATOR_PATH
            )
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.FIXTURES_DIR = tmp_fixtures
            module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
            module.SCHEMA_PATH = tmp_fixtures / "schema.json"
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            manifest = json.loads(module.MANIFEST_PATH.read_text())
            entry = next(
                item for item in manifest["fixtureInventory"]
                if item["name"] == fixture["name"]
            )
            entry["sourceHash"] = fixture["sourceHash"]
            module.MANIFEST_PATH.write_text(json.dumps(manifest, indent=2))
            errors, _ = module.validate_corpus()
            self.assertTrue(
                any(
                    "must follow a preceding 'pool-preflight'" in error
                    for error in errors
                ),
                errors,
            )

    def test_validator_requires_parser_version_for_all_raw_backed_events(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = Path(tmp) / "fixtures"
            shutil.copytree(FIXTURES_DIR, tmp_fixtures)
            victim = tmp_fixtures / "s21" / "dead-chip.json"
            fixture = json.loads(victim.read_text())
            stopped = next(
                event for event in fixture["replayInputs"]["events"]
                if event["event"] == "stopped-state-verified"
            )
            del stopped["payload"]["parserVersion"]

            spec = importlib.util.spec_from_file_location(
                "vf_unversioned_raw_case", VALIDATOR_PATH
            )
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.FIXTURES_DIR = tmp_fixtures
            module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
            module.SCHEMA_PATH = tmp_fixtures / "schema.json"
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            manifest = json.loads(module.MANIFEST_PATH.read_text())
            entry = next(
                item for item in manifest["fixtureInventory"]
                if item["name"] == fixture["name"]
            )
            entry["sourceHash"] = fixture["sourceHash"]
            module.MANIFEST_PATH.write_text(json.dumps(manifest, indent=2))
            errors, _ = module.validate_corpus()
            self.assertTrue(
                any(
                    "raw-backed event 'stopped-state-verified' must pin" in error
                    for error in errors
                ),
                errors,
            )


    def test_validator_binds_stopped_state_identity_to_final_pause_target(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = Path(tmp) / "fixtures"
            shutil.copytree(FIXTURES_DIR, tmp_fixtures)
            victim = tmp_fixtures / "s21" / "dead-chip.json"
            fixture = json.loads(victim.read_text())
            stopped = next(
                event for event in fixture["replayInputs"]["events"]
                if event["event"] == "stopped-state-verified"
            )
            other_identity = {
                "controllerId": "synthetic-controller-999",
                "macAddress": "synthetic-mac-999",
                "model": "S21-synthetic",
                "serialNumber": "synthetic-serial-999",
            }
            stopped["payload"]["observedIdentity"] = other_identity
            raw_ref = stopped["payload"]["rawObservationRefs"][0]
            raw_artifact = next(
                artifact for artifact in fixture["replayInputs"]["rawArtifacts"]
                if artifact["ref"] == raw_ref
            )
            raw_artifact["payload"]["minerStatus"][
                "observedIdentity"
            ] = other_identity

            spec = importlib.util.spec_from_file_location(
                "vf_wrong_stopped_identity_case", VALIDATOR_PATH
            )
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.FIXTURES_DIR = tmp_fixtures
            module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
            module.SCHEMA_PATH = tmp_fixtures / "schema.json"
            raw_artifact["sha256"] = module.canonical_json_hash(
                raw_artifact["payload"]
            )
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            manifest = json.loads(module.MANIFEST_PATH.read_text())
            entry = next(
                item for item in manifest["fixtureInventory"]
                if item["name"] == fixture["name"]
            )
            entry["sourceHash"] = fixture["sourceHash"]
            module.MANIFEST_PATH.write_text(json.dumps(manifest, indent=2))
            errors, _ = module.validate_corpus()
            self.assertTrue(
                any(
                    "stopped-state-verified' observed identity does not match"
                    in error
                    for error in errors
                ),
                errors,
            )

    def test_validator_binds_slot_lease_resource_to_slot_id(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = Path(tmp) / "fixtures"
            shutil.copytree(FIXTURES_DIR, tmp_fixtures)
            victim = tmp_fixtures / "s21" / "dead-chip.json"
            fixture = json.loads(victim.read_text())
            slot_lease = next(
                event for event in fixture["replayInputs"]["events"]
                if event["event"] == "final-pause-slot-lease-acquired"
            )
            slot_lease["payload"][
                "leaseResourceId"
            ] = "synthetic-slot-neighbor"

            spec = importlib.util.spec_from_file_location(
                "vf_wrong_slot_resource_case", VALIDATOR_PATH
            )
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.FIXTURES_DIR = tmp_fixtures
            module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
            module.SCHEMA_PATH = tmp_fixtures / "schema.json"
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            manifest = json.loads(module.MANIFEST_PATH.read_text())
            entry = next(
                item for item in manifest["fixtureInventory"]
                if item["name"] == fixture["name"]
            )
            entry["sourceHash"] = fixture["sourceHash"]
            module.MANIFEST_PATH.write_text(json.dumps(manifest, indent=2))
            errors, _ = module.validate_corpus()
            self.assertTrue(
                any(
                    "leaseResourceId must equal slotId" in error
                    for error in errors
                ),
                errors,
            )


    def test_validator_binds_miner_lease_resource_to_preflight_target(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = Path(tmp) / "fixtures"
            shutil.copytree(FIXTURES_DIR, tmp_fixtures)
            victim = (
                tmp_fixtures
                / "firmware"
                / "stock-to-vnish-success.json"
            )
            fixture = json.loads(victim.read_text())
            miner_lease = next(
                event for event in fixture["replayInputs"]["events"]
                if event["event"] == "execution-miner-lease-acquired"
            )
            miner_lease["payload"]["identity"] = "synthetic-miner-neighbor"
            miner_lease["payload"][
                "leaseResourceId"
            ] = "synthetic-miner-neighbor"

            spec = importlib.util.spec_from_file_location(
                "vf_wrong_miner_resource_case", VALIDATOR_PATH
            )
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.FIXTURES_DIR = tmp_fixtures
            module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
            module.SCHEMA_PATH = tmp_fixtures / "schema.json"
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            manifest = json.loads(module.MANIFEST_PATH.read_text())
            entry = next(
                item for item in manifest["fixtureInventory"]
                if item["name"] == fixture["name"]
            )
            entry["sourceHash"] = fixture["sourceHash"]
            module.MANIFEST_PATH.write_text(json.dumps(manifest, indent=2))
            errors, _ = module.validate_corpus()
            self.assertTrue(
                any(
                    "miner lease resource does not identify its preflight target"
                    in error
                    for error in errors
                ),
                errors,
            )

    def test_validator_cross_checks_raw_preflight_identity(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = Path(tmp) / "fixtures"
            shutil.copytree(FIXTURES_DIR, tmp_fixtures)
            victim = tmp_fixtures / "s21" / "dead-chip.json"
            fixture = json.loads(victim.read_text())
            preflight = next(
                event for event in fixture["replayInputs"]["events"]
                if event["event"] == "final-pause-preflight"
            )
            raw_ref = preflight["payload"]["rawObservationRefs"][0]
            raw_artifact = next(
                artifact for artifact in fixture["replayInputs"]["rawArtifacts"]
                if artifact["ref"] == raw_ref
            )
            raw_artifact["payload"]["identity"] = {
                "controllerId": "synthetic-controller-999",
                "macAddress": "synthetic-mac-999",
                "model": "S21-synthetic",
                "serialNumber": "synthetic-serial-999",
            }

            spec = importlib.util.spec_from_file_location(
                "vf_wrong_raw_preflight_case", VALIDATOR_PATH
            )
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.FIXTURES_DIR = tmp_fixtures
            module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
            module.SCHEMA_PATH = tmp_fixtures / "schema.json"
            raw_artifact["sha256"] = module.canonical_json_hash(
                raw_artifact["payload"]
            )
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            manifest = json.loads(module.MANIFEST_PATH.read_text())
            entry = next(
                item for item in manifest["fixtureInventory"]
                if item["name"] == fixture["name"]
            )
            entry["sourceHash"] = fixture["sourceHash"]
            module.MANIFEST_PATH.write_text(json.dumps(manifest, indent=2))
            errors, _ = module.validate_corpus()
            self.assertTrue(
                any(
                    "raw identity does not match normalized observedIdentity"
                    in error
                    for error in errors
                ),
                errors,
            )


    def test_validator_cross_checks_raw_stopped_state(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = Path(tmp) / "fixtures"
            shutil.copytree(FIXTURES_DIR, tmp_fixtures)
            victim = tmp_fixtures / "s21" / "dead-chip.json"
            fixture = json.loads(victim.read_text())
            stopped = next(
                event for event in fixture["replayInputs"]["events"]
                if event["event"] == "stopped-state-verified"
            )
            raw_ref = stopped["payload"]["rawObservationRefs"][0]
            raw_artifact = next(
                artifact for artifact in fixture["replayInputs"]["rawArtifacts"]
                if artifact["ref"] == raw_ref
            )
            raw_artifact["payload"]["minerStatus"]["observedIdentity"] = {
                "controllerId": "synthetic-controller-999",
                "macAddress": "synthetic-mac-999",
                "model": "S21-synthetic",
                "serialNumber": "synthetic-serial-999",
            }

            spec = importlib.util.spec_from_file_location(
                "vf_wrong_raw_stopped_state_case", VALIDATOR_PATH
            )
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.FIXTURES_DIR = tmp_fixtures
            module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
            module.SCHEMA_PATH = tmp_fixtures / "schema.json"
            raw_artifact["sha256"] = module.canonical_json_hash(
                raw_artifact["payload"]
            )
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            manifest = json.loads(module.MANIFEST_PATH.read_text())
            entry = next(
                item for item in manifest["fixtureInventory"]
                if item["name"] == fixture["name"]
            )
            entry["sourceHash"] = fixture["sourceHash"]
            module.MANIFEST_PATH.write_text(json.dumps(manifest, indent=2))
            errors, _ = module.validate_corpus()
            self.assertTrue(
                any(
                    "raw minerStatus.observedIdentity does not match normalized"
                    in error
                    for error in errors
                ),
                errors,
            )

    def test_validator_enforces_mutation_preflight_freshness(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = Path(tmp) / "fixtures"
            shutil.copytree(FIXTURES_DIR, tmp_fixtures)
            victim = tmp_fixtures / "s21" / "dead-chip.json"
            fixture = json.loads(victim.read_text())
            events = {
                event["event"]: event["payload"]
                for event in fixture["replayInputs"]["events"]
            }
            for name in (
                "final-pause-miner-lease-acquired",
                "final-pause-slot-lease-acquired",
            ):
                events[name]["timestamp"] = "+100s"
                events[name]["heartbeatAt"] = "+100s"
                events[name]["expiresAt"] = "+160s"
            mutation = events["final-pause"]
            mutation["timestamp"] = "+100s"
            mutation["leaseHeartbeatAt"] = "+100s"
            mutation["minerLeaseExpiresAt"] = "+160s"
            mutation["slotLeaseExpiresAt"] = "+160s"
            events["stopped-state-verified"]["timestamp"] = "+101s"

            spec = importlib.util.spec_from_file_location(
                "vf_stale_preflight_case", VALIDATOR_PATH
            )
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.FIXTURES_DIR = tmp_fixtures
            module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
            module.SCHEMA_PATH = tmp_fixtures / "schema.json"
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            manifest = json.loads(module.MANIFEST_PATH.read_text())
            entry = next(
                item for item in manifest["fixtureInventory"]
                if item["name"] == fixture["name"]
            )
            entry["sourceHash"] = fixture["sourceHash"]
            module.MANIFEST_PATH.write_text(json.dumps(manifest, indent=2))
            errors, _ = module.validate_corpus()
            self.assertTrue(
                any(
                    "preflight must be no more than 5 seconds old" in error
                    for error in errors
                ),
                errors,
            )


    def test_validator_cross_checks_vendor_fault_artifact(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = Path(tmp) / "fixtures"
            shutil.copytree(FIXTURES_DIR, tmp_fixtures)
            victim = tmp_fixtures / "s21" / "dead-fan-startup.json"
            fixture = json.loads(victim.read_text())
            vendor_event = next(
                event for event in fixture["replayInputs"]["events"]
                if event["event"] == "vendor-message"
            )
            raw_ref = vendor_event["payload"]["rawObservationRefs"][0]
            raw_artifact = next(
                artifact for artifact in fixture["replayInputs"]["rawArtifacts"]
                if artifact["ref"] == raw_ref
            )
            status = raw_artifact["payload"]["minerStatus"]
            status["messages"][0]["code"] = "9999"
            status["fans"][0]["rpm"] = 5000
            status["fans"][0]["status"] = "healthy"

            spec = importlib.util.spec_from_file_location(
                "vf_wrong_vendor_fault_case", VALIDATOR_PATH
            )
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.FIXTURES_DIR = tmp_fixtures
            module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
            module.SCHEMA_PATH = tmp_fixtures / "schema.json"
            raw_artifact["sha256"] = module.canonical_json_hash(
                raw_artifact["payload"]
            )
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            manifest = json.loads(module.MANIFEST_PATH.read_text())
            entry = next(
                item for item in manifest["fixtureInventory"]
                if item["name"] == fixture["name"]
            )
            entry["sourceHash"] = fixture["sourceHash"]
            module.MANIFEST_PATH.write_text(json.dumps(manifest, indent=2))
            errors, _ = module.validate_corpus()
            self.assertTrue(
                any(
                    "does not reproduce the normalized missing-fan vendor fault"
                    in error
                    for error in errors
                ),
                errors,
            )

    def test_validator_cross_checks_successful_firmware_raw_output(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = Path(tmp) / "fixtures"
            shutil.copytree(FIXTURES_DIR, tmp_fixtures)
            victim = (
                tmp_fixtures
                / "firmware"
                / "stock-to-vnish-success.json"
            )
            fixture = json.loads(victim.read_text())
            execution = next(
                event for event in fixture["replayInputs"]["events"]
                if event["event"] == "command-plan-executed"
            )
            raw_ref = execution["payload"]["rawCommandRefs"][0]
            raw_artifact = next(
                artifact for artifact in fixture["replayInputs"]["rawArtifacts"]
                if artifact["ref"] == raw_ref
            )
            result = raw_artifact["payload"]["commandResult"]
            result["exitCode"] = 1
            result["state"] = "failed (synthetic)"

            spec = importlib.util.spec_from_file_location(
                "vf_wrong_firmware_output_case", VALIDATOR_PATH
            )
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.FIXTURES_DIR = tmp_fixtures
            module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
            module.SCHEMA_PATH = tmp_fixtures / "schema.json"
            raw_artifact["sha256"] = module.canonical_json_hash(
                raw_artifact["payload"]
            )
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            manifest = json.loads(module.MANIFEST_PATH.read_text())
            entry = next(
                item for item in manifest["fixtureInventory"]
                if item["name"] == fixture["name"]
            )
            entry["sourceHash"] = fixture["sourceHash"]
            module.MANIFEST_PATH.write_text(json.dumps(manifest, indent=2))
            errors, _ = module.validate_corpus()
            self.assertTrue(
                any(
                    "hashcore raw commandResult.exitCode does not match"
                    in error
                    for error in errors
                ),
                errors,
            )

    def test_validator_cross_checks_identity_readback_artifact(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = Path(tmp) / "fixtures"
            shutil.copytree(FIXTURES_DIR, tmp_fixtures)
            victim = (
                tmp_fixtures
                / "firmware"
                / "stock-to-vnish-failure.json"
            )
            fixture = json.loads(victim.read_text())
            identity_event = next(
                event for event in fixture["replayInputs"]["events"]
                if event["event"] == "post-identity-evidence"
            )
            raw_ref = identity_event["payload"]["rawObservationRefs"][0]
            raw_artifact = next(
                artifact for artifact in fixture["replayInputs"]["rawArtifacts"]
                if artifact["ref"] == raw_ref
            )
            raw_artifact["payload"]["identity"][
                "controllerId"
            ] = "synthetic-controller-999"

            spec = importlib.util.spec_from_file_location(
                "vf_wrong_identity_readback_case", VALIDATOR_PATH
            )
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.FIXTURES_DIR = tmp_fixtures
            module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
            module.SCHEMA_PATH = tmp_fixtures / "schema.json"
            raw_artifact["sha256"] = module.canonical_json_hash(
                raw_artifact["payload"]
            )
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            manifest = json.loads(module.MANIFEST_PATH.read_text())
            entry = next(
                item for item in manifest["fixtureInventory"]
                if item["name"] == fixture["name"]
            )
            entry["sourceHash"] = fixture["sourceHash"]
            module.MANIFEST_PATH.write_text(json.dumps(manifest, indent=2))
            errors, _ = module.validate_corpus()
            self.assertTrue(
                any(
                    "raw identity does not match normalized observedIdentity"
                    in error
                    for error in errors
                ),
                errors,
            )


    def test_validator_cross_checks_healthy_sample_artifact(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = Path(tmp) / "fixtures"
            shutil.copytree(FIXTURES_DIR, tmp_fixtures)
            victim = tmp_fixtures / "s21" / "healthy-pass.json"
            fixture = json.loads(victim.read_text())
            samples_event = next(
                event for event in fixture["replayInputs"]["events"]
                if event["event"] == "mining-samples"
            )
            sample = samples_event["payload"]["samples"][0]
            raw_ref = sample["rawObservationRefs"][0]
            raw_artifact = next(
                artifact for artifact in fixture["replayInputs"]["rawArtifacts"]
                if artifact["ref"] == raw_ref
            )
            status = raw_artifact["payload"]["minerStatus"]
            status["hashrate"]["instant_ths"] = 1
            status["boards"][0]["asic_count"] = 0

            spec = importlib.util.spec_from_file_location(
                "vf_wrong_healthy_sample_case", VALIDATOR_PATH
            )
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.FIXTURES_DIR = tmp_fixtures
            module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
            module.SCHEMA_PATH = tmp_fixtures / "schema.json"
            raw_artifact["sha256"] = module.canonical_json_hash(
                raw_artifact["payload"]
            )
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            manifest = json.loads(module.MANIFEST_PATH.read_text())
            entry = next(
                item for item in manifest["fixtureInventory"]
                if item["name"] == fixture["name"]
            )
            entry["sourceHash"] = fixture["sourceHash"]
            module.MANIFEST_PATH.write_text(json.dumps(manifest, indent=2))
            errors, _ = module.validate_corpus()
            self.assertTrue(
                any(
                    "mining-samples sample hashrate does not match" in error
                    for error in errors
                ),
                errors,
            )

    def test_validator_cross_checks_failed_firmware_artifact(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = Path(tmp) / "fixtures"
            shutil.copytree(FIXTURES_DIR, tmp_fixtures)
            victim = (
                tmp_fixtures
                / "firmware"
                / "stock-to-vnish-failure.json"
            )
            fixture = json.loads(victim.read_text())
            failure = next(
                event for event in fixture["replayInputs"]["events"]
                if event["event"] == "failure-output"
            )
            raw_ref = failure["payload"]["rawObservationRefs"][0]
            raw_artifact = next(
                artifact for artifact in fixture["replayInputs"]["rawArtifacts"]
                if artifact["ref"] == raw_ref
            )
            result = raw_artifact["payload"]["commandResult"]
            result["exitCode"] = 0
            result["state"] = "completed"

            spec = importlib.util.spec_from_file_location(
                "vf_wrong_failed_firmware_case", VALIDATOR_PATH
            )
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.FIXTURES_DIR = tmp_fixtures
            module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
            module.SCHEMA_PATH = tmp_fixtures / "schema.json"
            raw_artifact["sha256"] = module.canonical_json_hash(
                raw_artifact["payload"]
            )
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            manifest = json.loads(module.MANIFEST_PATH.read_text())
            entry = next(
                item for item in manifest["fixtureInventory"]
                if item["name"] == fixture["name"]
            )
            entry["sourceHash"] = fixture["sourceHash"]
            module.MANIFEST_PATH.write_text(json.dumps(manifest, indent=2))
            errors, _ = module.validate_corpus()
            self.assertTrue(
                any(
                    "failed HashCore raw exitCode does not match" in error
                    for error in errors
                ),
                errors,
            )

    def test_validator_cross_checks_failed_pause_session(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = Path(tmp) / "fixtures"
            shutil.copytree(FIXTURES_DIR, tmp_fixtures)
            victim = (
                tmp_fixtures
                / "control"
                / "pause-verification-failure.json"
            )
            fixture = json.loads(victim.read_text())
            raw_artifact = next(
                artifact for artifact in fixture["replayInputs"]["rawArtifacts"]
                if artifact["ref"] == "raw-control-session-002"
            )
            responses = {
                response["event"]: response["body"]
                for response in raw_artifact["payload"]["responses"]
            }
            responses["non-zero-telemetry"]["hashrate"] = "0 TH/s"
            responses["non-zero-telemetry"]["power"] = "0 W"
            responses["loss-of-reachability"]["reachable"] = True

            spec = importlib.util.spec_from_file_location(
                "vf_wrong_failed_pause_case", VALIDATOR_PATH
            )
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.FIXTURES_DIR = tmp_fixtures
            module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
            module.SCHEMA_PATH = tmp_fixtures / "schema.json"
            raw_artifact["sha256"] = module.canonical_json_hash(
                raw_artifact["payload"]
            )
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            manifest = json.loads(module.MANIFEST_PATH.read_text())
            entry = next(
                item for item in manifest["fixtureInventory"]
                if item["name"] == fixture["name"]
            )
            entry["sourceHash"] = fixture["sourceHash"]
            module.MANIFEST_PATH.write_text(json.dumps(manifest, indent=2))
            errors, _ = module.validate_corpus()
            self.assertTrue(
                any(
                    "failed-pause raw post-pause hashrate does not match"
                    in error
                    for error in errors
                ),
                errors,
            )

    def test_validator_cross_checks_print_session(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = Path(tmp) / "fixtures"
            shutil.copytree(FIXTURES_DIR, tmp_fixtures)
            victim = (
                tmp_fixtures
                / "printing"
                / "accepted-never-completes.json"
            )
            fixture = json.loads(victim.read_text())
            raw_artifact = next(
                artifact for artifact in fixture["replayInputs"]["rawArtifacts"]
                if artifact["ref"] == "raw-print-session-100"
            )
            final_response = raw_artifact["payload"]["responses"][-1]
            final_response["completed"] = True
            final_response["state"] = "completed"

            spec = importlib.util.spec_from_file_location(
                "vf_wrong_print_session_case", VALIDATOR_PATH
            )
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.FIXTURES_DIR = tmp_fixtures
            module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
            module.SCHEMA_PATH = tmp_fixtures / "schema.json"
            raw_artifact["sha256"] = module.canonical_json_hash(
                raw_artifact["payload"]
            )
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            manifest = json.loads(module.MANIFEST_PATH.read_text())
            entry = next(
                item for item in manifest["fixtureInventory"]
                if item["name"] == fixture["name"]
            )
            entry["sourceHash"] = fixture["sourceHash"]
            module.MANIFEST_PATH.write_text(json.dumps(manifest, indent=2))
            errors, _ = module.validate_corpus()
            self.assertTrue(
                any(
                    "incomplete print workflow for completed" in error
                    for error in errors
                ),
                errors,
            )


    def test_validator_cross_checks_dead_chip_artifact(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = Path(tmp) / "fixtures"
            shutil.copytree(FIXTURES_DIR, tmp_fixtures)
            victim = tmp_fixtures / "s21" / "dead-chip.json"
            fixture = json.loads(victim.read_text())
            raw_artifact = next(
                artifact for artifact in fixture["replayInputs"]["rawArtifacts"]
                if artifact["ref"] == "raw-s21-chip-count-001"
            )
            for chain in raw_artifact["payload"]["minerStatus"]["chains"]:
                chain["chipCount"] = 108

            spec = importlib.util.spec_from_file_location(
                "vf_wrong_dead_chip_case", VALIDATOR_PATH
            )
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.FIXTURES_DIR = tmp_fixtures
            module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
            module.SCHEMA_PATH = tmp_fixtures / "schema.json"
            raw_artifact["sha256"] = module.canonical_json_hash(
                raw_artifact["payload"]
            )
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            manifest = json.loads(module.MANIFEST_PATH.read_text())
            entry = next(
                item for item in manifest["fixtureInventory"]
                if item["name"] == fixture["name"]
            )
            entry["sourceHash"] = fixture["sourceHash"]
            module.MANIFEST_PATH.write_text(json.dumps(manifest, indent=2))
            errors, _ = module.validate_corpus()
            self.assertTrue(
                any(
                    "dead-chip raw per-chain counts do not match" in error
                    for error in errors
                ),
                errors,
            )

    def test_validator_requires_positive_successful_resume_telemetry(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = Path(tmp) / "fixtures"
            shutil.copytree(FIXTURES_DIR, tmp_fixtures)
            victim = tmp_fixtures / "control" / "already-paused.json"
            fixture = json.loads(victim.read_text())
            raw_artifact = next(
                artifact for artifact in fixture["replayInputs"]["rawArtifacts"]
                if artifact["ref"] == "raw-control-session-001"
            )
            mining_raw = next(
                response["body"]
                for response in raw_artifact["payload"]["responses"]
                if response["event"] == "mining-evidence"
            )
            mining_raw["hashrate"] = "0 TH/s"
            mining_raw["power"] = "0 W"
            mining_event = next(
                event["payload"]
                for event in fixture["replayInputs"]["events"]
                if event["event"] == "mining-evidence"
            )
            mining_event["postResumeHashrate"] = "0 TH/s"
            mining_event["postResumePower"] = "0 W"

            spec = importlib.util.spec_from_file_location(
                "vf_zero_successful_control_case", VALIDATOR_PATH
            )
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.FIXTURES_DIR = tmp_fixtures
            module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
            module.SCHEMA_PATH = tmp_fixtures / "schema.json"
            raw_artifact["sha256"] = module.canonical_json_hash(
                raw_artifact["payload"]
            )
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any(
                    "successful resume requires positive raw mining telemetry"
                    in error
                    for error in errors
                ),
                errors,
            )

    def test_validator_cross_checks_successful_control_session(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = Path(tmp) / "fixtures"
            shutil.copytree(FIXTURES_DIR, tmp_fixtures)
            victim = tmp_fixtures / "control" / "already-paused.json"
            fixture = json.loads(victim.read_text())
            raw_artifact = next(
                artifact for artifact in fixture["replayInputs"]["rawArtifacts"]
                if artifact["ref"] == "raw-control-session-001"
            )
            responses = {
                response["event"]: response["body"]
                for response in raw_artifact["payload"]["responses"]
            }
            responses["resume-command"]["accepted"] = False
            responses["resume-success"]["resumeAcknowledged"] = False
            responses["mining-evidence"].update(
                {"hashrate": "0 TH/s", "isPaused": True, "power": "0 W"}
            )

            spec = importlib.util.spec_from_file_location(
                "vf_wrong_successful_control_case", VALIDATOR_PATH
            )
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.FIXTURES_DIR = tmp_fixtures
            module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
            module.SCHEMA_PATH = tmp_fixtures / "schema.json"
            raw_artifact["sha256"] = module.canonical_json_hash(
                raw_artifact["payload"]
            )
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            manifest = json.loads(module.MANIFEST_PATH.read_text())
            entry = next(
                item for item in manifest["fixtureInventory"]
                if item["name"] == fixture["name"]
            )
            entry["sourceHash"] = fixture["sourceHash"]
            module.MANIFEST_PATH.write_text(json.dumps(manifest, indent=2))
            errors, _ = module.validate_corpus()
            self.assertTrue(
                any(
                    "control raw resume command acceptance does not match"
                    in error
                    for error in errors
                ),
                errors,
            )
            self.assertTrue(
                any(
                    "successful resume raw state does not support" in error
                    for error in errors
                ),
                errors,
            )

    def test_validator_cross_checks_versioned_correction_artifacts(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = Path(tmp) / "fixtures"
            shutil.copytree(FIXTURES_DIR, tmp_fixtures)
            victim = (
                tmp_fixtures / "reporting" / "versioned-correction.json"
            )
            fixture = json.loads(victim.read_text())
            raw_artifact = next(
                artifact for artifact in fixture["replayInputs"]["rawArtifacts"]
                if artifact["ref"] == "raw-report-version-corrected-301"
            )
            report = raw_artifact["payload"]["report"]
            report["owner"] = "synthetic-other-owner"
            report["content"][3] = "Owner: synthetic-other-owner"

            spec = importlib.util.spec_from_file_location(
                "vf_wrong_correction_snapshot_case", VALIDATOR_PATH
            )
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.FIXTURES_DIR = tmp_fixtures
            module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
            module.SCHEMA_PATH = tmp_fixtures / "schema.json"
            raw_artifact["sha256"] = module.canonical_json_hash(
                raw_artifact["payload"]
            )
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            manifest = json.loads(module.MANIFEST_PATH.read_text())
            entry = next(
                item for item in manifest["fixtureInventory"]
                if item["name"] == fixture["name"]
            )
            entry["sourceHash"] = fixture["sourceHash"]
            module.MANIFEST_PATH.write_text(json.dumps(manifest, indent=2))
            errors, _ = module.validate_corpus()
            self.assertTrue(
                any(
                    "corrected raw report does not match the normalized snapshot"
                    in error
                    for error in errors
                ),
                errors,
            )


    def test_validator_cross_checks_firmware_readback_artifact(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = Path(tmp) / "fixtures"
            shutil.copytree(FIXTURES_DIR, tmp_fixtures)
            victim = (
                tmp_fixtures / "firmware" / "stock-to-vnish-success.json"
            )
            fixture = json.loads(victim.read_text())
            raw_artifact = next(
                artifact for artifact in fixture["replayInputs"]["rawArtifacts"]
                if artifact["ref"] == "raw-vnish-firmware-readback-001"
            )
            firmware = raw_artifact["payload"]["minerStatus"]["firmware"]
            firmware.update(
                {
                    "apiReady": False,
                    "build": "stock-synthetic",
                    "controlBoard": "synthetic-other-board",
                    "family": "stock",
                    "version": "stock-synthetic-2026.01",
                }
            )

            spec = importlib.util.spec_from_file_location(
                "vf_wrong_firmware_readback_case", VALIDATOR_PATH
            )
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.FIXTURES_DIR = tmp_fixtures
            module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
            module.SCHEMA_PATH = tmp_fixtures / "schema.json"
            raw_artifact["sha256"] = module.canonical_json_hash(
                raw_artifact["payload"]
            )
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            manifest = json.loads(module.MANIFEST_PATH.read_text())
            entry = next(
                item for item in manifest["fixtureInventory"]
                if item["name"] == fixture["name"]
            )
            entry["sourceHash"] = fixture["sourceHash"]
            module.MANIFEST_PATH.write_text(json.dumps(manifest, indent=2))
            errors, _ = module.validate_corpus()
            self.assertTrue(
                any(
                    "firmware raw build does not match" in error
                    for error in errors
                ),
                errors,
            )
            self.assertTrue(
                any(
                    "firmware raw API readiness does not match" in error
                    for error in errors
                ),
                errors,
            )

    def test_validator_cross_checks_healthy_setup_readback(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = Path(tmp) / "fixtures"
            shutil.copytree(FIXTURES_DIR, tmp_fixtures)
            victim = tmp_fixtures / "s21" / "healthy-pass.json"
            fixture = json.loads(victim.read_text())
            raw_artifact = next(
                artifact for artifact in fixture["replayInputs"]["rawArtifacts"]
                if artifact["ref"] == "raw-pool-readback-setup-001"
            )
            raw_artifact["payload"]["response"]["pools"][0][
                "workerName"
            ] = "synthetic-other-worker"

            spec = importlib.util.spec_from_file_location(
                "vf_wrong_healthy_setup_case", VALIDATOR_PATH
            )
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.FIXTURES_DIR = tmp_fixtures
            module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
            module.SCHEMA_PATH = tmp_fixtures / "schema.json"
            raw_artifact["sha256"] = module.canonical_json_hash(
                raw_artifact["payload"]
            )
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            manifest = json.loads(module.MANIFEST_PATH.read_text())
            entry = next(
                item for item in manifest["fixtureInventory"]
                if item["name"] == fixture["name"]
            )
            entry["sourceHash"] = fixture["sourceHash"]
            module.MANIFEST_PATH.write_text(json.dumps(manifest, indent=2))
            errors, _ = module.validate_corpus()
            self.assertTrue(
                any(
                    "healthy setup raw pool readback does not match" in error
                    for error in errors
                ),
                errors,
            )

    def test_validator_derives_report_from_raw_evidence(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = Path(tmp) / "fixtures"
            shutil.copytree(FIXTURES_DIR, tmp_fixtures)
            victim = (
                tmp_fixtures / "reporting" / "pass-and-fail.json"
            )
            fixture = json.loads(victim.read_text())
            raw_artifact = next(
                artifact for artifact in fixture["replayInputs"]["rawArtifacts"]
                if artifact["ref"]
                == "evidence/run-synthetic-201/samples-collected.json"
            )
            status = raw_artifact["payload"]["minerStatus"]
            status["hashrateSamplesThs"] = [1] * 30
            status["boardAsicCounts"] = [0, 0, 0]

            spec = importlib.util.spec_from_file_location(
                "vf_wrong_report_source_case", VALIDATOR_PATH
            )
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.FIXTURES_DIR = tmp_fixtures
            module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
            module.SCHEMA_PATH = tmp_fixtures / "schema.json"
            raw_artifact["sha256"] = module.canonical_json_hash(
                raw_artifact["payload"]
            )
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            manifest = json.loads(module.MANIFEST_PATH.read_text())
            entry = next(
                item for item in manifest["fixtureInventory"]
                if item["name"] == fixture["name"]
            )
            entry["sourceHash"] = fixture["sourceHash"]
            module.MANIFEST_PATH.write_text(json.dumps(manifest, indent=2))
            errors, _ = module.validate_corpus()
            self.assertTrue(
                any(
                    "PASS report raw samples do not match" in error
                    for error in errors
                ),
                errors,
            )
            self.assertTrue(
                any(
                    "PASS report averageHashrate is not derived" in error
                    for error in errors
                ),
                errors,
            )


    def test_validator_rejects_overlapping_exclusive_leases(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = Path(tmp) / "fixtures"
            shutil.copytree(FIXTURES_DIR, tmp_fixtures)
            victim = tmp_fixtures / "s21" / "healthy-pass.json"
            fixture = json.loads(victim.read_text())
            events = {
                event["event"]: event["payload"]
                for event in fixture["replayInputs"]["events"]
            }
            for name in (
                "pool-miner-lease-acquired",
                "pool-slot-lease-acquired",
            ):
                events[name]["expiresAt"] = "+64s"
            events["pool-applied"]["minerLeaseExpiresAt"] = "+64s"
            events["pool-applied"]["slotLeaseExpiresAt"] = "+64s"

            spec = importlib.util.spec_from_file_location(
                "vf_overlapping_exclusive_lease_case", VALIDATOR_PATH
            )
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.FIXTURES_DIR = tmp_fixtures
            module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
            module.SCHEMA_PATH = tmp_fixtures / "schema.json"
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            manifest = json.loads(module.MANIFEST_PATH.read_text())
            entry = next(
                item for item in manifest["fixtureInventory"]
                if item["name"] == fixture["name"]
            )
            entry["sourceHash"] = fixture["sourceHash"]
            module.MANIFEST_PATH.write_text(json.dumps(manifest, indent=2))
            errors, _ = module.validate_corpus()
            self.assertTrue(
                any("overlaps active lease" in error for error in errors),
                errors,
            )

    def test_validator_requires_raw_evidence_for_vendor_codes(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = Path(tmp) / "fixtures"
            shutil.copytree(FIXTURES_DIR, tmp_fixtures)
            victim = tmp_fixtures / "s21" / "dead-chip.json"
            fixture = json.loads(victim.read_text())
            fixture["vendorCodes"].append("1005")

            spec = importlib.util.spec_from_file_location(
                "vf_unsubstantiated_vendor_code_case", VALIDATOR_PATH
            )
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.FIXTURES_DIR = tmp_fixtures
            module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
            module.SCHEMA_PATH = tmp_fixtures / "schema.json"
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            manifest = json.loads(module.MANIFEST_PATH.read_text())
            entry = next(
                item for item in manifest["fixtureInventory"]
                if item["name"] == fixture["name"]
            )
            entry["sourceHash"] = fixture["sourceHash"]
            module.MANIFEST_PATH.write_text(json.dumps(manifest, indent=2))
            errors, _ = module.validate_corpus()
            self.assertTrue(
                any(
                    "vendorCodes entry '1005' has no matching raw evidence"
                    in error
                    for error in errors
                ),
                errors,
            )


    def test_validator_canonicalizes_miner_overlap_resources(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = Path(tmp) / "fixtures"
            shutil.copytree(FIXTURES_DIR, tmp_fixtures)
            victim = tmp_fixtures / "s21" / "healthy-pass.json"
            fixture = json.loads(victim.read_text())
            events = {
                event["event"]: event["payload"]
                for event in fixture["replayInputs"]["events"]
            }
            events["pool-miner-lease-acquired"]["expiresAt"] = "+6s"
            events["pool-applied"]["minerLeaseExpiresAt"] = "+6s"
            settings = events["settings-miner-lease-acquired"]
            settings["leaseResourceId"] = settings[
                "expectedIdentityManifest"
            ]["controllerId"]

            spec = importlib.util.spec_from_file_location(
                "vf_canonical_miner_overlap_case", VALIDATOR_PATH
            )
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.FIXTURES_DIR = tmp_fixtures
            module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
            module.SCHEMA_PATH = tmp_fixtures / "schema.json"
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            manifest = json.loads(module.MANIFEST_PATH.read_text())
            entry = next(
                item for item in manifest["fixtureInventory"]
                if item["name"] == fixture["name"]
            )
            entry["sourceHash"] = fixture["sourceHash"]
            module.MANIFEST_PATH.write_text(json.dumps(manifest, indent=2))
            errors, _ = module.validate_corpus()
            self.assertTrue(
                any("overlaps active lease" in error for error in errors),
                errors,
            )

    def test_validator_derives_dead_chip_result_from_threshold(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = Path(tmp) / "fixtures"
            shutil.copytree(FIXTURES_DIR, tmp_fixtures)
            victim = tmp_fixtures / "s21" / "dead-chip.json"
            fixture = json.loads(victim.read_text())
            normalized = fixture["normalizedResults"]
            normalized["allowedMissingChipsPerChain"] = 1
            normalized["minimumPassingChipsPerChain"] = 107
            fixture["expectedResult"] = "PASS"
            normalized["result"] = "PASS"
            normalized["pass"] = True

            spec = importlib.util.spec_from_file_location(
                "vf_wrong_dead_chip_threshold_case", VALIDATOR_PATH
            )
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.FIXTURES_DIR = tmp_fixtures
            module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
            module.SCHEMA_PATH = tmp_fixtures / "schema.json"
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            manifest = json.loads(module.MANIFEST_PATH.read_text())
            entry = next(
                item for item in manifest["fixtureInventory"]
                if item["name"] == fixture["name"]
            )
            entry["sourceHash"] = fixture["sourceHash"]
            module.MANIFEST_PATH.write_text(json.dumps(manifest, indent=2))
            errors, _ = module.validate_corpus()
            self.assertTrue(
                any(
                    "dead-chip threshold does not support" in error
                    for error in errors
                ),
                errors,
            )

    def test_validator_binds_correction_events_to_snapshot(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = Path(tmp) / "fixtures"
            shutil.copytree(FIXTURES_DIR, tmp_fixtures)
            victim = (
                tmp_fixtures / "reporting" / "versioned-correction.json"
            )
            fixture = json.loads(victim.read_text())
            owner_event = next(
                event for event in fixture["replayInputs"]["events"]
                if event["event"] == "owner-correction"
            )
            owner_event["payload"]["owner"] = "synthetic-other-owner"

            spec = importlib.util.spec_from_file_location(
                "vf_wrong_correction_input_case", VALIDATOR_PATH
            )
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.FIXTURES_DIR = tmp_fixtures
            module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
            module.SCHEMA_PATH = tmp_fixtures / "schema.json"
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            manifest = json.loads(module.MANIFEST_PATH.read_text())
            entry = next(
                item for item in manifest["fixtureInventory"]
                if item["name"] == fixture["name"]
            )
            entry["sourceHash"] = fixture["sourceHash"]
            module.MANIFEST_PATH.write_text(json.dumps(manifest, indent=2))
            errors, _ = module.validate_corpus()
            self.assertTrue(
                any(
                    "corrected snapshot owner does not match" in error
                    for error in errors
                ),
                errors,
            )


    def test_validator_derives_terminal_fault_results(self):
        fixtures = (
            ("dead-fan-startup.json", "s21/dead-fan-startup"),
            ("dead-hashboard-startup.json", "s21/dead-hashboard-startup"),
            ("failed-asic-chain.json", "s21/failed-asic-chain"),
        )
        for filename, fixture_name in fixtures:
            with self.subTest(fixture=fixture_name):
                with tempfile.TemporaryDirectory() as tmp:
                    tmp_fixtures = Path(tmp) / "fixtures"
                    shutil.copytree(FIXTURES_DIR, tmp_fixtures)
                    victim = tmp_fixtures / "s21" / filename
                    fixture = json.loads(victim.read_text())
                    fixture["expectedResult"] = "PASS"
                    fixture["normalizedResults"]["result"] = "PASS"
                    fixture["normalizedResults"]["pass"] = True

                    spec = importlib.util.spec_from_file_location(
                        "vf_wrong_terminal_fault_result_case",
                        VALIDATOR_PATH,
                    )
                    module = importlib.util.module_from_spec(spec)
                    spec.loader.exec_module(module)
                    module.FIXTURES_DIR = tmp_fixtures
                    module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
                    module.SCHEMA_PATH = tmp_fixtures / "schema.json"
                    fixture["sourceHash"] = module.canonical_source_hash(
                        fixture
                    )
                    victim.write_text(json.dumps(fixture, indent=2))
                    errors = module.validate_fixture(victim)
                    self.assertTrue(
                        any(
                            "terminal raw hardware fault must produce FAIL"
                            in error
                            for error in errors
                        ),
                        errors,
                    )

    def test_validator_requires_fresh_stopped_state_timestamp(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = Path(tmp) / "fixtures"
            shutil.copytree(FIXTURES_DIR, tmp_fixtures)
            victim = tmp_fixtures / "s21" / "dead-fan-startup.json"
            fixture = json.loads(victim.read_text())
            stopped = next(
                event for event in fixture["replayInputs"]["events"]
                if event["event"] == "stopped-state-verified"
            )
            raw_ref = stopped["payload"]["rawObservationRefs"][0]
            raw_artifact = next(
                artifact for artifact in fixture["replayInputs"]["rawArtifacts"]
                if artifact["ref"] == raw_ref
            )
            raw_artifact["payload"]["observedAt"] = "+0s"

            spec = importlib.util.spec_from_file_location(
                "vf_stale_stopped_timestamp_case", VALIDATOR_PATH
            )
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.FIXTURES_DIR = tmp_fixtures
            module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
            module.SCHEMA_PATH = tmp_fixtures / "schema.json"
            raw_artifact["sha256"] = module.canonical_json_hash(
                raw_artifact["payload"]
            )
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any(
                    "stopped-state raw observedAt does not match" in error
                    for error in errors
                ),
                errors,
            )
            self.assertTrue(
                any(
                    "within 30 seconds after the pause command" in error
                    for error in errors
                ),
                errors,
            )

    def test_validator_rejects_unclassified_mutation_names(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = Path(tmp) / "fixtures"
            shutil.copytree(FIXTURES_DIR, tmp_fixtures)
            victim = tmp_fixtures / "s21" / "dead-fan-startup.json"
            fixture = json.loads(victim.read_text())
            mutation = next(
                event for event in fixture["replayInputs"]["events"]
                if event["event"] == "final-pause"
            )
            mutation["event"] = "final-pause-command"
            for field in (
                "expectedIdentityManifest",
                "minerLeaseId",
                "slotLeaseId",
                "leaseOwner",
                "leaseHeartbeatAt",
                "leaseLivenessVerified",
                "leaseState",
                "minerLeaseExpiresAt",
                "slotLeaseExpiresAt",
                "recoveryPolicy",
            ):
                mutation["payload"].pop(field, None)
            fixture["eventOrder"] = [
                event["event"] for event in fixture["replayInputs"]["events"]
            ]

            spec = importlib.util.spec_from_file_location(
                "vf_unclassified_mutation_case", VALIDATOR_PATH
            )
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.FIXTURES_DIR = tmp_fixtures
            module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
            module.SCHEMA_PATH = tmp_fixtures / "schema.json"
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any(
                    "unclassified mutation-like event 'final-pause-command'"
                    in error
                    for error in errors
                ),
                errors,
            )


    def test_validator_derives_all_raw_terminal_results(self):
        contracts = (
            ("firmware/stock-to-vnish-failure.json", "BLOCKED"),
            ("firmware/braiins-restore-failure.json", "BLOCKED"),
            (
                "control/pause-verification-failure.json",
                "SAFETY_ATTENTION_REQUIRED",
            ),
            ("printing/accepted-never-completes.json", "UNKNOWN"),
            ("printing/completed.json", "COMPLETED"),
            ("printing/manual-after-failure.json", "MANUALLY_PRINTED"),
        )
        for relative_path, derived_result in contracts:
            with self.subTest(fixture=relative_path):
                with tempfile.TemporaryDirectory() as tmp:
                    tmp_fixtures = Path(tmp) / "fixtures"
                    shutil.copytree(FIXTURES_DIR, tmp_fixtures)
                    victim = tmp_fixtures / relative_path
                    fixture = json.loads(victim.read_text())
                    fixture["expectedResult"] = "PASS"
                    fixture["normalizedResults"]["result"] = "PASS"
                    fixture["normalizedResults"]["pass"] = True

                    spec = importlib.util.spec_from_file_location(
                        "vf_wrong_terminal_result_case",
                        VALIDATOR_PATH,
                    )
                    module = importlib.util.module_from_spec(spec)
                    spec.loader.exec_module(module)
                    module.FIXTURES_DIR = tmp_fixtures
                    module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
                    module.SCHEMA_PATH = tmp_fixtures / "schema.json"
                    fixture["sourceHash"] = module.canonical_source_hash(
                        fixture
                    )
                    victim.write_text(json.dumps(fixture, indent=2))
                    errors = module.validate_fixture(victim)
                    self.assertTrue(
                        any(
                            derived_result in error
                            and (
                                "raw evidence must produce" in error
                                or "raw terminal state must produce" in error
                            )
                            for error in errors
                        ),
                        errors,
                    )

    def test_validator_requires_firmware_readback_timestamp(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = Path(tmp) / "fixtures"
            shutil.copytree(FIXTURES_DIR, tmp_fixtures)
            victim = (
                tmp_fixtures / "firmware" / "stock-to-vnish-success.json"
            )
            fixture = json.loads(victim.read_text())
            raw_artifact = next(
                artifact for artifact in fixture["replayInputs"]["rawArtifacts"]
                if artifact["ref"] == "raw-vnish-firmware-readback-001"
            )
            del raw_artifact["payload"]["observedAt"]

            spec = importlib.util.spec_from_file_location(
                "vf_missing_firmware_timestamp_case", VALIDATOR_PATH
            )
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.FIXTURES_DIR = tmp_fixtures
            module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
            module.SCHEMA_PATH = tmp_fixtures / "schema.json"
            raw_artifact["sha256"] = module.canonical_json_hash(
                raw_artifact["payload"]
            )
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any(
                    "firmware raw observation time does not match" in error
                    for error in errors
                ),
                errors,
            )

    def test_validator_detects_dead_chip_contract_by_shape(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = Path(tmp) / "fixtures"
            shutil.copytree(FIXTURES_DIR, tmp_fixtures)
            victim = tmp_fixtures / "s21" / "dead-chip.json"
            fixture = json.loads(victim.read_text())
            fixture["name"] = "s21/dead-chip-copy"
            fixture["expectedResult"] = "PASS"
            fixture["normalizedResults"]["result"] = "PASS"
            fixture["normalizedResults"]["pass"] = True

            spec = importlib.util.spec_from_file_location(
                "vf_renamed_dead_chip_case", VALIDATOR_PATH
            )
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.FIXTURES_DIR = tmp_fixtures
            module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
            module.SCHEMA_PATH = tmp_fixtures / "schema.json"
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any(
                    "dead-chip threshold does not support" in error
                    for error in errors
                ),
                errors,
            )


    def test_validator_rejects_success_suffixed_mutation_alias(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = Path(tmp) / "fixtures"
            shutil.copytree(FIXTURES_DIR, tmp_fixtures)
            victim = tmp_fixtures / "s21" / "dead-fan-startup.json"
            fixture = json.loads(victim.read_text())
            events = fixture["replayInputs"]["events"]
            pause_index = next(
                index for index, event in enumerate(events)
                if event["event"] == "final-pause"
            )
            events.insert(
                pause_index,
                {
                    "event": "firmware-install-success",
                    "payload": {
                        "installed": True,
                        "source": "synthetic-workflow",
                        "timestamp": "+12s",
                    },
                },
            )
            fixture["eventOrder"] = [
                event["event"] for event in fixture["replayInputs"]["events"]
            ]

            spec = importlib.util.spec_from_file_location(
                "vf_success_suffixed_mutation_case", VALIDATOR_PATH
            )
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.FIXTURES_DIR = tmp_fixtures
            module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
            module.SCHEMA_PATH = tmp_fixtures / "schema.json"
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any(
                    "unclassified mutation-like event "
                    "'firmware-install-success'" in error
                    for error in errors
                ),
                errors,
            )

    def test_validator_rejects_verified_suffixed_mutation_alias(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = Path(tmp) / "fixtures"
            shutil.copytree(FIXTURES_DIR, tmp_fixtures)
            victim = tmp_fixtures / "s21" / "dead-fan-startup.json"
            fixture = json.loads(victim.read_text())
            events = fixture["replayInputs"]["events"]
            pause_index = next(
                index for index, event in enumerate(events)
                if event["event"] == "final-pause"
            )
            events.insert(
                pause_index,
                {
                    "event": "firmware-install-verified",
                    "payload": {
                        "installed": True,
                        "source": "synthetic-workflow",
                        "timestamp": "+12s",
                    },
                },
            )
            fixture["eventOrder"] = [
                event["event"] for event in fixture["replayInputs"]["events"]
            ]

            spec = importlib.util.spec_from_file_location(
                "vf_verified_suffixed_mutation_case", VALIDATOR_PATH
            )
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.FIXTURES_DIR = tmp_fixtures
            module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
            module.SCHEMA_PATH = tmp_fixtures / "schema.json"
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any(
                    "unclassified mutation-like event "
                    "'firmware-install-verified'" in error
                    for error in errors
                ),
                errors,
            )

    def test_validator_detects_terminal_fault_contract_by_shape(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = Path(tmp) / "fixtures"
            shutil.copytree(FIXTURES_DIR, tmp_fixtures)
            victim = tmp_fixtures / "s21" / "dead-fan-startup.json"
            fixture = json.loads(victim.read_text())
            fixture["name"] = "s21/dead-fan-copy"
            fixture["expectedResult"] = "PASS"
            fixture["normalizedResults"]["result"] = "PASS"
            fixture["normalizedResults"]["pass"] = True

            spec = importlib.util.spec_from_file_location(
                "vf_renamed_terminal_fault_case", VALIDATOR_PATH
            )
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.FIXTURES_DIR = tmp_fixtures
            module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
            module.SCHEMA_PATH = tmp_fixtures / "schema.json"
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any(
                    "terminal raw hardware fault must produce FAIL" in error
                    for error in errors
                ),
                errors,
            )

    def test_validator_rejects_raw_adapter_version_mismatch(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = Path(tmp) / "fixtures"
            shutil.copytree(FIXTURES_DIR, tmp_fixtures)
            victim = tmp_fixtures / "s21" / "healthy-pass.json"
            fixture = json.loads(victim.read_text())
            raw_artifact = next(
                artifact
                for artifact in fixture["replayInputs"]["rawArtifacts"]
                if artifact["ref"] == "synthetic-observation-s21-1"
            )
            raw_artifact["payload"]["apiVersion"] = "unknown-v99"

            spec = importlib.util.spec_from_file_location(
                "vf_wrong_adapter_version_case", VALIDATOR_PATH
            )
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.FIXTURES_DIR = tmp_fixtures
            module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
            module.SCHEMA_PATH = tmp_fixtures / "schema.json"
            raw_artifact["sha256"] = module.canonical_json_hash(
                raw_artifact["payload"]
            )
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any(
                    "must use adapter version" in error
                    and "unknown-v99" in error
                    for error in errors
                ),
                errors,
            )

    def test_validator_requires_stopped_state_after_final_pause(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = Path(tmp) / "fixtures"
            shutil.copytree(FIXTURES_DIR, tmp_fixtures)
            victim = tmp_fixtures / "s21" / "healthy-pass.json"
            fixture = json.loads(victim.read_text())
            fixture["replayInputs"]["events"] = [
                event for event in fixture["replayInputs"]["events"]
                if event["event"] != "stopped-state-verified"
            ]
            fixture["replayInputs"]["rawArtifacts"] = [
                artifact
                for artifact in fixture["replayInputs"]["rawArtifacts"]
                if artifact["ref"] != "raw-final-stopped-state-001"
            ]
            fixture["eventOrder"] = [
                event["event"] for event in fixture["replayInputs"]["events"]
            ]

            spec = importlib.util.spec_from_file_location(
                "vf_missing_stopped_state_case", VALIDATOR_PATH
            )
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.FIXTURES_DIR = tmp_fixtures
            module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
            module.SCHEMA_PATH = tmp_fixtures / "schema.json"
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any(
                    "final-pause must be followed by fresh "
                    "stopped-state-verified" in error
                    for error in errors
                ),
                errors,
            )

    def test_validator_derives_healthy_result_from_evaluation(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = Path(tmp) / "fixtures"
            shutil.copytree(FIXTURES_DIR, tmp_fixtures)
            victim = tmp_fixtures / "s21" / "healthy-pass.json"
            fixture = json.loads(victim.read_text())
            fixture["expectedResult"] = "FAIL"
            fixture["normalizedResults"]["result"] = "FAIL"
            fixture["normalizedResults"]["pass"] = False

            spec = importlib.util.spec_from_file_location(
                "vf_wrong_healthy_result_case", VALIDATOR_PATH
            )
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.FIXTURES_DIR = tmp_fixtures
            module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
            module.SCHEMA_PATH = tmp_fixtures / "schema.json"
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any(
                    "raw-backed healthy evaluation must produce PASS" in error
                    for error in errors
                ),
                errors,
            )

    def test_validator_detects_failed_pause_contract_by_shape(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = Path(tmp) / "fixtures"
            shutil.copytree(FIXTURES_DIR, tmp_fixtures)
            victim = (
                tmp_fixtures / "control" / "pause-verification-failure.json"
            )
            fixture = json.loads(victim.read_text())
            fixture["name"] = "control/renamed-unsafe-pause"
            fixture["expectedResult"] = "PASS"
            fixture["normalizedResults"]["result"] = "PASS"
            fixture["normalizedResults"]["pass"] = True

            spec = importlib.util.spec_from_file_location(
                "vf_renamed_failed_pause_case", VALIDATOR_PATH
            )
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.FIXTURES_DIR = tmp_fixtures
            module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
            module.SCHEMA_PATH = tmp_fixtures / "schema.json"
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any(
                    "unsafe pause raw evidence must produce "
                    "SAFETY_ATTENTION_REQUIRED" in error
                    for error in errors
                ),
                errors,
            )

    def test_healthy_event_only_evaluation_fields_are_valid(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = Path(tmp) / "fixtures"
            shutil.copytree(FIXTURES_DIR, tmp_fixtures)
            victim = tmp_fixtures / "s21" / "healthy-pass.json"
            fixture = json.loads(victim.read_text())
            self.assertNotIn(
                "continuousHealthyMinutes", fixture["normalizedResults"]
            )

            spec = importlib.util.spec_from_file_location(
                "vf_event_only_healthy_metric_case", VALIDATOR_PATH
            )
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.FIXTURES_DIR = tmp_fixtures
            module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
            module.SCHEMA_PATH = tmp_fixtures / "schema.json"
            self.assertEqual(module.validate_fixture(victim), [])

    def test_validator_rejects_duplicate_singleton_events(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = Path(tmp) / "fixtures"
            shutil.copytree(FIXTURES_DIR, tmp_fixtures)
            victim = tmp_fixtures / "s21" / "healthy-pass.json"
            fixture = json.loads(victim.read_text())
            events = fixture["replayInputs"]["events"]
            readback_index = next(
                index for index, event in enumerate(events)
                if event["event"] == "firmware-readback"
            )
            duplicate = json.loads(json.dumps(events[readback_index]))
            duplicate["payload"]["observedFirmwareFamily"] = "stock"
            duplicate["payload"]["observedFirmwareVersion"] = (
                "stock-synthetic-conflict"
            )
            events.insert(readback_index, duplicate)
            fixture["eventOrder"] = [event["event"] for event in events]

            spec = importlib.util.spec_from_file_location(
                "vf_duplicate_event_case", VALIDATOR_PATH
            )
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.FIXTURES_DIR = tmp_fixtures
            module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
            module.SCHEMA_PATH = tmp_fixtures / "schema.json"
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any(
                    "duplicate singleton event names: firmware-readback"
                    in error
                    for error in errors
                ),
                errors,
            )

    def test_validator_dispatches_remaining_contracts_by_shape(self):
        cases = (
            (
                "firmware/stock-to-vnish-failure.json",
                "firmware/renamed-hashcore-failure",
                "PASS",
                True,
                "failed firmware raw evidence must produce BLOCKED",
            ),
            (
                "firmware/braiins-restore-failure.json",
                "firmware/renamed-braiins-failure",
                "PASS",
                True,
                "failed firmware raw evidence must produce BLOCKED",
            ),
            (
                "firmware/stock-to-vnish-success.json",
                "firmware/renamed-vnish-success",
                "FAIL",
                False,
                "firmware readback and final verification must produce PASS",
            ),
            (
                "firmware/braiins-to-stock-success.json",
                "firmware/renamed-stock-success",
                "FAIL",
                False,
                "firmware readback and final verification must produce PASS",
            ),
            (
                "printing/completed.json",
                "printing/renamed-completed",
                "FAIL",
                False,
                "print raw terminal state must produce COMPLETED",
            ),
            (
                "reporting/pass-and-fail.json",
                "reporting/renamed-pass-and-fail",
                "FAIL",
                False,
                "raw-backed report contracts must produce PASS",
            ),
            (
                "reporting/versioned-correction.json",
                "reporting/renamed-correction",
                "FAIL",
                False,
                "raw-backed correction contract must produce PASS",
            ),
        )
        for relative_path, name, result, passed, expected_error in cases:
            with self.subTest(fixture=relative_path):
                with tempfile.TemporaryDirectory() as tmp:
                    tmp_fixtures = Path(tmp) / "fixtures"
                    shutil.copytree(FIXTURES_DIR, tmp_fixtures)
                    victim = tmp_fixtures / relative_path
                    fixture = json.loads(victim.read_text())
                    fixture["name"] = name
                    fixture["expectedResult"] = result
                    fixture["normalizedResults"]["result"] = result
                    fixture["normalizedResults"]["pass"] = passed
                    success_flags = {
                        "firmware/stock-to-vnish-success.json":
                            "transitionSuccessful",
                        "firmware/braiins-to-stock-success.json":
                            "restorationSuccessful",
                    }
                    if relative_path in success_flags:
                        success_flag = success_flags[relative_path]
                        final = next(
                            event["payload"]
                            for event in fixture["replayInputs"]["events"]
                            if event["event"] == "final-verification"
                        )
                        final["result"] = "FAIL"
                        final[success_flag] = False
                        fixture["normalizedResults"][success_flag] = False
                    if relative_path == "reporting/pass-and-fail.json":
                        fixture["normalizedResults"]["passReportCovered"] = False
                        fixture["normalizedResults"]["failReportCovered"] = False
                        fixture["normalizedResults"]["reportDeterministic"] = False
                    if relative_path == "reporting/versioned-correction.json":
                        fixture["normalizedResults"]["correctionAttributed"] = False
                        fixture["normalizedResults"]["newImmutable"] = False
                        fixture["normalizedResults"]["originalLinked"] = False
                        fixture["normalizedResults"]["stickerRatingUpdated"] = False

                    spec = importlib.util.spec_from_file_location(
                        "vf_shape_dispatched_contract_case",
                        VALIDATOR_PATH,
                    )
                    module = importlib.util.module_from_spec(spec)
                    spec.loader.exec_module(module)
                    module.FIXTURES_DIR = tmp_fixtures
                    module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
                    module.SCHEMA_PATH = tmp_fixtures / "schema.json"
                    fixture["sourceHash"] = module.canonical_source_hash(
                        fixture
                    )
                    victim.write_text(json.dumps(fixture, indent=2))
                    errors = module.validate_fixture(victim)
                    self.assertTrue(
                        any(expected_error in error for error in errors),
                        errors,
                    )

    def test_validator_derives_identity_conflict_safety_result(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = Path(tmp) / "fixtures"
            shutil.copytree(FIXTURES_DIR, tmp_fixtures)
            victim = (
                tmp_fixtures
                / "firmware"
                / "post-reboot-identity-mismatch.json"
            )
            fixture = json.loads(victim.read_text())
            fixture["expectedResult"] = "PASS"
            fixture["normalizedResults"]["result"] = "PASS"
            fixture["normalizedResults"]["pass"] = True

            spec = importlib.util.spec_from_file_location(
                "vf_wrong_identity_conflict_result_case", VALIDATOR_PATH
            )
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.FIXTURES_DIR = tmp_fixtures
            module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
            module.SCHEMA_PATH = tmp_fixtures / "schema.json"
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any(
                    "identity-conflict replay evidence must produce "
                    "SAFETY_ATTENTION_REQUIRED" in error
                    for error in errors
                ),
                errors,
            )

    def test_validator_checks_healthy_resume_raw_readback(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = Path(tmp) / "fixtures"
            shutil.copytree(FIXTURES_DIR, tmp_fixtures)
            victim = tmp_fixtures / "s21" / "healthy-pass.json"
            fixture = json.loads(victim.read_text())
            raw_artifact = next(
                artifact
                for artifact in fixture["replayInputs"]["rawArtifacts"]
                if artifact["ref"] == "raw-resume-readback-setup-001"
            )
            raw_artifact["payload"]["identity"]["controllerId"] = (
                "synthetic-controller-conflict"
            )
            status = raw_artifact["payload"]["minerStatus"]
            status["hashrate_ths"] = 0
            status["power_w"] = 0
            status["temperature_c"] = 99
            status["isMining"] = False
            status["isPaused"] = True

            spec = importlib.util.spec_from_file_location(
                "vf_wrong_resume_readback_case", VALIDATOR_PATH
            )
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.FIXTURES_DIR = tmp_fixtures
            module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
            module.SCHEMA_PATH = tmp_fixtures / "schema.json"
            raw_artifact["sha256"] = module.canonical_json_hash(
                raw_artifact["payload"]
            )
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any(
                    "healthy resume raw readback does not match" in error
                    for error in errors
                ),
                errors,
            )

    def test_validator_rejects_completed_manual_processing_response(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = Path(tmp) / "fixtures"
            shutil.copytree(FIXTURES_DIR, tmp_fixtures)
            victim = (
                tmp_fixtures / "printing" / "manual-after-failure.json"
            )
            fixture = json.loads(victim.read_text())
            raw_artifact = next(
                artifact
                for artifact in fixture["replayInputs"]["rawArtifacts"]
                if artifact["ref"] == "raw-print-session-102"
            )
            raw_artifact["payload"]["responses"][1]["completed"] = True

            spec = importlib.util.spec_from_file_location(
                "vf_completed_manual_processing_case", VALIDATOR_PATH
            )
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.FIXTURES_DIR = tmp_fixtures
            module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
            module.SCHEMA_PATH = tmp_fixtures / "schema.json"
            raw_artifact["sha256"] = module.canonical_json_hash(
                raw_artifact["payload"]
            )
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any(
                    "manual-print processing response must remain incomplete"
                    in error
                    for error in errors
                ),
                errors,
            )

    def test_validator_requires_minute_cadence_for_healthy_duration(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = Path(tmp) / "fixtures"
            shutil.copytree(FIXTURES_DIR, tmp_fixtures)
            victim = tmp_fixtures / "s21" / "healthy-pass.json"
            fixture = json.loads(victim.read_text())
            samples_event = next(
                event
                for event in fixture["replayInputs"]["events"]
                if event["event"] == "mining-samples"
            )
            raw_by_ref = {
                artifact["ref"]: artifact
                for artifact in fixture["replayInputs"]["rawArtifacts"]
            }

            spec = importlib.util.spec_from_file_location(
                "vf_bunched_healthy_samples_case", VALIDATOR_PATH
            )
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.FIXTURES_DIR = tmp_fixtures
            module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
            module.SCHEMA_PATH = tmp_fixtures / "schema.json"
            for index, sample in enumerate(samples_event["payload"]["samples"]):
                timestamp = f"+{2077 + index}s"
                sample["t"] = timestamp
                artifact = raw_by_ref[sample["rawObservationRefs"][0]]
                artifact["payload"]["observedAt"] = timestamp
                artifact["sha256"] = module.canonical_json_hash(
                    artifact["payload"]
                )

            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any(
                    "healthy mining samples must cover every minute" in error
                    and "60-second cadence" in error
                    for error in errors
                ),
                errors,
            )

    def test_validator_cross_checks_failed_firmware_diagnostics(self):
        cases = (
            (
                "stock-to-vnish-failure.json",
                {
                    "failureReason": "arbitrary",
                    "recoveryEvidenceAvailable": False,
                    "retryable": False,
                },
                "HashCore",
            ),
            (
                "braiins-restore-failure.json",
                {
                    "failureReason": "arbitrary",
                    "postOperationFirmwareMismatch": False,
                    "recoveryEvidenceSaved": False,
                },
                "Braiins",
            ),
        )
        for filename, updates, mode in cases:
            with self.subTest(fixture=filename):
                with tempfile.TemporaryDirectory() as tmp:
                    tmp_fixtures = Path(tmp) / "fixtures"
                    shutil.copytree(FIXTURES_DIR, tmp_fixtures)
                    victim = tmp_fixtures / "firmware" / filename
                    fixture = json.loads(victim.read_text())
                    fixture["normalizedResults"].update(updates)

                    spec = importlib.util.spec_from_file_location(
                        "vf_failed_firmware_diagnostics_case",
                        VALIDATOR_PATH,
                    )
                    module = importlib.util.module_from_spec(spec)
                    spec.loader.exec_module(module)
                    module.FIXTURES_DIR = tmp_fixtures
                    module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
                    module.SCHEMA_PATH = tmp_fixtures / "schema.json"
                    fixture["sourceHash"] = module.canonical_source_hash(
                        fixture
                    )
                    victim.write_text(json.dumps(fixture, indent=2))
                    errors = module.validate_fixture(victim)
                    for field in updates:
                        self.assertTrue(
                            any(
                                f"normalized failed {mode} diagnostic"
                                in error
                                and repr(field) in error
                                for error in errors
                            ),
                            errors,
                        )

    def test_validator_requires_pinned_successful_firmware_tools(self):
        cases = (
            (
                "stock-to-vnish-success.json",
                {
                    "pinned-hashcore-version": {
                        "pinned": False,
                        "toolVersion": "arbitrary",
                    },
                    "artifact-hash-verified": {
                        "verified": False,
                        "artifactHash": "sha256:" + "f" * 64,
                    },
                },
                (
                    "successful HashCore workflow requires pinned tool metadata",
                    "approved verified artifact hash",
                ),
            ),
            (
                "braiins-to-stock-success.json",
                {
                    "pinned-tool-metadata": {
                        "pinned": False,
                        "toolVersion": "arbitrary",
                    },
                },
                (
                    "successful Braiins workflow requires pinned tool metadata",
                ),
            ),
        )
        for filename, updates, diagnostics in cases:
            with self.subTest(fixture=filename):
                with tempfile.TemporaryDirectory() as tmp:
                    tmp_fixtures = Path(tmp) / "fixtures"
                    shutil.copytree(FIXTURES_DIR, tmp_fixtures)
                    victim = tmp_fixtures / "firmware" / filename
                    fixture = json.loads(victim.read_text())
                    events = {
                        event["event"]: event["payload"]
                        for event in fixture["replayInputs"]["events"]
                    }
                    for event_name, fields in updates.items():
                        events[event_name].update(fields)

                    spec = importlib.util.spec_from_file_location(
                        "vf_unpinned_success_tool_case", VALIDATOR_PATH
                    )
                    module = importlib.util.module_from_spec(spec)
                    spec.loader.exec_module(module)
                    module.FIXTURES_DIR = tmp_fixtures
                    module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
                    module.SCHEMA_PATH = tmp_fixtures / "schema.json"
                    fixture["sourceHash"] = module.canonical_source_hash(
                        fixture
                    )
                    victim.write_text(json.dumps(fixture, indent=2))
                    errors = module.validate_fixture(victim)
                    for diagnostic in diagnostics:
                        self.assertTrue(
                            any(
                                diagnostic in error
                                for error in errors
                            ),
                            errors,
                        )

    def test_validator_requires_successful_hashcore_tool_outcome(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = Path(tmp) / "fixtures"
            shutil.copytree(FIXTURES_DIR, tmp_fixtures)
            victim = (
                tmp_fixtures / "firmware" / "stock-to-vnish-success.json"
            )
            fixture = json.loads(victim.read_text())
            events = {
                event["event"]: event["payload"]
                for event in fixture["replayInputs"]["events"]
            }
            execution = events["command-plan-executed"]
            execution["commandExitCode"] = 1
            execution["allStepsRecorded"] = False
            execution["planSteps"] = 0
            execution["passed"] = False
            result = events["exit-state-recorded"]
            result["commandExitCode"] = 1
            result["state"] = "failed"
            raw_artifact = next(
                artifact
                for artifact in fixture["replayInputs"]["rawArtifacts"]
                if artifact["ref"] == "raw-hashcore-success-output-001"
            )
            raw_result = raw_artifact["payload"]["commandResult"]
            raw_result["exitCode"] = 1
            raw_result["allStepsRecorded"] = False
            raw_result["planSteps"] = 0
            raw_result["state"] = "failed"

            spec = importlib.util.spec_from_file_location(
                "vf_failed_success_tool_case", VALIDATOR_PATH
            )
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.FIXTURES_DIR = tmp_fixtures
            module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
            module.SCHEMA_PATH = tmp_fixtures / "schema.json"
            raw_artifact["sha256"] = module.canonical_json_hash(
                raw_artifact["payload"]
            )
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any(
                    "successful HashCore evidence must record a zero-exit "
                    "completed execution with all steps" in error
                    for error in errors
                ),
                errors,
            )

    def test_validator_requires_nonempty_correction_attribution(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = Path(tmp) / "fixtures"
            shutil.copytree(FIXTURES_DIR, tmp_fixtures)
            victim = (
                tmp_fixtures / "reporting" / "versioned-correction.json"
            )
            fixture = json.loads(victim.read_text())
            events = {
                event["event"]: event["payload"]
                for event in fixture["replayInputs"]["events"]
            }
            attribution = events["correction-attributed"]
            attribution["attributedTo"] = ""
            attribution["reason"] = ""
            corrected_event = events["new-immutable-report-generated"]
            corrected = corrected_event["reportSnapshot"]
            corrected["correctionAttributedTo"] = ""
            corrected["correctionReason"] = ""
            corrected_ref = corrected_event["rawObservationRefs"][0]
            raw_artifact = next(
                artifact
                for artifact in fixture["replayInputs"]["rawArtifacts"]
                if artifact["ref"] == corrected_ref
            )
            raw_report = raw_artifact["payload"]["report"]
            raw_report["correctionAttributedTo"] = ""
            raw_report["correctionReason"] = ""

            spec = importlib.util.spec_from_file_location(
                "vf_empty_correction_attribution_case",
                VALIDATOR_PATH,
            )
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.FIXTURES_DIR = tmp_fixtures
            module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
            module.SCHEMA_PATH = tmp_fixtures / "schema.json"
            raw_artifact["sha256"] = module.canonical_json_hash(
                raw_artifact["payload"]
            )
            fixture["normalizedResults"]["correctedSnapshotHash"] = (
                module.canonical_json_hash(corrected)
            )
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any(
                    "correction attribution requires non-empty" in error
                    for error in errors
                ),
                errors,
            )

    def test_validator_rejects_remaining_partial_workflows(self):
        cases = (
            (
                ("firmware", "stock-to-vnish-failure.json"),
                "failure-output",
                "PASS",
                True,
                "incomplete failed HashCore firmware contract",
            ),
            (
                ("firmware", "braiins-restore-failure.json"),
                "unsupported-version",
                "PASS",
                True,
                "incomplete failed Braiins firmware contract",
            ),
            (
                ("control", "already-paused.json"),
                "mining-evidence",
                "FAIL",
                False,
                "incomplete successful resume-control contract",
            ),
            (
                ("control", "resume-remains-paused.json"),
                "no-rise-in-power",
                "PASS",
                True,
                "incomplete blocked resume-control contract",
            ),
            (
                ("reporting", "pass-and-fail.json"),
                "pass-report-rendered",
                "PASS",
                True,
                "incomplete pass/fail report contract",
            ),
            (
                ("reporting", "pass-and-fail.json"),
                "fail-report-rendered",
                "PASS",
                True,
                "incomplete pass/fail report contract",
            ),
            (
                ("s21", "dead-fan-startup.json"),
                "vendor-message",
                "PASS",
                True,
                "incomplete startup fan fault contract",
            ),
            (
                ("s21", "dead-hashboard-startup.json"),
                "missing-board-identified",
                "PASS",
                True,
                "incomplete startup board fault contract",
            ),
            (
                ("s21", "failed-asic-chain.json"),
                "chain-failure-detected",
                "PASS",
                True,
                "incomplete startup chain fault contract",
            ),
            (
                ("s21", "dead-chip.json"),
                "chip-count-readback",
                "PASS",
                True,
                "incomplete chip-count contract",
            ),
        )
        for (
            path_parts,
            removed_event,
            authored_result,
            authored_pass,
            diagnostic,
        ) in cases:
            with self.subTest(
                fixture="/".join(path_parts),
                removed_event=removed_event,
            ):
                with tempfile.TemporaryDirectory() as tmp:
                    tmp_fixtures = Path(tmp) / "fixtures"
                    shutil.copytree(FIXTURES_DIR, tmp_fixtures)
                    victim = tmp_fixtures.joinpath(*path_parts)
                    fixture = json.loads(victim.read_text())
                    fixture["replayInputs"]["events"] = [
                        event
                        for event in fixture["replayInputs"]["events"]
                        if event["event"] != removed_event
                    ]
                    fixture["eventOrder"] = [
                        event["event"]
                        for event in fixture["replayInputs"]["events"]
                    ]
                    fixture["expectedResult"] = authored_result
                    fixture["normalizedResults"]["result"] = authored_result
                    fixture["normalizedResults"]["pass"] = authored_pass

                    spec = importlib.util.spec_from_file_location(
                        "vf_remaining_partial_workflow_case",
                        VALIDATOR_PATH,
                    )
                    module = importlib.util.module_from_spec(spec)
                    spec.loader.exec_module(module)
                    module.FIXTURES_DIR = tmp_fixtures
                    module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
                    module.SCHEMA_PATH = tmp_fixtures / "schema.json"
                    fixture["sourceHash"] = module.canonical_source_hash(
                        fixture
                    )
                    victim.write_text(json.dumps(fixture, indent=2))
                    errors = module.validate_fixture(victim)
                    self.assertTrue(
                        any(
                            diagnostic in error and removed_event in error
                            for error in errors
                        ),
                        errors,
                    )

    def test_validator_rejects_incomplete_distinctive_workflows(self):
        cases = (
            (
                ("control", "pause-verification-failure.json"),
                "loss-of-reachability",
                "incomplete failed-pause contract",
            ),
            (
                ("firmware", "post-reboot-identity-mismatch.json"),
                "safety-attention-required",
                "incomplete identity-conflict contract",
            ),
            (
                ("firmware", "stock-to-vnish-success.json"),
                "exit-state-recorded",
                "incomplete successful HashCore tool contract",
            ),
            (
                ("reporting", "versioned-correction.json"),
                "correction-attributed",
                "incomplete versioned-correction contract",
            ),
        )
        for path_parts, removed_event, diagnostic in cases:
            with self.subTest(fixture="/".join(path_parts)):
                with tempfile.TemporaryDirectory() as tmp:
                    tmp_fixtures = Path(tmp) / "fixtures"
                    shutil.copytree(FIXTURES_DIR, tmp_fixtures)
                    victim = tmp_fixtures.joinpath(*path_parts)
                    fixture = json.loads(victim.read_text())
                    fixture["replayInputs"]["events"] = [
                        event
                        for event in fixture["replayInputs"]["events"]
                        if event["event"] != removed_event
                    ]
                    fixture["eventOrder"] = [
                        event["event"]
                        for event in fixture["replayInputs"]["events"]
                    ]
                    fixture["expectedResult"] = "PASS"
                    fixture["normalizedResults"]["result"] = "PASS"
                    fixture["normalizedResults"]["pass"] = True

                    spec = importlib.util.spec_from_file_location(
                        "vf_incomplete_distinctive_workflow_case",
                        VALIDATOR_PATH,
                    )
                    module = importlib.util.module_from_spec(spec)
                    spec.loader.exec_module(module)
                    module.FIXTURES_DIR = tmp_fixtures
                    module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
                    module.SCHEMA_PATH = tmp_fixtures / "schema.json"
                    fixture["sourceHash"] = module.canonical_source_hash(
                        fixture
                    )
                    victim.write_text(json.dumps(fixture, indent=2))
                    errors = module.validate_fixture(victim)
                    self.assertTrue(
                        any(
                            diagnostic in error and removed_event in error
                            for error in errors
                        ),
                        errors,
                    )

    def test_validator_rejects_missing_healthy_mining_samples(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = Path(tmp) / "fixtures"
            shutil.copytree(FIXTURES_DIR, tmp_fixtures)
            victim = tmp_fixtures / "s21" / "healthy-pass.json"
            fixture = json.loads(victim.read_text())
            mining = next(
                event
                for event in fixture["replayInputs"]["events"]
                if event["event"] == "mining-samples"
            )
            removed_refs = {
                ref
                for sample in mining["payload"]["samples"]
                for ref in sample["rawObservationRefs"]
            }
            fixture["replayInputs"]["events"] = [
                event
                for event in fixture["replayInputs"]["events"]
                if event["event"] != "mining-samples"
            ]
            fixture["replayInputs"]["rawArtifacts"] = [
                artifact
                for artifact in fixture["replayInputs"]["rawArtifacts"]
                if artifact["ref"] not in removed_refs
            ]
            fixture["eventOrder"] = [
                event["event"] for event in fixture["replayInputs"]["events"]
            ]

            spec = importlib.util.spec_from_file_location(
                "vf_missing_healthy_samples_case", VALIDATOR_PATH
            )
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.FIXTURES_DIR = tmp_fixtures
            module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
            module.SCHEMA_PATH = tmp_fixtures / "schema.json"
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any(
                    "incomplete healthy evaluation contract" in error
                    and "mining-samples" in error
                    for error in errors
                ),
                errors,
            )

    def test_validator_rejects_mutation_target_count_mismatch(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = Path(tmp) / "fixtures"
            shutil.copytree(FIXTURES_DIR, tmp_fixtures)
            victim = tmp_fixtures / "control" / "already-paused.json"
            fixture = json.loads(victim.read_text())
            resume = next(
                event
                for event in fixture["replayInputs"]["events"]
                if event["event"] == "resume-command"
            )
            resume["payload"]["targetCount"] = 8

            spec = importlib.util.spec_from_file_location(
                "vf_mutation_target_count_case", VALIDATOR_PATH
            )
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.FIXTURES_DIR = tmp_fixtures
            module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
            module.SCHEMA_PATH = tmp_fixtures / "schema.json"
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any(
                    "targetCount must equal one and match its preflight"
                    in error
                    for error in errors
                ),
                errors,
            )

    def test_validator_cross_checks_normalized_startup_fault_diagnostics(self):
        cases = (
            (
                "dead-fan-startup.json",
                "fan",
                {
                    "failureReason": "arbitrary",
                    "fanCode": "9999",
                },
            ),
            (
                "dead-hashboard-startup.json",
                "board",
                {
                    "expectedBoardCount": 99,
                    "failureReason": "arbitrary",
                    "missingBoard": False,
                    "reportedBoardCount": 99,
                },
            ),
            (
                "failed-asic-chain.json",
                "chain",
                {
                    "expectedChainCount": 99,
                    "failedChain": 99,
                    "failureReason": "arbitrary",
                    "reportedChainCount": 99,
                },
            ),
        )
        for filename, mode, updates in cases:
            with self.subTest(fixture=filename):
                with tempfile.TemporaryDirectory() as tmp:
                    tmp_fixtures = Path(tmp) / "fixtures"
                    shutil.copytree(FIXTURES_DIR, tmp_fixtures)
                    victim = tmp_fixtures / "s21" / filename
                    fixture = json.loads(victim.read_text())
                    fixture["normalizedResults"].update(updates)

                    spec = importlib.util.spec_from_file_location(
                        "vf_startup_fault_diagnostics_case", VALIDATOR_PATH
                    )
                    module = importlib.util.module_from_spec(spec)
                    spec.loader.exec_module(module)
                    module.FIXTURES_DIR = tmp_fixtures
                    module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
                    module.SCHEMA_PATH = tmp_fixtures / "schema.json"
                    fixture["sourceHash"] = module.canonical_source_hash(
                        fixture
                    )
                    victim.write_text(json.dumps(fixture, indent=2))
                    errors = module.validate_fixture(victim)
                    for field in updates:
                        self.assertTrue(
                            any(
                                f"normalized startup {mode} diagnostic"
                                in error
                                and repr(field) in error
                                for error in errors
                            ),
                            errors,
                        )

    def test_validator_cross_checks_board_detection_projection(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = Path(tmp) / "fixtures"
            shutil.copytree(FIXTURES_DIR, tmp_fixtures)
            victim = tmp_fixtures / "s21" / "dead-hashboard-startup.json"
            fixture = json.loads(victim.read_text())
            detection = next(
                event
                for event in fixture["replayInputs"]["events"]
                if event["event"] == "board-detection"
            )
            detection["payload"].update(
                {
                    "boardCount": 99,
                    "detectedBoards": [99],
                    "expectedBoardCount": 99,
                    "missingBoard": False,
                }
            )

            spec = importlib.util.spec_from_file_location(
                "vf_board_detection_projection_case", VALIDATOR_PATH
            )
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.FIXTURES_DIR = tmp_fixtures
            module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
            module.SCHEMA_PATH = tmp_fixtures / "schema.json"
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any(
                    "board-detection does not match the raw board-status projection"
                    in error
                    for error in errors
                ),
                errors,
            )

    def test_validator_requires_report_sample_cadence(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = Path(tmp) / "fixtures"
            shutil.copytree(FIXTURES_DIR, tmp_fixtures)
            victim = tmp_fixtures / "reporting" / "pass-and-fail.json"
            fixture = json.loads(victim.read_text())
            samples = next(
                event["payload"]["samples"]
                for event in fixture["replayInputs"]["events"]
                if event["event"] == "samples-collected"
            )
            for index, sample in enumerate(samples):
                sample["t"] = f"+{2076 + index}s"

            spec = importlib.util.spec_from_file_location(
                "vf_report_sample_cadence_case", VALIDATOR_PATH
            )
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.FIXTURES_DIR = tmp_fixtures
            module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
            module.SCHEMA_PATH = tmp_fixtures / "schema.json"
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any(
                    "PASS report samples must contain 30 one-minute observations"
                    in error
                    for error in errors
                ),
                errors,
            )

    def test_validator_derives_blocked_resume_telemetry_predicates(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = Path(tmp) / "fixtures"
            shutil.copytree(FIXTURES_DIR, tmp_fixtures)
            victim = (
                tmp_fixtures / "control" / "resume-remains-paused.json"
            )
            fixture = json.loads(victim.read_text())
            raw_artifact = next(
                artifact
                for artifact in fixture["replayInputs"]["rawArtifacts"]
                if artifact["ref"] == "raw-control-session-003"
            )
            telemetry = next(
                response["body"]
                for response in raw_artifact["payload"]["responses"]
                if response["event"] == "no-rise-telemetry"
            )
            telemetry["hashrate"] = "100 TH/s"
            telemetry["power"] = "3000 W"
            events = {
                event["event"]: event["payload"]
                for event in fixture["replayInputs"]["events"]
            }
            events["no-rise-in-hashrate"]["postResumeHashrate"] = "100 TH/s"
            events["no-rise-in-power"]["postResumePower"] = "3000 W"

            spec = importlib.util.spec_from_file_location(
                "vf_blocked_resume_telemetry_case", VALIDATOR_PATH
            )
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.FIXTURES_DIR = tmp_fixtures
            module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
            module.SCHEMA_PATH = tmp_fixtures / "schema.json"
            raw_artifact["sha256"] = module.canonical_json_hash(
                raw_artifact["payload"]
            )
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any(
                    "blocked resume raw state does not support" in error
                    for error in errors
                ),
                errors,
            )

    def test_validator_derives_failed_pause_telemetry_flags(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = Path(tmp) / "fixtures"
            shutil.copytree(FIXTURES_DIR, tmp_fixtures)
            victim = (
                tmp_fixtures / "control" / "pause-verification-failure.json"
            )
            fixture = json.loads(victim.read_text())
            raw_artifact = next(
                artifact
                for artifact in fixture["replayInputs"]["rawArtifacts"]
                if artifact["ref"] == "raw-control-session-002"
            )
            telemetry = next(
                response["body"]
                for response in raw_artifact["payload"]["responses"]
                if response["event"] == "non-zero-telemetry"
            )
            telemetry["hashrate"] = "0 TH/s"
            telemetry["power"] = "0 W"
            events = {
                event["event"]: event["payload"]
                for event in fixture["replayInputs"]["events"]
            }
            events["non-zero-hashrate"]["postPauseHashrate"] = "0 TH/s"
            events["non-zero-power"]["postPausePower"] = "0 W"

            spec = importlib.util.spec_from_file_location(
                "vf_failed_pause_telemetry_case", VALIDATOR_PATH
            )
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.FIXTURES_DIR = tmp_fixtures
            module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
            module.SCHEMA_PATH = tmp_fixtures / "schema.json"
            raw_artifact["sha256"] = module.canonical_json_hash(
                raw_artifact["payload"]
            )
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any(
                    "failed-pause safety flags must be derived from raw telemetry"
                    in error
                    for error in errors
                ),
                errors,
            )

    def test_validator_derives_manual_print_history_and_terminal_state(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = Path(tmp) / "fixtures"
            shutil.copytree(FIXTURES_DIR, tmp_fixtures)
            victim = (
                tmp_fixtures / "printing" / "manual-after-failure.json"
            )
            fixture = json.loads(victim.read_text())
            events = {
                event["event"]: event["payload"]
                for event in fixture["replayInputs"]["events"]
            }
            history = events["failed-automated-attempt-recorded"]
            history["attemptStatus"] = "succeeded"
            history["automatedHistoryPreserved"] = False
            history["historyPreserved"] = False
            terminal = events["MANUALLY_PRINTED"]
            terminal["automatedHistoryPreserved"] = False
            terminal["result"] = "COMPLETED"
            terminal["pass"] = True
            fixture["normalizedResults"][
                "automatedHistoryPreserved"
            ] = False

            spec = importlib.util.spec_from_file_location(
                "vf_manual_print_history_case", VALIDATOR_PATH
            )
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.FIXTURES_DIR = tmp_fixtures
            module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
            module.SCHEMA_PATH = tmp_fixtures / "schema.json"
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any(
                    "MANUALLY_PRINTED history and terminal events must preserve"
                    in error
                    for error in errors
                ),
                errors,
            )

    def test_validator_derives_all_timeout_print_state_flags(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = Path(tmp) / "fixtures"
            shutil.copytree(FIXTURES_DIR, tmp_fixtures)
            victim = (
                tmp_fixtures
                / "printing"
                / "accepted-never-completes.json"
            )
            fixture = json.loads(victim.read_text())
            fixture["normalizedResults"]["jobAccepted"] = False
            fixture["normalizedResults"]["jobNeverCompleted"] = False
            fixture["normalizedResults"]["timeoutAfterAccept"] = False

            spec = importlib.util.spec_from_file_location(
                "vf_timeout_state_flags_case", VALIDATOR_PATH
            )
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.FIXTURES_DIR = tmp_fixtures
            module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
            module.SCHEMA_PATH = tmp_fixtures / "schema.json"
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any(
                    "timeout print state flags must be derived" in error
                    and "accepted-processing-timeout" in error
                    for error in errors
                ),
                errors,
            )

    def test_validator_derives_completed_external_job_id_capture(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = Path(tmp) / "fixtures"
            shutil.copytree(FIXTURES_DIR, tmp_fixtures)
            victim = tmp_fixtures / "printing" / "completed.json"
            fixture = json.loads(victim.read_text())
            accepted = next(
                event["payload"]
                for event in fixture["replayInputs"]["events"]
                if event["event"] == "job-accepted"
            )
            accepted["externalJobIdCaptured"] = False
            fixture["normalizedResults"]["externalJobIdCaptured"] = False

            spec = importlib.util.spec_from_file_location(
                "vf_completed_job_id_capture_case", VALIDATOR_PATH
            )
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.FIXTURES_DIR = tmp_fixtures
            module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
            module.SCHEMA_PATH = tmp_fixtures / "schema.json"
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any(
                    "completed print external job ID capture flags"
                    in error
                    and "raw accepted response" in error
                    for error in errors
                ),
                errors,
            )

    def test_validator_requires_timeout_duplicate_guard_state(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = Path(tmp) / "fixtures"
            shutil.copytree(FIXTURES_DIR, tmp_fixtures)
            victim = (
                tmp_fixtures
                / "printing"
                / "accepted-never-completes.json"
            )
            fixture = json.loads(victim.read_text())
            duplicate_guard = next(
                event["payload"]
                for event in fixture["replayInputs"]["events"]
                if event["event"] == "duplicate-submission-prevented"
            )
            duplicate_guard["duplicatePrevented"] = False
            duplicate_guard["duplicateSubmissionPrevented"] = False
            duplicate_guard["sameExternalJobId"] = False
            fixture["normalizedResults"][
                "duplicateSubmissionPrevented"
            ] = False

            spec = importlib.util.spec_from_file_location(
                "vf_timeout_duplicate_guard_case", VALIDATOR_PATH
            )
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.FIXTURES_DIR = tmp_fixtures
            module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
            module.SCHEMA_PATH = tmp_fixtures / "schema.json"
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any(
                    "timeout print must preserve the persisted "
                    "duplicate-submission guard" in error
                    for error in errors
                ),
                errors,
            )

    def test_validator_rejects_incomplete_print_workflow_shapes(self):
        cases = (
            ("completed.json", "completion-polled", "completed"),
            ("completed.json", "job-completed", "completed"),
            ("accepted-never-completes.json", "bounded-timeout", "timeout"),
            (
                "accepted-never-completes.json",
                "duplicate-submission-prevented",
                "timeout",
            ),
            (
                "manual-after-failure.json",
                "manual-confirmation-attributed",
                "manual",
            ),
        )
        for filename, removed_event, mode in cases:
            with self.subTest(fixture=filename):
                with tempfile.TemporaryDirectory() as tmp:
                    tmp_fixtures = Path(tmp) / "fixtures"
                    shutil.copytree(FIXTURES_DIR, tmp_fixtures)
                    victim = tmp_fixtures / "printing" / filename
                    fixture = json.loads(victim.read_text())
                    fixture["replayInputs"]["events"] = [
                        event
                        for event in fixture["replayInputs"]["events"]
                        if event["event"] != removed_event
                    ]
                    fixture["eventOrder"] = [
                        event["event"]
                        for event in fixture["replayInputs"]["events"]
                    ]

                    spec = importlib.util.spec_from_file_location(
                        "vf_incomplete_print_shape_case", VALIDATOR_PATH
                    )
                    module = importlib.util.module_from_spec(spec)
                    spec.loader.exec_module(module)
                    module.FIXTURES_DIR = tmp_fixtures
                    module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
                    module.SCHEMA_PATH = tmp_fixtures / "schema.json"
                    fixture["sourceHash"] = module.canonical_source_hash(
                        fixture
                    )
                    victim.write_text(json.dumps(fixture, indent=2))
                    errors = module.validate_fixture(victim)
                    self.assertTrue(
                        any(
                            f"incomplete print workflow for {mode}" in error
                            and removed_event in error
                            for error in errors
                        ),
                        errors,
                    )

    def test_validator_requires_attributed_manual_confirmation(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = Path(tmp) / "fixtures"
            shutil.copytree(FIXTURES_DIR, tmp_fixtures)
            victim = (
                tmp_fixtures / "printing" / "manual-after-failure.json"
            )
            fixture = json.loads(victim.read_text())
            confirmation = next(
                event["payload"]
                for event in fixture["replayInputs"]["events"]
                if event["event"] == "manual-confirmation-attributed"
            )
            confirmation["manualConfirmation"] = False
            confirmation["manualPrintAttributed"] = False
            confirmation["attributedTo"] = ""

            spec = importlib.util.spec_from_file_location(
                "vf_missing_manual_confirmation_case", VALIDATOR_PATH
            )
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.FIXTURES_DIR = tmp_fixtures
            module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
            module.SCHEMA_PATH = tmp_fixtures / "schema.json"
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any(
                    "MANUALLY_PRINTED requires an attributed "
                    "manual confirmation" in error
                    for error in errors
                ),
                errors,
            )


class TestReportOracle(unittest.TestCase):
    def test_versioned_correction_preserves_both_report_snapshots(self):
        fixture = json.loads(
            (FIXTURES_DIR / "reporting" / "versioned-correction.json").read_text()
        )
        events = {
            event["event"]: event["payload"]
            for event in fixture["replayInputs"]["events"]
        }
        original_event = events["original-report-generated"]
        corrected_event = events["new-immutable-report-generated"]
        link = events["original-linked-superseded"]
        original = original_event["reportSnapshot"]
        corrected = corrected_event["reportSnapshot"]
        self.assertIs(original["immutable"], True)
        self.assertIs(corrected["immutable"], True)
        self.assertEqual(original["runId"], corrected["runId"])
        self.assertEqual(corrected["version"], original["version"] + 1)
        self.assertNotEqual(original["content"], corrected["content"])
        self.assertEqual(original["owner"], "")
        self.assertEqual(corrected["owner"], "synthetic-owner")
        self.assertEqual(original["stickerRating"], "")
        self.assertEqual(
            corrected["stickerRating"], "195 TH/s (amended, synthetic)"
        )
        self.assertEqual(corrected["supersedesReportId"], original["reportId"])
        self.assertEqual(link["supersededReportId"], original["reportId"])
        self.assertEqual(link["newReportId"], corrected["reportId"])
        self.assertEqual(
            link["rawEvidenceRefs"],
            original_event["rawObservationRefs"]
            + corrected_event["rawObservationRefs"],
        )

        raw_by_ref = {
            artifact["ref"]: artifact
            for artifact in fixture["replayInputs"]["rawArtifacts"]
        }
        validator = load_validator()
        for event, snapshot in (
            (original_event, original),
            (corrected_event, corrected),
        ):
            self.assertEqual(event["parserVersion"], validator.PINNED_PARSER_VERSION)
            artifact = raw_by_ref[event["rawObservationRefs"][0]]
            self.assertEqual(artifact["payload"]["report"], snapshot)
            self.assertEqual(
                artifact["sha256"],
                validator.canonical_json_hash(artifact["payload"]),
            )
        normalized = fixture["normalizedResults"]
        self.assertEqual(
            normalized["originalSnapshotHash"],
            validator.canonical_json_hash(original),
        )
        self.assertEqual(
            normalized["correctedSnapshotHash"],
            validator.canonical_json_hash(corrected),
        )
        self.assertIs(normalized["contentChanged"], True)

    def test_pass_and_fail_reports_carry_expected_contents(self):
        """The reporting/pass-and-fail oracle must contain deterministic
        expected report contents (text/PDF), normalized faults, and raw
        evidence references, so a renderer dropping fields or producing
        wrong content cannot satisfy the fixture."""
        fixture = json.loads((FIXTURES_DIR / "reporting" / "pass-and-fail.json").read_text())
        events = {e["event"]: e for e in fixture["replayInputs"]["events"]}
        self.assertLess(
            fixture["eventOrder"].index("stabilization-completed"),
            fixture["eventOrder"].index("timed-test-sampling"),
        )
        collected = events["samples-collected"]["payload"]
        samples = collected["samples"]
        expected_average_hashrate = (
            f"{sum(float(sample['hashrate'].split()[0]) for sample in samples) / len(samples):.3f} TH/s"
        )
        expected_average_power = (
            f"{sum(float(sample['power'].split()[0]) for sample in samples) / len(samples):.1f} W"
        )
        expected_maximum_temperature = f"{max(sample['temperature'] for sample in samples)} C"
        expected_final_hashrate = samples[-1]["hashrate"]
        expected_final_power = samples[-1]["power"]
        expected_final_temperature = f"{samples[-1]['temperature']} C"
        self.assertEqual(collected["averageHashrate"], expected_average_hashrate)
        self.assertEqual(collected["averagePower"], expected_average_power)
        self.assertEqual(collected["maximumTemperature"], expected_maximum_temperature)
        self.assertEqual(collected["finalHashrate"], expected_final_hashrate)
        self.assertEqual(collected["finalPower"], expected_final_power)
        self.assertEqual(collected["finalTemperature"], expected_final_temperature)
        self.assertEqual(
            fixture["normalizedResults"]["averageHashrate"], expected_average_hashrate
        )
        self.assertEqual(fixture["normalizedResults"]["averagePower"], expected_average_power)
        self.assertEqual(
            fixture["normalizedResults"]["maximumTemperature"],
            expected_maximum_temperature,
        )
        self.assertEqual(
            fixture["normalizedResults"]["finalHashrate"], expected_final_hashrate
        )
        self.assertEqual(fixture["normalizedResults"]["finalPower"], expected_final_power)
        self.assertEqual(
            fixture["normalizedResults"]["finalTemperature"], expected_final_temperature
        )
        rendered = events["pass-report-rendered"]["payload"]
        expected = rendered.get("expectedReport")
        self.assertIsInstance(expected, dict, "pass-report-rendered lacks expectedReport")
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
        self.assertLess(
            fixture["eventOrder"].index("pass-report-rendered"),
            fixture["eventOrder"].index("stopped-state-verified"),
        )
        self.assertFalse(
            any("stopped-state" in ref.lower() for ref in refs),
            "pre-pause report references future stopped-state evidence",
        )
        self.assertFalse(
            any("stopped state" in line.lower() for line in text_lines),
            "pre-pause report claims future stopped-state verification",
        )
        self.assertFalse(
            any("stopped state" in line.lower() for line in pdf["embeddedSummary"]),
            "pre-pause PDF claims future stopped-state verification",
        )
        # The oracle must pin identity fields so content can be compared.
        self.assertEqual(rendered.get("runId"), "run-synthetic-201")
        self.assertEqual(rendered.get("profileVersion"), "profile-synthetic-1")
        self.assertEqual(rendered.get("shareCount"), 240)
        self.assertEqual(rendered.get("averageHashrate"), expected_average_hashrate)
        self.assertEqual(rendered.get("averagePower"), expected_average_power)
        self.assertEqual(rendered.get("finalHashrate"), expected_final_hashrate)
        self.assertEqual(rendered.get("finalPower"), expected_final_power)
        self.assertEqual(rendered.get("finalTemperature"), expected_final_temperature)
        self.assertEqual(rendered.get("maximumTemperature"), expected_maximum_temperature)
        for expected_line in (
            f"Average hashrate: {expected_average_hashrate}",
            f"Average power: {expected_average_power}",
            f"Final hashrate: {expected_final_hashrate}",
            f"Final power: {expected_final_power}",
            f"Final temperature: {expected_final_temperature}",
            f"Maximum temperature: {expected_maximum_temperature}",
        ):
            self.assertIn(expected_line, text_lines)
            self.assertIn(expected_line, pdf["embeddedSummary"])
        # Every new payload key must still be declared in dataTypes.
        for key in ("expectedReport", "normalizedFaults", "rawEvidenceRefs"):
            self.assertIn(key, fixture["dataTypes"])

        frozen_failure = events["fail-run-frozen"]["payload"]
        failed = events["fail-report-rendered"]["payload"]
        self.assertIs(frozen_failure["inputsFrozen"], True)
        self.assertEqual(frozen_failure["result"], "FAIL")
        self.assertEqual(failed["result"], "FAIL")
        self.assertEqual(failed["runId"], "run-synthetic-202")
        self.assertEqual(failed["normalizedFaults"], frozen_failure["normalizedFaults"])
        self.assertEqual(failed["rawEvidenceRefs"], frozen_failure["rawEvidenceRefs"])
        self.assertTrue(failed["normalizedFaults"])
        self.assertTrue(failed["rawEvidenceRefs"])
        failure_lines = failed["expectedReport"]["text"]
        failure_summary = failed["expectedReport"]["pdf"]["embeddedSummary"]
        for expected_line in (
            "Run: run-synthetic-202",
            "Result: FAIL",
            "Fault: ASIC_CHAIN_FAILURE",
            "Vendor code: 1005",
        ):
            self.assertIn(expected_line, failure_lines)
            self.assertIn(expected_line, failure_summary)

        raw_artifacts = fixture["replayInputs"]["rawArtifacts"]
        raw_by_ref = {artifact["ref"]: artifact for artifact in raw_artifacts}
        referenced = set(refs + frozen_failure["rawEvidenceRefs"] + failed["rawEvidenceRefs"])
        scenario_refs = {
            ref for ref in raw_by_ref
            if ref != "raw-final-stopped-state-001"
        }
        self.assertTrue(referenced.issubset(scenario_refs))
        validator = load_validator()
        for ref in referenced:
            artifact = raw_by_ref[ref]
            self.assertEqual(
                artifact["sha256"], validator.canonical_json_hash(artifact["payload"])
            )


class TestAdapterReplayEvidence(unittest.TestCase):
    def test_every_exact_target_preflight_has_raw_identity_evidence(self):
        validator = load_validator()
        checked = 0
        for path in validator.discover_fixture_files():
            fixture = json.loads(path.read_text())
            raw_by_ref = {
                artifact["ref"]: artifact
                for artifact in fixture["replayInputs"]["rawArtifacts"]
            }
            for event in fixture["replayInputs"]["events"]:
                if "preflight" not in event["event"]:
                    continue
                payload = event["payload"]
                self.assertEqual(
                    payload["parserVersion"], validator.PINNED_PARSER_VERSION
                )
                self.assertEqual(len(payload["rawObservationRefs"]), 1)
                artifact = raw_by_ref[payload["rawObservationRefs"][0]]
                self.assertEqual(
                    artifact["payload"]["apiVersion"],
                    "synthetic-identity-readback-v1",
                )
                self.assertEqual(
                    artifact["payload"]["identity"],
                    payload["observedIdentity"],
                )
                self.assertEqual(
                    artifact["sha256"],
                    validator.canonical_json_hash(artifact["payload"]),
                )
                checked += 1
        self.assertEqual(checked, 33)

    def test_every_identity_decision_has_raw_readback_evidence(self):
        def contains(value, expected):
            if value == expected:
                return True
            if isinstance(value, dict):
                return any(contains(child, expected) for child in value.values())
            if isinstance(value, list):
                return any(contains(child, expected) for child in value)
            return False

        validator = load_validator()
        checked = 0
        for path in validator.discover_fixture_files():
            fixture = json.loads(path.read_text())
            raw_by_ref = {
                artifact["ref"]: artifact
                for artifact in fixture["replayInputs"]["rawArtifacts"]
            }
            for event in fixture["replayInputs"]["events"]:
                payload = event["payload"]
                if (
                    "observedIdentity" not in payload
                    or (
                        "identity" not in event["event"]
                        and "rediscovery" not in event["event"]
                    )
                ):
                    continue
                self.assertEqual(
                    payload["parserVersion"], validator.PINNED_PARSER_VERSION
                )
                self.assertEqual(len(payload["rawObservationRefs"]), 1)
                artifact = raw_by_ref[payload["rawObservationRefs"][0]]
                self.assertTrue(
                    contains(artifact["payload"], payload["observedIdentity"]),
                    (fixture["name"], event["event"], artifact["payload"]),
                )
                self.assertEqual(
                    artifact["sha256"],
                    validator.canonical_json_hash(artifact["payload"]),
                )
                checked += 1
        self.assertEqual(checked, 21)

    def test_successful_firmware_tools_preserve_raw_output(self):
        cases = {
            "stock-to-vnish-success.json": (
                "command-plan-executed",
                "exit-state-recorded",
                "synthetic-hashcore-runner-v1",
            ),
            "braiins-to-stock-success.json": (
                "tool-executed",
                "output-recorded",
                "synthetic-braiins-toolbox-v1",
            ),
        }
        validator = load_validator()
        for fixture_name, (execution_name, result_name, api_version) in cases.items():
            fixture = json.loads(
                (FIXTURES_DIR / "firmware" / fixture_name).read_text()
            )
            events = {
                event["event"]: event["payload"]
                for event in fixture["replayInputs"]["events"]
            }
            execution = events[execution_name]
            result = events[result_name]
            self.assertEqual(execution["rawCommandRefs"], result["rawObservationRefs"])
            self.assertEqual(len(execution["rawCommandRefs"]), 1)
            self.assertEqual(
                execution["parserVersion"], validator.PINNED_PARSER_VERSION
            )
            self.assertEqual(result["parserVersion"], validator.PINNED_PARSER_VERSION)
            if execution_name == "command-plan-executed":
                pinned = events["pinned-hashcore-version"]
                artifact_pin = events["artifact-hash-verified"]
                self.assertIs(pinned["pinned"], True)
                self.assertEqual(
                    pinned["toolVersion"],
                    validator.PINNED_HASHCORE_TOOL_VERSION,
                )
                self.assertEqual(
                    pinned["buildName"],
                    validator.PINNED_HASHCORE_BUILD_NAME,
                )
                self.assertIs(artifact_pin["verified"], True)
                self.assertIn(
                    artifact_pin["artifactHash"],
                    validator.APPROVED_HASHCORE_ARTIFACT_HASHES,
                )
            else:
                pinned = events["pinned-tool-metadata"]
                self.assertIs(pinned["pinned"], True)
                self.assertEqual(
                    pinned["toolVersion"],
                    validator.PINNED_BRAIINS_TOOL_VERSION,
                )
            raw_by_ref = {
                artifact["ref"]: artifact
                for artifact in fixture["replayInputs"]["rawArtifacts"]
            }
            artifact = raw_by_ref[execution["rawCommandRefs"][0]]
            self.assertEqual(artifact["payload"]["apiVersion"], api_version)
            self.assertEqual(
                artifact["sha256"],
                validator.canonical_json_hash(artifact["payload"]),
            )
            if "commandExitCode" in execution:
                self.assertEqual(
                    artifact["payload"]["commandResult"]["exitCode"],
                    execution["commandExitCode"],
                )
                self.assertEqual(
                    artifact["payload"]["commandResult"]["state"],
                    result["state"],
                )
            else:
                self.assertEqual(
                    artifact["payload"]["toolResult"]["exitCode"],
                    execution["exitCode"],
                )
                self.assertEqual(
                    artifact["payload"]["toolResult"]["outputRecord"],
                    result["outputRecord"],
                )

    def test_remaining_adapter_replays_resolve_to_raw_artifacts(self):
        cases = {
            "control/already-paused.json": ("resume-command", "mining-evidence"),
            "control/pause-verification-failure.json": (
                "pause-command", "non-zero-hashrate",
            ),
            "control/resume-remains-paused.json": (
                "resume-command-sent", "repeated-pause-readback",
            ),
            "printing/accepted-never-completes.json": (
                "print-job-submitted", "processing-poll",
            ),
            "printing/completed.json": (
                "print-job-submitted", "completion-polled",
            ),
            "printing/manual-after-failure.json": (
                "print-job-submitted-automated", "automated-failure-timeout",
            ),
            "s21/dead-hashboard-startup.json": (
                "board-detection", "missing-board-identified",
            ),
        }
        validator = load_validator()
        for relative_path, required_events in cases.items():
            fixture = json.loads((FIXTURES_DIR / relative_path).read_text())
            events = {event["event"]: event for event in fixture["replayInputs"]["events"]}
            raw_by_ref = {
                artifact["ref"]: artifact
                for artifact in fixture["replayInputs"]["rawArtifacts"]
            }
            referenced = set()
            for event in fixture["replayInputs"]["events"]:
                for key, refs in event["payload"].items():
                    if key.startswith("raw") and key.endswith("Refs"):
                        referenced.update(refs)
            self.assertEqual(referenced, set(raw_by_ref), relative_path)
            for event_name in required_events:
                raw_keys = {
                    key for key in events[event_name]["payload"]
                    if key.startswith("raw") and key.endswith("Refs")
                }
                self.assertTrue(raw_keys, f"{relative_path}:{event_name}")
            for artifact in raw_by_ref.values():
                self.assertTrue(
                    artifact["payload"]["apiVersion"].startswith("synthetic-")
                )
                self.assertEqual(
                    artifact["sha256"],
                    validator.canonical_json_hash(artifact["payload"]),
                    relative_path,
                )

    def test_every_raw_backed_observation_and_parser_event_is_versioned(self):
        def assert_raw_backed_versioned(value, label):
            if isinstance(value, list):
                contains_raw = False
                for index, child in enumerate(value):
                    if assert_raw_backed_versioned(child, f"{label}[{index}]"):
                        contains_raw = True
                return contains_raw
            if not isinstance(value, dict):
                return False
            contains_raw = any(
                key.startswith("raw") and key.endswith("Refs")
                for key in value
            )
            for key, child in value.items():
                if assert_raw_backed_versioned(child, f"{label}.{key}"):
                    contains_raw = True
            if contains_raw:
                self.assertEqual(
                    value.get("parserVersion"),
                    "parser-synthetic-1.0.0",
                    label,
                )
            return contains_raw

        parser_events = 0
        raw_backed_events = 0
        for path in load_validator().discover_fixture_files():
            fixture = json.loads(path.read_text())
            for event in fixture["replayInputs"]["events"]:
                label = f"{fixture['name']}:{event['event']}"
                if event["payload"].get("source") == "synthetic-parser":
                    self.assertEqual(
                        event["payload"]["parserVersion"],
                        "parser-synthetic-1.0.0",
                        label,
                    )
                    parser_events += 1
                if assert_raw_backed_versioned(event["payload"], label):
                    raw_backed_events += 1
        self.assertEqual(parser_events, 10)
        self.assertGreater(raw_backed_events, 10)


class TestFinalPauseEvidence(unittest.TestCase):
    def test_every_stopped_state_has_canonical_raw_readback(self):
        validator = load_validator()
        checked = 0
        for path in validator.discover_fixture_files():
            fixture = json.loads(path.read_text())
            events = {
                event["event"]: event for event in fixture["replayInputs"]["events"]
            }
            if "stopped-state-verified" not in events:
                continue
            stopped = events["stopped-state-verified"]["payload"]
            refs = stopped["rawObservationRefs"]
            self.assertEqual(len(refs), 1, fixture["name"])
            raw_by_ref = {
                artifact["ref"]: artifact
                for artifact in fixture["replayInputs"]["rawArtifacts"]
            }
            artifact = raw_by_ref[refs[0]]
            self.assertEqual(
                artifact["payload"]["apiVersion"],
                "synthetic-miner-status-v1",
                fixture["name"],
            )
            status = artifact["payload"]["minerStatus"]
            for field in ("isPaused", "hashrate", "power", "verified"):
                if field in stopped:
                    self.assertEqual(status[field], stopped[field], fixture["name"])
            self.assertEqual(
                artifact["sha256"],
                validator.canonical_json_hash(artifact["payload"]),
                fixture["name"],
            )
            checked += 1
        self.assertEqual(checked, 17)


    def test_known_target_paths_command_pause_then_verify_fresh_stopped_state(self):
        fixture_paths = (
            FIXTURES_DIR / "control" / "already-paused.json",
            FIXTURES_DIR / "control" / "resume-remains-paused.json",
            FIXTURES_DIR / "firmware" / "braiins-restore-failure.json",
            FIXTURES_DIR / "firmware" / "braiins-to-stock-success.json",
            FIXTURES_DIR / "firmware" / "stock-to-vnish-failure.json",
            FIXTURES_DIR / "firmware" / "stock-to-vnish-success.json",
            FIXTURES_DIR / "printing" / "accepted-never-completes.json",
            FIXTURES_DIR / "printing" / "completed.json",
            FIXTURES_DIR / "printing" / "manual-after-failure.json",
            FIXTURES_DIR / "reporting" / "pass-and-fail.json",
            FIXTURES_DIR / "reporting" / "versioned-correction.json",
            FIXTURES_DIR / "s21" / "dead-chip.json",
            FIXTURES_DIR / "s21" / "dead-fan-startup.json",
            FIXTURES_DIR / "s21" / "dead-hashboard-startup.json",
            FIXTURES_DIR / "s21" / "failed-asic-chain.json",
            FIXTURES_DIR / "s21" / "healthy-pass.json",
        )
        for path in fixture_paths:
            fixture = json.loads(path.read_text())
            events = {event["event"]: event for event in fixture["replayInputs"]["events"]}
            command = events["final-pause"]["payload"]
            stopped = events["stopped-state-verified"]["payload"]
            self.assertIs(command["pauseCommanded"], True, str(path))
            self.assertEqual(command["source"], "synthetic-api", str(path))
            self.assertEqual(
                stopped["observedIdentity"], command["expectedIdentityManifest"], str(path)
            )
            self.assertIs(stopped["freshEvidence"], True, str(path))
            self.assertIs(stopped["isPaused"], True, str(path))
            self.assertEqual(stopped["hashrate"], "0 TH/s", str(path))
            self.assertEqual(stopped["power"], "0 W", str(path))
            self.assertIs(stopped["verified"], True, str(path))
            self.assertIs(stopped["safetyAttentionRequired"], False, str(path))
            self.assertEqual(stopped["source"], "synthetic-telemetry", str(path))
            self.assertLess(
                fixture["eventOrder"].index("final-pause"),
                fixture["eventOrder"].index("stopped-state-verified"),
                str(path),
            )
            preflight = events["final-pause-preflight"]["payload"]
            miner_lease = events["final-pause-miner-lease-acquired"]["payload"]
            slot_lease = events["final-pause-slot-lease-acquired"]["payload"]
            self.assertEqual(
                preflight["expectedIdentityManifest"], command["expectedIdentityManifest"]
            )
            self.assertEqual(
                preflight["observedIdentity"], command["expectedIdentityManifest"]
            )
            self.assertIs(miner_lease["exclusive"], True, str(path))
            self.assertIs(miner_lease["leaseVerified"], True, str(path))
            self.assertIs(slot_lease["exclusive"], True, str(path))
            self.assertIs(slot_lease["leaseVerified"], True, str(path))
            self.assertEqual(slot_lease["minerLeaseId"], miner_lease["minerLeaseId"])
            self.assertEqual(command["minerLeaseId"], miner_lease["minerLeaseId"])
            self.assertEqual(command["slotLeaseId"], slot_lease["slotLeaseId"])
            self.assertEqual(preflight["timestamp"], miner_lease["timestamp"])
            self.assertEqual(preflight["timestamp"], slot_lease["timestamp"])
            preflight_second = int(preflight["timestamp"][1:-1])
            command_second = int(command["timestamp"][1:-1])
            self.assertGreaterEqual(command_second, preflight_second, str(path))
            if fixture["name"] == "control/already-paused":
                self.assertLessEqual(command_second - preflight_second, 1, str(path))
                self.assertEqual(
                    miner_lease["expectedIdentityManifest"],
                    command["expectedIdentityManifest"],
                )
                self.assertEqual(
                    slot_lease["expectedIdentityManifest"],
                    command["expectedIdentityManifest"],
                )
            self.assertLess(
                fixture["eventOrder"].index("final-pause-slot-lease-acquired"),
                fixture["eventOrder"].index("final-pause"),
                str(path),
            )
            if "miner-lease-acquired" in events:
                self.assertNotEqual(
                    command["minerLeaseId"],
                    events["miner-lease-acquired"]["payload"]["minerLeaseId"],
                    str(path),
                )
            if "slot-lease-acquired" in events:
                self.assertNotEqual(
                    command["slotLeaseId"],
                    events["slot-lease-acquired"]["payload"]["slotLeaseId"],
                    str(path),
                )


class TestMiningSampleTelemetry(unittest.TestCase):
    def test_healthy_pass_each_mutation_binds_fresh_preflight_and_both_leases(self):
        fixture = json.loads((FIXTURES_DIR / "s21" / "healthy-pass.json").read_text())
        events = {event["event"]: event for event in fixture["replayInputs"]["events"]}
        identity = events["identity-verified"]["payload"]
        expected_fields = {"model", "macAddress", "serialNumber", "controllerId"}
        expected = identity["expectedIdentityManifest"]
        observed = identity["observedIdentity"]
        self.assertEqual(set(expected), expected_fields)
        self.assertEqual(observed, expected)
        self.assertEqual(set(identity["matchingFields"]), expected_fields)

        lease_pairs = []
        contracts = (
            ("pool", "pool-applied", "pool-readback-verified"),
            ("settings", "settings-applied", "settings-readback-verified"),
            ("resume", "resume", "resume-readback-verified"),
        )
        for prefix, mutation_name, readback_name in contracts:
            preflight = events[f"{prefix}-preflight"]["payload"]
            miner_lease = events[f"{prefix}-miner-lease-acquired"]["payload"]
            slot_lease = events[f"{prefix}-slot-lease-acquired"]["payload"]
            mutation = events[mutation_name]["payload"]
            readback = events[readback_name]["payload"]

            self.assertEqual(preflight["expectedIdentityManifest"], expected)
            self.assertEqual(preflight["observedIdentity"], expected)
            self.assertEqual(set(preflight["matchingFields"]), expected_fields)
            self.assertIs(preflight["passed"], True)
            self.assertEqual(preflight["targetCount"], 1)
            self.assertEqual(preflight["timestamp"], miner_lease["timestamp"])
            self.assertEqual(preflight["timestamp"], slot_lease["timestamp"])
            self.assertEqual(preflight["timestamp"], mutation["timestamp"])

            self.assertEqual(miner_lease["expectedIdentityManifest"], expected)
            self.assertEqual(slot_lease["expectedIdentityManifest"], expected)
            self.assertIs(miner_lease["exclusive"], True)
            self.assertIs(miner_lease["leaseVerified"], True)
            self.assertIs(slot_lease["exclusive"], True)
            self.assertIs(slot_lease["leaseVerified"], True)
            self.assertEqual(slot_lease["minerLeaseId"], miner_lease["minerLeaseId"])

            self.assertEqual(mutation["expectedIdentityManifest"], expected)
            self.assertEqual(mutation["minerLeaseId"], miner_lease["minerLeaseId"])
            self.assertEqual(mutation["slotLeaseId"], slot_lease["slotLeaseId"])
            self.assertEqual(readback["expectedIdentityManifest"], expected)
            self.assertEqual(readback["observedIdentity"], expected)
            self.assertEqual(readback["minerLeaseId"], miner_lease["minerLeaseId"])
            self.assertEqual(readback["slotLeaseId"], slot_lease["slotLeaseId"])
            self.assertLess(
                fixture["eventOrder"].index(f"{prefix}-slot-lease-acquired"),
                fixture["eventOrder"].index(mutation_name),
            )
            self.assertLess(
                fixture["eventOrder"].index(mutation_name),
                fixture["eventOrder"].index(readback_name),
            )
            lease_pairs.append((miner_lease["minerLeaseId"], slot_lease["slotLeaseId"]))

        self.assertEqual(len(lease_pairs), len(set(lease_pairs)))

    def test_healthy_firmware_gate_and_stabilization_recheck_readiness(self):
        fixture = json.loads((FIXTURES_DIR / "s21" / "healthy-pass.json").read_text())
        events = {event["event"]: event for event in fixture["replayInputs"]["events"]}
        gate = events["firmware-readback"]["payload"]
        comparisons = {
            "buildVerified": gate["expectedBuildName"] == gate["observedBuildName"],
            "firmwareFamilyVerified": (
                gate["expectedFirmwareFamily"] == gate["observedFirmwareFamily"]
            ),
            "versionVerified": (
                gate["expectedFirmwareVersion"] == gate["observedFirmwareVersion"]
            ),
            "apiReady": (
                gate["expectedApiReady"] is True
                and gate["observedApiReady"] is True
            ),
            "controlBoardCompatible": (
                gate["expectedControlBoard"] == gate["observedControlBoard"]
            ),
        }
        for field, derived in comparisons.items():
            self.assertIs(derived, True, field)
            self.assertEqual(gate[field], derived, field)
        self.assertEqual(gate["approved"], all(comparisons.values()))
        self.assertLess(
            fixture["eventOrder"].index("firmware-readback"),
            fixture["eventOrder"].index("pool-preflight"),
        )

        expected_identity = events["identity-verified"]["payload"][
            "expectedIdentityManifest"
        ]
        expected_pools = events["pool-readback-verified"]["payload"]["expectedPools"]
        settings = events["settings-readback-verified"]["payload"]
        for sample in events["stabilization-samples"]["payload"]["samples"]:
            self.assertEqual(sample["observedIdentity"], expected_identity)
            self.assertIs(sample["firmwareApproved"], True)
            self.assertEqual(
                sample["firmwareVersion"], gate["expectedFirmwareVersion"]
            )
            self.assertEqual(sample["observedPools"], expected_pools)
            self.assertIs(sample["poolConfigurationVerified"], True)
            self.assertEqual(sample["poolUrl"], expected_pools[0]["poolUrl"])
            self.assertEqual(sample["workerName"], expected_pools[0]["workerName"])
            self.assertEqual(sample["profileVersion"], settings["profileVersion"])
            self.assertEqual(sample["settings"], settings["settings"])

    def test_healthy_pass_pool_write_has_independent_complete_readback(self):
        fixture = json.loads((FIXTURES_DIR / "s21" / "healthy-pass.json").read_text())
        events = {event["event"]: event for event in fixture["replayInputs"]["events"]}
        applied = events["pool-applied"]["payload"]
        readback = events["pool-readback-verified"]["payload"]
        self.assertNotIn("appliedAndVerified", applied)
        self.assertEqual(applied["replacementMode"], "complete")
        self.assertIs(applied["writeAcknowledged"], True)
        self.assertEqual(readback["expectedPools"], applied["expectedPools"])
        self.assertEqual(readback["observedPools"], applied["expectedPools"])
        self.assertIs(readback["poolConfigurationVerified"], True)
        self.assertEqual(
            set(applied["expectedPools"][0]),
            {"priority", "poolUrl", "workerName", "credentialRef", "enabled"},
        )
        self.assertLess(
            fixture["eventOrder"].index("pool-applied"),
            fixture["eventOrder"].index("pool-readback-verified"),
        )
        self.assertLess(
            fixture["eventOrder"].index("pool-readback-verified"),
            fixture["eventOrder"].index("settings-applied"),
        )

    def test_healthy_pass_settings_and_stabilization_are_verified(self):
        fixture = json.loads((FIXTURES_DIR / "s21" / "healthy-pass.json").read_text())
        events = {event["event"]: event for event in fixture["replayInputs"]["events"]}
        applied = events["settings-applied"]["payload"]
        readback = events["settings-readback-verified"]["payload"]
        self.assertEqual(applied["settings"], {"ignoreBrokenSensors": False})
        self.assertEqual(readback["settings"], applied["settings"])
        self.assertEqual(readback["profileVersion"], applied["profileVersion"])
        self.assertIs(readback["settingsVerified"], True)

        samples = events["stabilization-samples"]["payload"]["samples"]
        self.assertGreaterEqual(len(samples), 5)
        share_counts = []
        for sample in samples:
            self.assertIs(sample["complete"], True)
            self.assertIs(sample["isMining"], True)
            self.assertEqual(sample["boardCount"], 3)
            self.assertEqual(sample["chipCount"], 324)
            self.assertEqual(sample["faults"], [])
            self.assertTrue(all(rpm > 0 for rpm in sample["fanRpm"]))
            self.assertGreater(sample["temperature"], 0)
            share_counts.append(sample["shareCount"])
        self.assertTrue(
            all(after > before for before, after in zip(share_counts, share_counts[1:]))
        )
        completed = events["stabilization-completed"]["payload"]
        self.assertIs(completed["readinessSatisfied"], True)
        self.assertEqual(completed["consecutiveCompleteSamples"], len(samples))
        self.assertEqual(completed["shareCount"], share_counts[-1])
        self.assertLess(
            fixture["eventOrder"].index("stabilization-completed"),
            fixture["eventOrder"].index("timed-test-started"),
        )

    def test_mining_samples_carry_board_chip_and_fan_data(self):
        """The s21/healthy-pass time series must include per-sample board,
        chip, and fan observations as required by the replay fixture plan,
        so telemetry parsing regressions are replayable."""
        fixture = json.loads((FIXTURES_DIR / "s21" / "healthy-pass.json").read_text())
        events = {e["event"]: e for e in fixture["replayInputs"]["events"]}
        samples = events["mining-samples"]["payload"]["samples"]
        identity = events["identity-verified"]["payload"]["expectedIdentityManifest"]
        pool = events["pool-readback-verified"]["payload"]["observedPools"][0]
        required_runtime_fields = {
            "faults", "firmwareVersion", "isMining", "messages",
            "observedIdentity", "poolUrl", "profileVersion",
            "rawObservationRefs", "rollingHashrate", "settings",
            "sharesRejected", "theoreticalHashrate", "workerName",
        }
        self.assertGreater(len(samples), 0)
        total_chips = 0
        raw_observation_refs = []
        for sample in samples:
            self.assertFalse(required_runtime_fields - set(sample), sample)
            self.assertEqual(sample["observedIdentity"], identity)
            self.assertIs(sample["isMining"], True)
            self.assertEqual(sample["rollingHashrate"], sample["hashrate"])
            self.assertEqual(sample["theoreticalHashrate"], "200 TH/s")
            self.assertEqual(sample["poolUrl"], pool["poolUrl"])
            self.assertEqual(sample["workerName"], pool["workerName"])
            self.assertEqual(sample["firmwareVersion"], "vnish-synthetic-1.2.3")
            self.assertEqual(sample["profileVersion"], "profile-synthetic-1")
            self.assertEqual(sample["settings"], {"ignoreBrokenSensors": False})
            self.assertEqual(sample["sharesRejected"], 0)
            self.assertEqual(sample["faults"], [])
            self.assertEqual(sample["messages"], [])
            self.assertEqual(len(sample["rawObservationRefs"]), 1)
            raw_observation_refs.extend(sample["rawObservationRefs"])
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
        self.assertEqual(len(raw_observation_refs), len(set(raw_observation_refs)))
        raw_records = fixture["replayInputs"]["rawArtifacts"]
        raw_by_ref = {record["ref"]: record for record in raw_records}
        timed_records = [
            record for record in raw_records
            if record["ref"] in raw_observation_refs
        ]
        self.assertEqual(
            set(raw_observation_refs),
            {record["ref"] for record in timed_records},
        )
        self.assertEqual(len(timed_records), len(samples))
        validator = load_validator()
        for ref in raw_observation_refs:
            record = raw_by_ref[ref]
            self.assertEqual(record["payload"]["apiVersion"], "synthetic-vnish-status-v1")
            self.assertEqual(
                record["sha256"], validator.canonical_json_hash(record["payload"])
            )

    def test_healthy_setup_and_stabilization_replay_raw_adapter_contracts(self):
        """Healthy PASS setup facts must be parsed from canonical raw evidence."""
        fixture = json.loads((FIXTURES_DIR / "s21" / "healthy-pass.json").read_text())
        events = {event["event"]: event["payload"]
                  for event in fixture["replayInputs"]["events"]}
        raw_by_ref = {
            artifact["ref"]: artifact
            for artifact in fixture["replayInputs"]["rawArtifacts"]
        }
        validator = load_validator()
        parser_version = "parser-synthetic-1.0.0"
        contracts = {
            "identity-verified": (
                "rawObservationRefs", "raw-identity-readback-setup-001",
                "synthetic-identity-readback-v1",
            ),
            "firmware-readback": (
                "rawObservationRefs", "raw-firmware-readback-setup-001",
                "synthetic-vnish-firmware-v1",
            ),
            "pool-preflight": (
                "rawObservationRefs", "raw-pool-preflight-setup-001",
                "synthetic-identity-readback-v1",
            ),
            "pool-applied": (
                "rawCommandRefs", "raw-pool-write-setup-001",
                "synthetic-vnish-pool-config-v1",
            ),
            "pool-readback-verified": (
                "rawObservationRefs", "raw-pool-readback-setup-001",
                "synthetic-vnish-pool-config-v1",
            ),
            "settings-preflight": (
                "rawObservationRefs", "raw-settings-preflight-setup-001",
                "synthetic-identity-readback-v1",
            ),
            "settings-applied": (
                "rawCommandRefs", "raw-settings-write-setup-001",
                "synthetic-vnish-settings-v1",
            ),
            "settings-readback-verified": (
                "rawObservationRefs", "raw-settings-readback-setup-001",
                "synthetic-vnish-settings-v1",
            ),
            "resume-preflight": (
                "rawObservationRefs", "raw-resume-preflight-setup-001",
                "synthetic-identity-readback-v1",
            ),
            "resume": (
                "rawCommandRefs", "raw-resume-command-setup-001",
                "synthetic-vnish-control-v1",
            ),
            "resume-readback-verified": (
                "rawObservationRefs", "raw-resume-readback-setup-001",
                "synthetic-vnish-status-v1",
            ),
            "final-pause-preflight": (
                "rawObservationRefs", "raw-final-pause-preflight-001",
                "synthetic-identity-readback-v1",
            ),
            "final-pause": (
                "rawCommandRefs", "raw-final-pause-command-001",
                "synthetic-vnish-control-v1",
            ),
            "timed-test-completed": (
                "rawEvidenceRefs", "raw-profile-synthetic-1",
                "synthetic-profile-v1",
            ),
        }
        setup_refs = set()
        for event_name, (ref_field, ref, api_version) in contracts.items():
            payload = events[event_name]
            self.assertEqual(payload["parserVersion"], parser_version, event_name)
            self.assertEqual(payload[ref_field], [ref], event_name)
            artifact = raw_by_ref[ref]
            self.assertEqual(artifact["payload"]["apiVersion"], api_version, event_name)
            self.assertEqual(
                artifact["sha256"],
                validator.canonical_json_hash(artifact["payload"]),
                event_name,
            )
            setup_refs.add(ref)

        firmware_raw = raw_by_ref[
            "raw-firmware-readback-setup-001"
        ]["payload"]["firmware"]
        firmware = events["firmware-readback"]
        self.assertEqual(firmware_raw["family"], firmware["observedFirmwareFamily"])
        self.assertEqual(firmware_raw["version"], firmware["observedFirmwareVersion"])
        self.assertEqual(
            raw_by_ref["raw-pool-write-setup-001"]["payload"]["request"]["pools"],
            events["pool-applied"]["expectedPools"],
        )
        self.assertEqual(
            raw_by_ref["raw-pool-readback-setup-001"]["payload"]["response"]["pools"],
            events["pool-readback-verified"]["observedPools"],
        )
        self.assertEqual(
            raw_by_ref["raw-settings-readback-setup-001"]["payload"]["response"][
                "settings"
            ],
            events["settings-readback-verified"]["settings"],
        )
        resume_raw = raw_by_ref[
            "raw-resume-readback-setup-001"
        ]["payload"]["minerStatus"]
        self.assertEqual(
            resume_raw["hashrate_ths"],
            float(events["resume-readback-verified"]["hashrate"].split()[0]),
        )
        self.assertEqual(
            resume_raw["power_w"],
            float(events["resume-readback-verified"]["power"].split()[0]),
        )

        stabilization = events["stabilization-samples"]
        sample_refs = []
        for sample in stabilization["samples"]:
            self.assertEqual(sample["parserVersion"], parser_version)
            self.assertEqual(len(sample["rawObservationRefs"]), 1)
            ref = sample["rawObservationRefs"][0]
            sample_refs.append(ref)
            artifact = raw_by_ref[ref]
            self.assertEqual(
                artifact["sha256"],
                validator.canonical_json_hash(artifact["payload"]),
            )
            self.assertEqual(
                artifact["payload"]["apiVersion"], "synthetic-vnish-status-v1"
            )
            self.assertEqual(artifact["payload"]["identity"], sample["observedIdentity"])
            status = artifact["payload"]["minerStatus"]
            self.assertEqual(len(status["boards"]), sample["boardCount"])
            self.assertEqual(
                sum(board["asic_count"] for board in status["boards"]),
                sample["chipCount"],
            )
            self.assertEqual(status["hashrate"]["instant_ths"],
                             float(sample["hashrate"].split()[0]))
            self.assertEqual(status["power_w"], float(sample["power"].split()[0]))
            self.assertEqual(status["temperature_c"], sample["temperature"])
            self.assertEqual(status["shares"]["accepted"], sample["shareCount"])
            self.assertEqual(
                status["poolConfiguration"], sample["observedPools"]
            )
        self.assertEqual(stabilization["parserVersion"], parser_version)
        self.assertEqual(stabilization["rawObservationRefs"], sample_refs)
        self.assertEqual(len(sample_refs), len(set(sample_refs)))
        setup_refs.update(sample_refs)
        expected_added_refs = {
            artifact["ref"] for artifact in fixture["replayInputs"]["rawArtifacts"]
            if artifact["ref"].startswith("raw-")
            and artifact["ref"] != "raw-final-stopped-state-001"
        }
        self.assertEqual(setup_refs, expected_added_refs)


class TestValidatorDuplicateAndTimestampGates(unittest.TestCase):
    def _tmp_validator(self, tmp_fixtures):
        spec = importlib.util.spec_from_file_location("vf_tmp_case", VALIDATOR_PATH)
        module = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(module)
        module.FIXTURES_DIR = tmp_fixtures
        module.MANIFEST_PATH = tmp_fixtures / "manifest.json"
        module.SCHEMA_PATH = tmp_fixtures / "schema.json"
        return module

    def _copy_corpus(self, tmp):
        tmp_fixtures = Path(tmp) / "fixtures"
        shutil.copytree(FIXTURES_DIR, tmp_fixtures)
        return tmp_fixtures

    def test_validator_rejects_lossy_json_decimals_before_hashing(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = self._copy_corpus(tmp)
            victim = tmp_fixtures / "s21" / "healthy-pass.json"
            raw = victim.read_text()
            old = '"hashrateVariabilityPercent": 2.1'
            new = '"hashrateVariabilityPercent": 2.1000000000000001'
            self.assertIn(old, raw)
            victim.write_text(raw.replace(old, new, 1))
            module = self._tmp_validator(tmp_fixtures)
            errors, _ = module.validate_corpus()
            self.assertTrue(
                any("exact decimal canonicalization" in error for error in errors),
                errors,
            )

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
            self.assertEqual(
                checked,
                len(load_validator().discover_fixture_files()) + 1,
            )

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

        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = self._copy_corpus(tmp)
            victim = tmp_fixtures / "reporting" / "pass-and-fail.json"
            fixture = json.loads(victim.read_text())
            events = {event["event"]: event for event in fixture["replayInputs"]["events"]}
            samples = events["samples-collected"]["payload"]["samples"]
            samples[0]["t"] = "+400s"
            samples[1]["t"] = "+350s"
            victim.write_text(json.dumps(fixture, indent=2))
            module = self._tmp_validator(tmp_fixtures)
            errors, _ = module.validate_corpus()
            self.assertTrue(
                any("nested sample timestamps are not monotonic" in error for error in errors),
                errors,
            )

        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = self._copy_corpus(tmp)
            victim = tmp_fixtures / "reporting" / "pass-and-fail.json"
            fixture = json.loads(victim.read_text())
            events = {event["event"]: event for event in fixture["replayInputs"]["events"]}
            events["samples-collected"]["payload"]["samples"][0]["t"] = "+0s"
            victim.write_text(json.dumps(fixture, indent=2))
            module = self._tmp_validator(tmp_fixtures)
            errors, _ = module.validate_corpus()
            self.assertTrue(
                any("nested samples must stay within" in error for error in errors),
                errors,
            )

    def test_validator_rejects_non_object_fixture_without_crashing(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = self._copy_corpus(tmp)
            victim = tmp_fixtures / "control" / "already-paused.json"
            victim.write_text("[]\n")
            module = self._tmp_validator(tmp_fixtures)
            errors, checked = module.validate_corpus()
            self.assertEqual(checked, 19)
            self.assertTrue(
                any("fixture root must be a JSON object" in error for error in errors),
                errors,
            )

    def test_validator_rejects_duplicate_json_object_members(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = self._copy_corpus(tmp)
            victim = tmp_fixtures / "s21" / "dead-fan-startup.json"
            source = victim.read_text().replace(
                '"fanCode": "2004",',
                '"fanCode": "9999",\n          "fanCode": "2004",',
                1,
            )
            victim.write_text(source)
            module = self._tmp_validator(tmp_fixtures)
            errors, _ = module.validate_corpus()
            self.assertTrue(
                any("duplicate JSON object member 'fanCode'" in error for error in errors),
                errors,
            )

    def test_validator_rejects_json_number_overflow(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = self._copy_corpus(tmp)
            victim = tmp_fixtures / "s21" / "dead-fan-startup.json"
            source = victim.read_text().replace(
                '"temperature": 52', '"temperature": 1e400', 1
            )
            victim.write_text(source)
            module = self._tmp_validator(tmp_fixtures)
            errors, _ = module.validate_corpus()
            self.assertTrue(
                any("non-finite JSON number '1e400'" in error for error in errors),
                errors,
            )

    def test_validator_enforces_fixture_schema_types(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = self._copy_corpus(tmp)
            victim = tmp_fixtures / "control" / "already-paused.json"
            fixture = json.loads(victim.read_text())
            fixture["redacted"] = "false"
            victim.write_text(json.dumps(fixture, indent=2))
            module = self._tmp_validator(tmp_fixtures)
            errors, _ = module.validate_corpus()
            self.assertTrue(
                any(".redacted: schema type must be boolean" in error for error in errors),
                errors,
            )

    def test_validator_requires_string_evidence_sources(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = self._copy_corpus(tmp)
            module = self._tmp_validator(tmp_fixtures)
            victim = tmp_fixtures / "printing" / "completed.json"
            fixture = json.loads(victim.read_text())
            fixture["replayInputs"]["events"][0]["payload"]["source"] = 7
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))

            manifest_path = tmp_fixtures / "manifest.json"
            manifest = json.loads(manifest_path.read_text())
            entry = next(
                item for item in manifest["fixtureInventory"]
                if item["name"] == "printing/completed"
            )
            entry["sourceHash"] = fixture["sourceHash"]
            manifest_path.write_text(json.dumps(manifest, indent=2))

            errors, _ = module.validate_corpus()
            self.assertTrue(
                any("evidence 'source' must be a non-empty string" in error for error in errors),
                errors,
            )

    def test_validator_type_checks_nested_source_and_timestamp_fields(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = self._copy_corpus(tmp)
            module = self._tmp_validator(tmp_fixtures)
            victim = tmp_fixtures / "s21" / "healthy-pass.json"
            fixture = json.loads(victim.read_text())
            events = {event["event"]: event for event in fixture["replayInputs"]["events"]}
            sample = events["mining-samples"]["payload"]["samples"][0]
            sample["source"] = 7
            sample["timestamp"] = 9
            fixture["dataTypes"]["source"] = "string"
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))

            manifest_path = tmp_fixtures / "manifest.json"
            manifest = json.loads(manifest_path.read_text())
            entry = next(
                item for item in manifest["fixtureInventory"]
                if item["name"] == "s21/healthy-pass"
            )
            entry["sourceHash"] = fixture["sourceHash"]
            manifest_path.write_text(json.dumps(manifest, indent=2))

            errors, _ = module.validate_corpus()
            self.assertTrue(
                any(".source declares string but contains int" in error for error in errors),
                errors,
            )
            self.assertTrue(
                any(".timestamp declares string but contains int" in error for error in errors),
                errors,
            )

    def test_validator_rejects_nonstandard_json_numeric_constants(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = self._copy_corpus(tmp)
            module = self._tmp_validator(tmp_fixtures)
            victim = tmp_fixtures / "s21" / "healthy-pass.json"
            fixture = json.loads(victim.read_text())
            events = {event["event"]: event for event in fixture["replayInputs"]["events"]}
            events["mining-samples"]["payload"]["samples"][0]["temperature"] = float("nan")
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))

            manifest_path = tmp_fixtures / "manifest.json"
            manifest = json.loads(manifest_path.read_text())
            entry = next(
                item for item in manifest["fixtureInventory"]
                if item["name"] == "s21/healthy-pass"
            )
            entry["sourceHash"] = fixture["sourceHash"]
            manifest_path.write_text(json.dumps(manifest, indent=2))

            errors, _ = module.validate_corpus()
            self.assertTrue(
                any("non-standard JSON numeric constant 'NaN'" in error for error in errors),
                errors,
            )

    def test_validator_requires_raw_observation_references_to_resolve(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = self._copy_corpus(tmp)
            module = self._tmp_validator(tmp_fixtures)
            victim = tmp_fixtures / "s21" / "healthy-pass.json"
            fixture = json.loads(victim.read_text())
            events = {event["event"]: event for event in fixture["replayInputs"]["events"]}
            events["mining-samples"]["payload"]["samples"][0]["rawObservationRefs"] = [
                "synthetic-observation-missing"
            ]
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))

            manifest_path = tmp_fixtures / "manifest.json"
            manifest = json.loads(manifest_path.read_text())
            entry = next(
                item for item in manifest["fixtureInventory"]
                if item["name"] == "s21/healthy-pass"
            )
            entry["sourceHash"] = fixture["sourceHash"]
            manifest_path.write_text(json.dumps(manifest, indent=2))

            errors, _ = module.validate_corpus()
            self.assertTrue(
                any("raw artifact reference" in error and "does not resolve" in error
                    for error in errors),
                errors,
            )

    def test_validator_requires_reporting_raw_evidence_references_to_resolve(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = self._copy_corpus(tmp)
            module = self._tmp_validator(tmp_fixtures)
            victim = tmp_fixtures / "reporting" / "pass-and-fail.json"
            fixture = json.loads(victim.read_text())
            events = {event["event"]: event for event in fixture["replayInputs"]["events"]}
            events["pass-report-rendered"]["payload"]["rawEvidenceRefs"] = [
                "evidence/run-synthetic-201/missing.json"
            ]
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))

            manifest_path = tmp_fixtures / "manifest.json"
            manifest = json.loads(manifest_path.read_text())
            entry = next(
                item for item in manifest["fixtureInventory"]
                if item["name"] == "reporting/pass-and-fail"
            )
            entry["sourceHash"] = fixture["sourceHash"]
            manifest_path.write_text(json.dumps(manifest, indent=2))

            errors, _ = module.validate_corpus()
            self.assertTrue(
                any("raw artifact reference" in error and "missing.json" in error
                    for error in errors),
                errors,
            )

    def test_validator_enforces_declared_payload_value_types(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = self._copy_corpus(tmp)
            victim = tmp_fixtures / "reporting" / "versioned-correction.json"
            fixture = json.loads(victim.read_text())
            events = {e["event"]: e for e in fixture["replayInputs"]["events"]}
            events["sticker-rating-update"]["payload"]["previousStickerRating"] = "unknown"
            victim.write_text(json.dumps(fixture, indent=2))
            module = self._tmp_validator(tmp_fixtures)
            errors, _ = module.validate_corpus()
            self.assertTrue(
                any("previousStickerRating declares null but contains str" in error for error in errors),
                errors,
            )

    def test_validator_rejects_undeclared_nested_payload_fields(self):
        """Nested evidence cannot evade type checks by omitting its declaration."""
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = self._copy_corpus(tmp)
            module = self._tmp_validator(tmp_fixtures)
            victim = tmp_fixtures / "s21" / "healthy-pass.json"
            fixture = json.loads(victim.read_text())
            events = {event["event"]: event for event in fixture["replayInputs"]["events"]}
            events["mining-samples"]["payload"]["samples"][0]["sharesAccepted"] = "seven"
            del fixture["dataTypes"]["sharesAccepted"]
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))

            manifest_path = tmp_fixtures / "manifest.json"
            manifest = json.loads(manifest_path.read_text())
            entry = next(
                item for item in manifest["fixtureInventory"]
                if item["name"] == "s21/healthy-pass"
            )
            entry["sourceHash"] = fixture["sourceHash"]
            manifest_path.write_text(json.dumps(manifest, indent=2))

            errors, _ = module.validate_corpus()
            self.assertTrue(
                any("sharesAccepted is absent from dataTypes" in error for error in errors),
                errors,
            )


    def test_validator_requires_startup_reports_to_preserve_raw_faults(self):
        cases = (
            ("dead-fan-startup.json", None),
            ("dead-hashboard-startup.json", 7),
            ("failed-asic-chain.json", None),
        )
        for filename, wrong_board in cases:
            with self.subTest(fixture=filename):
                with tempfile.TemporaryDirectory() as tmp:
                    tmp_fixtures = self._copy_corpus(tmp)
                    module = self._tmp_validator(tmp_fixtures)
                    victim = tmp_fixtures / "s21" / filename
                    fixture = json.loads(victim.read_text())
                    events = {
                        event["event"]: event["payload"]
                        for event in fixture["replayInputs"]["events"]
                    }
                    report = events["report-evidence"]
                    report["reportSaved"] = False
                    report["rawMessagePreserved"] = False
                    report["rawEvidenceRefs"] = ["raw-final-stopped-state-001"]
                    if wrong_board is not None:
                        report["namedMissingBoard"] = wrong_board
                    fixture["normalizedResults"]["reportSaved"] = False
                    fixture["sourceHash"] = module.canonical_source_hash(fixture)
                    victim.write_text(json.dumps(fixture, indent=2))
                    errors = module.validate_fixture(victim)
                    self.assertTrue(
                        any(
                            "report evidence must preserve" in error
                            for error in errors
                        ),
                        errors,
                    )

    def test_validator_cross_checks_selected_dead_chip_terminal_event(self):
        cases = (
            (
                "dead-chip.json",
                "immediate-report",
                {
                    "pass": True,
                    "immediateReportIssued": False,
                    "failureReason": "unrelated failure",
                },
            ),
            (
                "dead-chip-tolerated.json",
                "tolerance-accepted",
                {
                    "pass": False,
                    "profileVersion": "unrelated-profile",
                    "policyOutcome": "FAIL under unrelated policy",
                },
            ),
        )
        for filename, terminal_name, mutations in cases:
            with self.subTest(fixture=filename):
                with tempfile.TemporaryDirectory() as tmp:
                    tmp_fixtures = self._copy_corpus(tmp)
                    module = self._tmp_validator(tmp_fixtures)
                    victim = tmp_fixtures / "s21" / filename
                    fixture = json.loads(victim.read_text())
                    terminal = next(
                        event["payload"]
                        for event in fixture["replayInputs"]["events"]
                        if event["event"] == terminal_name
                    )
                    terminal.update(mutations)
                    fixture["sourceHash"] = module.canonical_source_hash(fixture)
                    victim.write_text(json.dumps(fixture, indent=2))
                    errors = module.validate_fixture(victim)
                    self.assertTrue(
                        any(
                            f"dead-chip {terminal_name} contradicts" in error
                            for error in errors
                        ),
                        errors,
                    )

    def test_validator_rejects_whitespace_only_manual_attribution(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = self._copy_corpus(tmp)
            module = self._tmp_validator(tmp_fixtures)
            victim = tmp_fixtures / "printing" / "manual-after-failure.json"
            fixture = json.loads(victim.read_text())
            confirmation = next(
                event["payload"]
                for event in fixture["replayInputs"]["events"]
                if event["event"] == "manual-confirmation-attributed"
            )
            confirmation["attributedTo"] = "   \t"
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any(
                    "MANUALLY_PRINTED requires an attributed "
                    "manual confirmation" in error
                    for error in errors
                ),
                errors,
            )



    def test_manifest_projects_startup_report_saved_state(self):
        manifest = json.loads((FIXTURES_DIR / "manifest.json").read_text())
        inventory = {
            item["name"]: item
            for item in manifest["fixtureInventory"]
        }
        for name in (
            "s21/dead-hashboard-startup",
            "s21/failed-asic-chain",
        ):
            with self.subTest(fixture=name):
                fixture = json.loads(
                    (FIXTURES_DIR / f"{name}.json").read_text()
                )
                self.assertIs(fixture["normalizedResults"]["reportSaved"], True)
                self.assertIs(
                    inventory[name]["expectedParserOutput"]["reportSaved"],
                    True,
                )

    def test_board_report_accepts_its_raw_status_adapter(self):
        validator = load_validator()
        path = FIXTURES_DIR / "s21" / "dead-hashboard-startup.json"
        errors = validator.validate_fixture(path)
        self.assertFalse(
            any(
                "report-evidence" in error and "adapter version" in error
                for error in errors
            ),
            errors,
        )

    def test_validator_derives_normalized_dead_chip_failure_reason(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = self._copy_corpus(tmp)
            module = self._tmp_validator(tmp_fixtures)
            victim = tmp_fixtures / "s21" / "dead-chip.json"
            fixture = json.loads(victim.read_text())
            fixture["normalizedResults"]["failureReason"] = (
                "unrelated chip diagnosis"
            )
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any(
                    "normalized dead-chip failureReason contradicts" in error
                    for error in errors
                ),
                errors,
            )



    def test_validator_requires_every_final_pause_to_be_issued(self):
        cases = (
            ("firmware", "stock-to-vnish-failure.json"),
            ("s21", "dead-fan-startup.json"),
            ("reporting", "pass-and-fail.json"),
            ("printing", "completed.json"),
        )
        for category, filename in cases:
            with self.subTest(fixture=f"{category}/{filename}"):
                with tempfile.TemporaryDirectory() as tmp:
                    tmp_fixtures = self._copy_corpus(tmp)
                    module = self._tmp_validator(tmp_fixtures)
                    victim = tmp_fixtures / category / filename
                    fixture = json.loads(victim.read_text())
                    final_pause = next(
                        event["payload"]
                        for event in fixture["replayInputs"]["events"]
                        if event["event"] == "final-pause"
                    )
                    final_pause["pauseCommanded"] = False
                    fixture["sourceHash"] = module.canonical_source_hash(fixture)
                    victim.write_text(json.dumps(fixture, indent=2))
                    errors = module.validate_fixture(victim)
                    self.assertTrue(
                        any(
                            "final-pause command acknowledgement" in error
                            for error in errors
                        ),
                        errors,
                    )

    def test_validator_cross_checks_startup_immediate_fail_payloads(self):
        for filename in (
            "dead-fan-startup.json",
            "dead-hashboard-startup.json",
            "failed-asic-chain.json",
        ):
            with self.subTest(fixture=filename):
                with tempfile.TemporaryDirectory() as tmp:
                    tmp_fixtures = self._copy_corpus(tmp)
                    module = self._tmp_validator(tmp_fixtures)
                    victim = tmp_fixtures / "s21" / filename
                    fixture = json.loads(victim.read_text())
                    immediate = next(
                        event["payload"]
                        for event in fixture["replayInputs"]["events"]
                        if event["event"] == "immediate-fail"
                    )
                    immediate.update({
                        "pass": True,
                        "failFast": False,
                        "failureReason": "unrelated startup diagnosis",
                    })
                    fixture["sourceHash"] = module.canonical_source_hash(fixture)
                    victim.write_text(json.dumps(fixture, indent=2))
                    errors = module.validate_fixture(victim)
                    self.assertTrue(
                        any(
                            "immediate-fail must match" in error
                            for error in errors
                        ),
                        errors,
                    )

    def test_validator_gates_timed_testing_on_stabilization_readiness(self):
        for mutation in ("completion", "samples"):
            with self.subTest(mutation=mutation):
                with tempfile.TemporaryDirectory() as tmp:
                    tmp_fixtures = self._copy_corpus(tmp)
                    module = self._tmp_validator(tmp_fixtures)
                    victim = tmp_fixtures / "s21" / "healthy-pass.json"
                    fixture = json.loads(victim.read_text())
                    events = {
                        event["event"]: event["payload"]
                        for event in fixture["replayInputs"]["events"]
                    }
                    if mutation == "completion":
                        events["stabilization-completed"][
                            "readinessSatisfied"
                        ] = False
                    else:
                        for sample in events["stabilization-samples"]["samples"]:
                            sample["complete"] = False
                    fixture["sourceHash"] = module.canonical_source_hash(fixture)
                    victim.write_text(json.dumps(fixture, indent=2))
                    errors = module.validate_fixture(victim)
                    self.assertTrue(
                        any(
                            "timed testing requires five raw-backed" in error
                            or "stabilization sample complete flag" in error
                            for error in errors
                        ),
                        errors,
                    )

    def test_validator_derives_healthy_firmware_approval_flags(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = self._copy_corpus(tmp)
            module = self._tmp_validator(tmp_fixtures)
            victim = tmp_fixtures / "s21" / "healthy-pass.json"
            fixture = json.loads(victim.read_text())
            readback = next(
                event["payload"]
                for event in fixture["replayInputs"]["events"]
                if event["event"] == "firmware-readback"
            )
            for field in (
                "approved",
                "apiReady",
                "buildVerified",
                "controlBoardCompatible",
                "firmwareFamilyVerified",
                "versionVerified",
            ):
                readback[field] = False
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any(
                    "firmware readiness" in error
                    and "raw-backed approval comparison" in error
                    for error in errors
                ),
                errors,
            )



    def test_validator_derives_failed_firmware_execution_passed_flags(self):
        cases = (
            ("braiins-restore-failure.json", "tool-executed"),
            ("stock-to-vnish-failure.json", "command-executed"),
        )
        for filename, execution_name in cases:
            with self.subTest(fixture=filename):
                with tempfile.TemporaryDirectory() as tmp:
                    tmp_fixtures = self._copy_corpus(tmp)
                    module = self._tmp_validator(tmp_fixtures)
                    victim = tmp_fixtures / "firmware" / filename
                    fixture = json.loads(victim.read_text())
                    execution = next(
                        event["payload"]
                        for event in fixture["replayInputs"]["events"]
                        if event["event"] == execution_name
                    )
                    execution["passed"] = True
                    fixture["sourceHash"] = module.canonical_source_hash(fixture)
                    victim.write_text(json.dumps(fixture, indent=2))
                    errors = module.validate_fixture(victim)
                    self.assertTrue(
                        any(
                            "execution passed flag must match" in error
                            for error in errors
                        ),
                        errors,
                    )

    def test_validator_requires_frozen_deterministic_report_inputs(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = self._copy_corpus(tmp)
            module = self._tmp_validator(tmp_fixtures)
            victim = tmp_fixtures / "reporting" / "pass-and-fail.json"
            fixture = json.loads(victim.read_text())
            events = {
                event["event"]: event["payload"]
                for event in fixture["replayInputs"]["events"]
            }
            events["report-generation"]["inputsFrozen"] = False
            events["report-generation"]["reportDeterministic"] = False
            events["samples-collected"]["reportDeterministic"] = False
            events["fail-run-frozen"]["inputsFrozen"] = False
            events["pass-report-rendered"]["renderedFromFrozenInputs"] = False
            events["fail-report-rendered"]["renderedFromFrozenInputs"] = False
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any(
                    "reports must preserve frozen deterministic inputs" in error
                    for error in errors
                ),
                errors,
            )

    def test_validator_requires_timed_test_terminal_completion(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = self._copy_corpus(tmp)
            module = self._tmp_validator(tmp_fixtures)
            victim = tmp_fixtures / "s21" / "healthy-pass.json"
            fixture = json.loads(victim.read_text())
            completed = next(
                event["payload"]
                for event in fixture["replayInputs"]["events"]
                if event["event"] == "timed-test-completed"
            )
            completed["completed"] = False
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any(
                    "timed-test-completed must record completed true" in error
                    for error in errors
                ),
                errors,
            )



    def test_validator_requires_failed_firmware_supply_chain_pins(self):
        cases = (
            (
                "stock-to-vnish-failure.json",
                "pinned-hashcore-version",
                "command-executed",
            ),
            (
                "braiins-restore-failure.json",
                "pinned-tool-metadata",
                "tool-executed",
            ),
        )
        for filename, pin_name, execution_name in cases:
            with self.subTest(fixture=filename):
                with tempfile.TemporaryDirectory() as tmp:
                    tmp_fixtures = self._copy_corpus(tmp)
                    module = self._tmp_validator(tmp_fixtures)
                    victim = tmp_fixtures / "firmware" / filename
                    fixture = json.loads(victim.read_text())
                    events = {
                        event["event"]: event["payload"]
                        for event in fixture["replayInputs"]["events"]
                    }
                    events[pin_name]["pinned"] = False
                    events[pin_name]["toolVersion"] = "unapproved-tool"
                    if execution_name == "command-executed":
                        artifact = events["artifact-hash-verified"]
                        artifact["verified"] = False
                        artifact["artifactHash"] = "sha256:" + "f" * 64
                    else:
                        events[execution_name]["toolVersion"] = (
                            "unapproved-tool"
                        )
                    fixture["sourceHash"] = module.canonical_source_hash(fixture)
                    victim.write_text(json.dumps(fixture, indent=2))
                    errors = module.validate_fixture(victim)
                    self.assertTrue(
                        any(
                            "requires pinned" in error
                            for error in errors
                        ),
                        errors,
                    )

    def test_validator_cross_checks_failed_firmware_classifications(self):
        cases = (
            (
                "stock-to-vnish-failure.json",
                "ambiguous-exit-classification",
                {
                    "classification": "unrelated",
                    "retryable": False,
                    "recoveryEvidenceAvailable": False,
                },
            ),
            (
                "braiins-restore-failure.json",
                "blocked-with-evidence",
                {
                    "blocked": False,
                    "evidenceSaved": False,
                    "result": "PASS",
                },
            ),
        )
        for filename, terminal_name, mutations in cases:
            with self.subTest(fixture=filename):
                with tempfile.TemporaryDirectory() as tmp:
                    tmp_fixtures = self._copy_corpus(tmp)
                    module = self._tmp_validator(tmp_fixtures)
                    victim = tmp_fixtures / "firmware" / filename
                    fixture = json.loads(victim.read_text())
                    terminal = next(
                        event["payload"]
                        for event in fixture["replayInputs"]["events"]
                        if event["event"] == terminal_name
                    )
                    terminal.update(mutations)
                    fixture["sourceHash"] = module.canonical_source_hash(fixture)
                    victim.write_text(json.dumps(fixture, indent=2))
                    errors = module.validate_fixture(victim)
                    self.assertTrue(
                        any(
                            "terminal classification must match" in error
                            for error in errors
                        ),
                        errors,
                    )



    def test_validator_requires_failed_pause_terminal_safety_records(self):
        for mutation in ("remove", "contradict"):
            with self.subTest(mutation=mutation):
                with tempfile.TemporaryDirectory() as tmp:
                    tmp_fixtures = self._copy_corpus(tmp)
                    module = self._tmp_validator(tmp_fixtures)
                    victim = (
                        tmp_fixtures
                        / "control"
                        / "pause-verification-failure.json"
                    )
                    fixture = json.loads(victim.read_text())
                    if mutation == "remove":
                        removed = {
                            "safety-attention-required",
                            "final-pause-not-sent",
                        }
                        fixture["replayInputs"]["events"] = [
                            event
                            for event in fixture["replayInputs"]["events"]
                            if event["event"] not in removed
                        ]
                        fixture["eventOrder"] = [
                            event["event"]
                            for event in fixture["replayInputs"]["events"]
                        ]
                    else:
                        events = {
                            event["event"]: event["payload"]
                            for event in fixture["replayInputs"]["events"]
                        }
                        attention = events["safety-attention-required"]
                        attention["classification"] = "PASS"
                        attention["reason"] = "unrelated"
                        unsent = events["final-pause-not-sent"]
                        unsent["attempted"] = True
                        unsent["verified"] = True
                        unsent["blockedByUnverifiableTarget"] = False
                        unsent["reason"] = "unrelated"
                    fixture["sourceHash"] = module.canonical_source_hash(fixture)
                    victim.write_text(json.dumps(fixture, indent=2))
                    errors = module.validate_fixture(victim)
                    self.assertTrue(
                        any(
                            "incomplete failed-pause contract" in error
                            or "failed-pause terminal safety records" in error
                            for error in errors
                        ),
                        errors,
                    )



    def test_failed_pause_dispatch_ignores_identity_conflict_safety_event(self):
        validator = load_validator()
        path = (
            FIXTURES_DIR
            / "firmware"
            / "post-reboot-identity-mismatch.json"
        )
        errors = validator.validate_fixture(path)
        self.assertFalse(
            any(
                "failed-pause contract" in error
                or "failed-pause terminal safety records" in error
                for error in errors
            ),
            errors,
        )



    def test_validator_requires_blocked_resume_terminal_event(self):
        for mutation in ("remove", "contradict"):
            with self.subTest(mutation=mutation):
                with tempfile.TemporaryDirectory() as tmp:
                    tmp_fixtures = self._copy_corpus(tmp)
                    module = self._tmp_validator(tmp_fixtures)
                    victim = (
                        tmp_fixtures
                        / "control"
                        / "resume-remains-paused.json"
                    )
                    fixture = json.loads(victim.read_text())
                    if mutation == "remove":
                        fixture["replayInputs"]["events"] = [
                            event
                            for event in fixture["replayInputs"]["events"]
                            if event["event"] != "resume-blocked"
                        ]
                        fixture["eventOrder"] = [
                            event["event"]
                            for event in fixture["replayInputs"]["events"]
                        ]
                    else:
                        terminal = next(
                            event["payload"]
                            for event in fixture["replayInputs"]["events"]
                            if event["event"] == "resume-blocked"
                        )
                        terminal["classification"] = "PASS"
                        terminal["reason"] = "unrelated"
                    fixture["sourceHash"] = module.canonical_source_hash(fixture)
                    victim.write_text(json.dumps(fixture, indent=2))
                    errors = module.validate_fixture(victim)
                    self.assertTrue(
                        any(
                            "incomplete blocked resume-control contract" in error
                            or "blocked resume terminal event" in error
                            for error in errors
                        ),
                        errors,
                    )

    def test_validator_requires_timeout_unknown_state_terminal(self):
        for mutation in ("remove", "contradict"):
            with self.subTest(mutation=mutation):
                with tempfile.TemporaryDirectory() as tmp:
                    tmp_fixtures = self._copy_corpus(tmp)
                    module = self._tmp_validator(tmp_fixtures)
                    victim = (
                        tmp_fixtures
                        / "printing"
                        / "accepted-never-completes.json"
                    )
                    fixture = json.loads(victim.read_text())
                    if mutation == "remove":
                        fixture["replayInputs"]["events"] = [
                            event
                            for event in fixture["replayInputs"]["events"]
                            if event["event"] != "unknown-state"
                        ]
                        fixture["eventOrder"] = [
                            event["event"]
                            for event in fixture["replayInputs"]["events"]
                        ]
                    else:
                        terminal = next(
                            event["payload"]
                            for event in fixture["replayInputs"]["events"]
                            if event["event"] == "unknown-state"
                        )
                        terminal["jobNeverCompleted"] = False
                        terminal["neverFalseCompleted"] = False
                        terminal["result"] = "COMPLETED"
                    fixture["sourceHash"] = module.canonical_source_hash(fixture)
                    victim.write_text(json.dumps(fixture, indent=2))
                    errors = module.validate_fixture(victim)
                    self.assertTrue(
                        any(
                            "incomplete print workflow for timeout" in error
                            or "timeout print unknown-state" in error
                            for error in errors
                        ),
                        errors,
                    )

    def test_validator_derives_print_submission_from_raw_acceptance(self):
        cases = (
            ("accepted-never-completes.json", "print-job-submitted"),
            ("completed.json", "print-job-submitted"),
            (
                "manual-after-failure.json",
                "print-job-submitted-automated",
            ),
        )
        for filename, submitted_name in cases:
            with self.subTest(fixture=filename):
                with tempfile.TemporaryDirectory() as tmp:
                    tmp_fixtures = self._copy_corpus(tmp)
                    module = self._tmp_validator(tmp_fixtures)
                    victim = tmp_fixtures / "printing" / filename
                    fixture = json.loads(victim.read_text())
                    submitted = next(
                        event["payload"]
                        for event in fixture["replayInputs"]["events"]
                        if event["event"] == submitted_name
                    )
                    submitted["submitted"] = False
                    fixture["sourceHash"] = module.canonical_source_hash(fixture)
                    victim.write_text(json.dumps(fixture, indent=2))
                    errors = module.validate_fixture(victim)
                    self.assertTrue(
                        any(
                            "print submission and raw accepted response" in error
                            for error in errors
                        ),
                        errors,
                    )



    def test_validator_requires_reboot_before_identity_conflict(self):
        for mutation in ("remove", "contradict"):
            with self.subTest(mutation=mutation):
                with tempfile.TemporaryDirectory() as tmp:
                    tmp_fixtures = self._copy_corpus(tmp)
                    module = self._tmp_validator(tmp_fixtures)
                    victim = (
                        tmp_fixtures
                        / "firmware"
                        / "post-reboot-identity-mismatch.json"
                    )
                    fixture = json.loads(victim.read_text())
                    if mutation == "remove":
                        fixture["replayInputs"]["events"] = [
                            event
                            for event in fixture["replayInputs"]["events"]
                            if event["event"] != "reboot"
                        ]
                        fixture["eventOrder"] = [
                            event["event"]
                            for event in fixture["replayInputs"]["events"]
                        ]
                    else:
                        reboot = next(
                            event["payload"]
                            for event in fixture["replayInputs"]["events"]
                            if event["event"] == "reboot"
                        )
                        reboot["requested"] = False
                        reboot["observed"] = False
                        reboot["passed"] = False
                    fixture["sourceHash"] = module.canonical_source_hash(fixture)
                    victim.write_text(json.dumps(fixture, indent=2))
                    errors = module.validate_fixture(victim)
                    self.assertTrue(
                        any(
                            "incomplete identity-conflict contract" in error
                            or "successful matching reboot transition" in error
                            for error in errors
                        ),
                        errors,
                    )

    def test_validator_derives_unsupported_version_verdict(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = self._copy_corpus(tmp)
            module = self._tmp_validator(tmp_fixtures)
            victim = (
                tmp_fixtures
                / "firmware"
                / "braiins-restore-failure.json"
            )
            fixture = json.loads(victim.read_text())
            unsupported = next(
                event["payload"]
                for event in fixture["replayInputs"]["events"]
                if event["event"] == "unsupported-version"
            )
            unsupported["supported"] = True
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any(
                    "unsupported-version verdict" in error
                    for error in errors
                ),
                errors,
            )

    def test_validator_derives_resume_command_passed_from_acceptance(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = self._copy_corpus(tmp)
            module = self._tmp_validator(tmp_fixtures)
            victim = (
                tmp_fixtures
                / "control"
                / "resume-remains-paused.json"
            )
            fixture = json.loads(victim.read_text())
            command = next(
                event["payload"]
                for event in fixture["replayInputs"]["events"]
                if event["event"] == "resume-command-sent"
            )
            command["passed"] = False
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any(
                    "resume command passed state" in error
                    for error in errors
                ),
                errors,
            )



    def test_validator_derives_failed_pause_command_passed(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = self._copy_corpus(tmp)
            module = self._tmp_validator(tmp_fixtures)
            victim = (
                tmp_fixtures
                / "control"
                / "pause-verification-failure.json"
            )
            fixture = json.loads(victim.read_text())
            command = next(
                event["payload"]
                for event in fixture["replayInputs"]["events"]
                if event["event"] == "pause-command"
            )
            command["passed"] = False
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any(
                    "pause command passed state" in error
                    for error in errors
                ),
                errors,
            )

    def test_validator_cross_checks_versioned_report_generation_metadata(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = self._copy_corpus(tmp)
            module = self._tmp_validator(tmp_fixtures)
            victim = (
                tmp_fixtures
                / "reporting"
                / "versioned-correction.json"
            )
            fixture = json.loads(victim.read_text())
            events = {
                event["event"]: event["payload"]
                for event in fixture["replayInputs"]["events"]
            }
            for name in (
                "original-report-generated",
                "new-immutable-report-generated",
            ):
                events[name]["deterministic"] = False
                events[name]["result"] = "UNKNOWN"
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any(
                    "report generation metadata must match" in error
                    for error in errors
                ),
                errors,
            )

    def test_validator_binds_startup_parser_failure_reasons(self):
        cases = (
            ("dead-hashboard-startup.json", "missing-board-identified"),
            ("failed-asic-chain.json", "chain-failure-detected"),
        )
        for filename, event_name in cases:
            with self.subTest(fixture=filename):
                with tempfile.TemporaryDirectory() as tmp:
                    tmp_fixtures = self._copy_corpus(tmp)
                    module = self._tmp_validator(tmp_fixtures)
                    victim = tmp_fixtures / "s21" / filename
                    fixture = json.loads(victim.read_text())
                    parser_event = next(
                        event["payload"]
                        for event in fixture["replayInputs"]["events"]
                        if event["event"] == event_name
                    )
                    parser_event["failureReason"] = (
                        "unrelated startup diagnosis"
                    )
                    fixture["sourceHash"] = module.canonical_source_hash(fixture)
                    victim.write_text(json.dumps(fixture, indent=2))
                    errors = module.validate_fixture(victim)
                    self.assertTrue(
                        any(
                            "parser failureReason must match" in error
                            for error in errors
                        ),
                        errors,
                    )



    def test_validator_requires_successful_braiins_reboot_observation(self):
        cases = ("missing-event", "contradictory-flags")
        for case in cases:
            with self.subTest(case=case):
                with tempfile.TemporaryDirectory() as tmp:
                    tmp_fixtures = self._copy_corpus(tmp)
                    module = self._tmp_validator(tmp_fixtures)
                    victim = (
                        tmp_fixtures
                        / "firmware"
                        / "braiins-to-stock-success.json"
                    )
                    fixture = json.loads(victim.read_text())
                    if case == "missing-event":
                        fixture["replayInputs"]["events"] = [
                            event
                            for event in fixture["replayInputs"]["events"]
                            if event["event"] != "reboot-observed"
                        ]
                        fixture["eventOrder"].remove("reboot-observed")
                        diagnostic = (
                            "incomplete successful Braiins tool contract; "
                            "missing events: reboot-observed"
                        )
                    else:
                        reboot = next(
                            event["payload"]
                            for event in fixture["replayInputs"]["events"]
                            if event["event"] == "reboot-observed"
                        )
                        reboot["rebootObserved"] = False
                        fixture["normalizedResults"][
                            "rebootObserved"
                        ] = False
                        diagnostic = (
                            "requires an observed positive-duration reboot "
                            "transition"
                        )
                    fixture["sourceHash"] = module.canonical_source_hash(
                        fixture
                    )
                    victim.write_text(json.dumps(fixture, indent=2))
                    errors = module.validate_fixture(victim)
                    self.assertTrue(
                        any(diagnostic in error for error in errors),
                        errors,
                    )

    def test_validator_derives_corrected_report_event_immutability(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = self._copy_corpus(tmp)
            module = self._tmp_validator(tmp_fixtures)
            victim = (
                tmp_fixtures
                / "reporting"
                / "versioned-correction.json"
            )
            fixture = json.loads(victim.read_text())
            corrected = next(
                event["payload"]
                for event in fixture["replayInputs"]["events"]
                if event["event"] == "new-immutable-report-generated"
            )
            corrected["immutable"] = False
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any(
                    "correction event flag newImmutable contradicts" in error
                    for error in errors
                ),
                errors,
            )


    def test_validator_binds_report_stage_results_to_evidence(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = self._copy_corpus(tmp)
            module = self._tmp_validator(tmp_fixtures)
            victim = tmp_fixtures / "reporting" / "pass-and-fail.json"
            fixture = json.loads(victim.read_text())
            events = {
                event["event"]: event["payload"]
                for event in fixture["replayInputs"]["events"]
            }
            events["samples-collected"]["result"] = "FAIL"
            events["pass-report-rendered"]["result"] = "FAIL"
            events["fail-run-frozen"]["result"] = "PASS"
            events["fail-report-rendered"]["result"] = "PASS"
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any(
                    "report stage results must preserve" in error
                    for error in errors
                ),
                errors,
            )

    def test_validator_rejects_short_device_identifier_aliases(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = self._copy_corpus(tmp)
            module = self._tmp_validator(tmp_fixtures)
            victim = tmp_fixtures / "control" / "already-paused.json"
            fixture = json.loads(victim.read_text())
            fixture["sourceClass"] = "sanitized-capture"
            fixture["provenance"]["origin"] = "sanitized-capture"
            fixture["provenance"]["captureHash"] = "a" * 64
            fixture["redacted"] = True
            raw_artifact = fixture["replayInputs"]["rawArtifacts"][0]
            raw_artifact["payload"]["serial"] = "SN-REAL-ABC123"
            raw_artifact["payload"]["mac"] = "MAC-REAL-ABC123"
            raw_artifact["sha256"] = module.canonical_json_hash(
                raw_artifact["payload"]
            )
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            identifier_errors = [
                error for error in errors
                if "device identifier" in error
            ]
            self.assertGreaterEqual(len(identifier_errors), 2, errors)
            self.assertTrue(
                any(
                    ".serial contains prohibited" in error
                    for error in identifier_errors
                ),
                errors,
            )
            self.assertTrue(
                any(
                    ".mac contains prohibited" in error
                    for error in identifier_errors
                ),
                errors,
            )


    def test_validator_rejects_short_credential_and_worker_aliases(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = self._copy_corpus(tmp)
            module = self._tmp_validator(tmp_fixtures)
            victim = tmp_fixtures / "control" / "already-paused.json"
            fixture = json.loads(victim.read_text())
            fixture["sourceClass"] = "sanitized-capture"
            fixture["provenance"]["origin"] = "sanitized-capture"
            fixture["provenance"]["captureHash"] = "b" * 64
            fixture["redacted"] = True
            raw_artifact = fixture["replayInputs"]["rawArtifacts"][0]
            raw_artifact["payload"]["pw"] = "RealPoolPassword123"
            raw_artifact["payload"]["user"] = "account123"
            raw_artifact["payload"]["worker"] = "account123.rig456"
            raw_artifact["sha256"] = module.canonical_json_hash(
                raw_artifact["payload"]
            )
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any(
                    ".pw contains prohibited unredacted credential field"
                    in error
                    for error in errors
                ),
                errors,
            )
            self.assertTrue(
                any(
                    ".user contains prohibited unredacted pool worker or "
                    "username" in error
                    for error in errors
                ),
                errors,
            )
            self.assertTrue(
                any(
                    ".worker contains prohibited unredacted pool worker or "
                    "username" in error
                    for error in errors
                ),
                errors,
            )

    def test_validator_binds_mutation_identity_fields_to_preflight(self):
        cases = (
            ("control", "already-paused.json", "resume-command"),
            (
                "firmware",
                "stock-to-vnish-success.json",
                "command-plan-executed",
            ),
        )
        for directory, filename, event_name in cases:
            with self.subTest(fixture=filename, event=event_name):
                with tempfile.TemporaryDirectory() as tmp:
                    tmp_fixtures = self._copy_corpus(tmp)
                    module = self._tmp_validator(tmp_fixtures)
                    victim = tmp_fixtures / directory / filename
                    fixture = json.loads(victim.read_text())
                    mutation = next(
                        event["payload"]
                        for event in fixture["replayInputs"]["events"]
                        if event["event"] == event_name
                    )
                    mutation["observedIdentity"]["controllerId"] = (
                        "synthetic-unrelated-controller"
                    )
                    mutation["matchingFields"] = ["model"]
                    fixture["sourceHash"] = module.canonical_source_hash(
                        fixture
                    )
                    victim.write_text(json.dumps(fixture, indent=2))
                    errors = module.validate_fixture(victim)
                    self.assertTrue(
                        any(
                            "observed identity and matching fields must match"
                            in error
                            for error in errors
                        ),
                        errors,
                    )

    def test_validator_binds_intermediate_chip_count_projections(self):
        for filename in ("dead-chip.json", "dead-chip-tolerated.json"):
            with self.subTest(fixture=filename):
                with tempfile.TemporaryDirectory() as tmp:
                    tmp_fixtures = self._copy_corpus(tmp)
                    module = self._tmp_validator(tmp_fixtures)
                    victim = tmp_fixtures / "s21" / filename
                    fixture = json.loads(victim.read_text())
                    events = {
                        event["event"]: event["payload"]
                        for event in fixture["replayInputs"]["events"]
                    }
                    mismatch = events["chip-mismatch-identified"]
                    mismatch["actualChipCount"] = 0
                    mismatch["chipCount"] = 0
                    mismatch["boardCount"] = 0
                    mismatch["expectedChipCount"] = 0
                    below = events["one-chain-below-expected"]
                    below["actualChipCount"] = 0
                    below["affectedChain"] = 0
                    below["expectedChipCount"] = 0
                    marginal = events["marginal-chip-indicator"]
                    marginal["chipStatus"] = "healthy"
                    marginal["indicator"] = "unrelated"
                    marginal["thresholdIsProfileData"] = False
                    fixture["sourceHash"] = module.canonical_source_hash(
                        fixture
                    )
                    victim.write_text(json.dumps(fixture, indent=2))
                    errors = module.validate_fixture(victim)
                    for diagnostic in (
                        "chip-mismatch projection contradicts",
                        "one-chain-below-expected projection contradicts",
                        "marginal-chip indicator metadata contradicts",
                    ):
                        self.assertTrue(
                            any(diagnostic in error for error in errors),
                            errors,
                        )


    def test_validator_requires_successful_hashcore_reboot_observation(self):
        cases = ("missing-event", "contradictory-evidence")
        for case in cases:
            with self.subTest(case=case):
                with tempfile.TemporaryDirectory() as tmp:
                    tmp_fixtures = self._copy_corpus(tmp)
                    module = self._tmp_validator(tmp_fixtures)
                    victim = (
                        tmp_fixtures
                        / "firmware"
                        / "stock-to-vnish-success.json"
                    )
                    fixture = json.loads(victim.read_text())
                    if case == "missing-event":
                        fixture["replayInputs"]["events"] = [
                            event
                            for event in fixture["replayInputs"]["events"]
                            if event["event"] != "reboot-observed"
                        ]
                        fixture["eventOrder"].remove("reboot-observed")
                        diagnostic = (
                            "incomplete successful HashCore tool contract; "
                            "missing events: reboot-observed"
                        )
                    else:
                        reboot = next(
                            event["payload"]
                            for event in fixture["replayInputs"]["events"]
                            if event["event"] == "reboot-observed"
                        )
                        reboot["rebootCount"] = 0
                        reboot["downtimeSeconds"] = 0
                        fixture["normalizedResults"][
                            "rebootObserved"
                        ] = False
                        diagnostic = (
                            "HashCore workflow requires an observed "
                            "positive-duration reboot transition"
                        )
                    fixture["sourceHash"] = module.canonical_source_hash(
                        fixture
                    )
                    victim.write_text(json.dumps(fixture, indent=2))
                    errors = module.validate_fixture(victim)
                    self.assertTrue(
                        any(diagnostic in error for error in errors),
                        errors,
                    )

    def test_validator_binds_exact_braiins_input_to_preflight(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = self._copy_corpus(tmp)
            module = self._tmp_validator(tmp_fixtures)
            victim = (
                tmp_fixtures
                / "firmware"
                / "braiins-to-stock-success.json"
            )
            fixture = json.loads(victim.read_text())
            target_input = next(
                event["payload"]
                for event in fixture["replayInputs"]["events"]
                if event["event"] == "exact-braiins-input"
            )
            target_input["targetCount"] = 2
            target_input["inputRecord"]["identity"] = (
                "synthetic-unrelated-miner"
            )
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any(
                    "one exact input record bound to its validated "
                    "preflight identity" in error
                    for error in errors
                ),
                errors,
            )


    def test_validator_binds_failed_braiins_input_to_preflight(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = self._copy_corpus(tmp)
            module = self._tmp_validator(tmp_fixtures)
            victim = (
                tmp_fixtures
                / "firmware"
                / "braiins-restore-failure.json"
            )
            fixture = json.loads(victim.read_text())
            target_input = next(
                event["payload"]
                for event in fixture["replayInputs"]["events"]
                if event["event"] == "braiins-input"
            )
            target_input["targetCount"] = 2
            target_input["inputRecord"]["identity"] = (
                "synthetic-unrelated-miner"
            )
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any(
                    "failed Braiins workflow requires one input record "
                    "bound to its validated preflight identity" in error
                    for error in errors
                ),
                errors,
            )

    def test_validator_derives_stopped_state_verified_verdict(self):
        cases = (
            ("s21", "healthy-pass.json"),
            ("reporting", "pass-and-fail.json"),
        )
        for directory, filename in cases:
            with self.subTest(fixture=filename):
                with tempfile.TemporaryDirectory() as tmp:
                    tmp_fixtures = self._copy_corpus(tmp)
                    module = self._tmp_validator(tmp_fixtures)
                    victim = tmp_fixtures / directory / filename
                    fixture = json.loads(victim.read_text())
                    stopped = next(
                        event["payload"]
                        for event in fixture["replayInputs"]["events"]
                        if event["event"] == "stopped-state-verified"
                    )
                    stopped["stoppedStateVerified"] = False
                    fixture["sourceHash"] = module.canonical_source_hash(
                        fixture
                    )
                    victim.write_text(json.dumps(fixture, indent=2))
                    errors = module.validate_fixture(victim)
                    self.assertTrue(
                        any(
                            "stoppedStateVerified must match raw-backed"
                            in error
                            for error in errors
                        ),
                        errors,
                    )


    def test_validator_binds_versioned_reports_to_originating_profile(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = self._copy_corpus(tmp)
            module = self._tmp_validator(tmp_fixtures)
            victim = (
                tmp_fixtures
                / "reporting"
                / "versioned-correction.json"
            )
            fixture = json.loads(victim.read_text())
            run = next(
                event["payload"]
                for event in fixture["replayInputs"]["events"]
                if event["event"] == "original-run-started"
            )
            run["runId"] = "run-synthetic-unrelated"
            run["profileVersion"] = "profile-synthetic-unrelated"
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any(
                    "report snapshots must retain the originating" in error
                    for error in errors
                ),
                errors,
            )


    def test_validator_binds_preflight_matching_fields_to_raw_identity(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = self._copy_corpus(tmp)
            module = self._tmp_validator(tmp_fixtures)
            victim = tmp_fixtures / "printing" / "completed.json"
            fixture = json.loads(victim.read_text())
            preflight = next(
                event["payload"]
                for event in fixture["replayInputs"]["events"]
                if event["event"] == "final-pause-preflight"
            )
            preflight["matchingFields"] = []
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any(
                    "raw matchingFields does not match normalized "
                    "matchingFields" in error
                    for error in errors
                ),
                errors,
            )

    def test_validator_binds_pass_fail_reports_to_started_run(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = self._copy_corpus(tmp)
            module = self._tmp_validator(tmp_fixtures)
            victim = tmp_fixtures / "reporting" / "pass-and-fail.json"
            fixture = json.loads(victim.read_text())
            started = next(
                event["payload"]
                for event in fixture["replayInputs"]["events"]
                if event["event"] == "run-started"
            )
            started["runId"] = "run-synthetic-unrelated"
            started["profileVersion"] = "profile-synthetic-unrelated"
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any(
                    "PASS report must retain the started runId" in error
                    for error in errors
                ),
                errors,
            )

    def test_validator_rejects_manual_confirmation_on_completed_print(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = self._copy_corpus(tmp)
            module = self._tmp_validator(tmp_fixtures)
            victim = tmp_fixtures / "printing" / "completed.json"
            fixture = json.loads(victim.read_text())
            manual = next(
                event["payload"]
                for event in fixture["replayInputs"]["events"]
                if event["event"] == "manual-confirmation"
            )
            manual["manualConfirmation"] = True
            manual["notRequired"] = False
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any(
                    "completed automated print must preserve manual "
                    "confirmation as false and not required" in error
                    for error in errors
                ),
                errors,
            )


    def test_validator_requires_persisted_identity_conflict_result(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = self._copy_corpus(tmp)
            module = self._tmp_validator(tmp_fixtures)
            victim = (
                tmp_fixtures
                / "firmware"
                / "post-reboot-identity-mismatch.json"
            )
            fixture = json.loads(victim.read_text())
            fixture["replayInputs"]["events"] = [
                event
                for event in fixture["replayInputs"]["events"]
                if event["event"] != "conflicting-result"
            ]
            fixture["eventOrder"].remove("conflicting-result")
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any(
                    "incomplete identity-conflict contract" in error
                    and "conflicting-result" in error
                    for error in errors
                ),
                errors,
            )

    def test_validator_binds_blocked_resume_command_acknowledgement(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = self._copy_corpus(tmp)
            module = self._tmp_validator(tmp_fixtures)
            victim = (
                tmp_fixtures
                / "control"
                / "resume-remains-paused.json"
            )
            fixture = json.loads(victim.read_text())
            command = next(
                event["payload"]
                for event in fixture["replayInputs"]["events"]
                if event["event"] == "resume-command-sent"
            )
            command["resumeAcknowledged"] = False
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any(
                    "control raw resume command acknowledgement" in error
                    for error in errors
                ),
                errors,
            )



    def test_validator_derives_repeated_pause_verified_from_raw_readbacks(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = self._copy_corpus(tmp)
            module = self._tmp_validator(tmp_fixtures)
            victim = (
                tmp_fixtures
                / "control"
                / "resume-remains-paused.json"
            )
            fixture = json.loads(victim.read_text())
            repeated = next(
                event["payload"]
                for event in fixture["replayInputs"]["events"]
                if event["event"] == "repeated-pause-readback"
            )
            repeated["verified"] = False
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any(
                    "control raw repeated pause verified state" in error
                    for error in errors
                ),
                errors,
            )

    def test_validator_preserves_automated_attempt_until_print_timeout(self):
        cases = (
            ("print-job-submitted-automated", "automated", False),
            ("print-job-submitted-automated", "automatedFailed", True),
            ("job-accepted", "automatedFailureOccurred", True),
        )
        for event_name, field, bad_value in cases:
            with self.subTest(event=event_name, field=field):
                with tempfile.TemporaryDirectory() as tmp:
                    tmp_fixtures = self._copy_corpus(tmp)
                    module = self._tmp_validator(tmp_fixtures)
                    victim = (
                        tmp_fixtures
                        / "printing"
                        / "manual-after-failure.json"
                    )
                    fixture = json.loads(victim.read_text())
                    payload = next(
                        event["payload"]
                        for event in fixture["replayInputs"]["events"]
                        if event["event"] == event_name
                    )
                    payload[field] = bad_value
                    fixture["sourceHash"] = module.canonical_source_hash(
                        fixture
                    )
                    victim.write_text(json.dumps(fixture, indent=2))
                    errors = module.validate_fixture(victim)
                    self.assertTrue(
                        any(
                            "initial automated print attempt must remain "
                            "active through raw acceptance" in error
                            for error in errors
                        ),
                        errors,
                    )

    def test_validator_binds_superseded_by_to_corrected_report(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = self._copy_corpus(tmp)
            module = self._tmp_validator(tmp_fixtures)
            victim = (
                tmp_fixtures
                / "reporting"
                / "versioned-correction.json"
            )
            fixture = json.loads(victim.read_text())
            link = next(
                event["payload"]
                for event in fixture["replayInputs"]["events"]
                if event["event"] == "original-linked-superseded"
            )
            link["supersededByReportId"] = "report-synthetic-unrelated"
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any(
                    "supersession link has wrong corrected report" in error
                    for error in errors
                ),
                errors,
            )



    def test_validator_rejects_bare_operational_hostname_fields(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = self._copy_corpus(tmp)
            module = self._tmp_validator(tmp_fixtures)
            victim = tmp_fixtures / "control" / "already-paused.json"
            fixture = json.loads(victim.read_text())
            discovery = next(
                event["payload"]
                for event in fixture["replayInputs"]["events"]
                if event["event"] == "discovery"
            )
            discovery["poolHost"] = "production.poolcompany.com"
            fixture["dataTypes"]["poolHost"] = "string"
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any("operational hostname" in error for error in errors),
                errors,
            )

    def test_validator_rejects_nonportable_json_integers(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = self._copy_corpus(tmp)
            module = self._tmp_validator(tmp_fixtures)
            victim = tmp_fixtures / "control" / "already-paused.json"
            fixture = json.loads(victim.read_text())
            discovery = next(
                event["payload"]
                for event in fixture["replayInputs"]["events"]
                if event["event"] == "discovery"
            )
            discovery["portableIntegerProbe"] = 9007199254740993
            fixture["dataTypes"]["portableIntegerProbe"] = "integer"
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any(
                    "outside the portable exact integer range" in error
                    for error in errors
                ),
                errors,
            )

    def test_validator_requires_raw_final_pause_acknowledgement(self):
        for tamper_target in ("normalized", "raw"):
            with self.subTest(tamper_target=tamper_target):
                with tempfile.TemporaryDirectory() as tmp:
                    tmp_fixtures = self._copy_corpus(tmp)
                    module = self._tmp_validator(tmp_fixtures)
                    victim = tmp_fixtures / "printing" / "completed.json"
                    fixture = json.loads(victim.read_text())
                    pause = next(
                        event["payload"]
                        for event in fixture["replayInputs"]["events"]
                        if event["event"] == "final-pause"
                    )
                    if tamper_target == "normalized":
                        pause["pauseAcknowledged"] = False
                    else:
                        command_ref = pause["rawCommandRefs"][0]
                        command_raw = next(
                            artifact
                            for artifact in fixture["replayInputs"][
                                "rawArtifacts"
                            ]
                            if artifact["ref"] == command_ref
                        )
                        command_raw["payload"]["acknowledged"] = False
                        command_raw["sha256"] = module.canonical_json_hash(
                            command_raw["payload"]
                        )
                    fixture["sourceHash"] = module.canonical_source_hash(
                        fixture
                    )
                    victim.write_text(json.dumps(fixture, indent=2))
                    errors = module.validate_fixture(victim)
                    self.assertTrue(
                        any(
                            "final-pause command acknowledgement" in error
                            for error in errors
                        ),
                        errors,
                    )

    def test_failed_braiins_uses_post_operation_readback(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = self._copy_corpus(tmp)
            module = self._tmp_validator(tmp_fixtures)
            victim = (
                tmp_fixtures
                / "firmware"
                / "braiins-restore-failure.json"
            )
            fixture = json.loads(victim.read_text())
            self.assertNotIn(
                "post-reboot-firmware-mismatch",
                fixture["eventOrder"],
            )
            readback = next(
                event["payload"]
                for event in fixture["replayInputs"]["events"]
                if event["event"] == "post-operation-firmware-readback"
            )
            readback["postOperationMismatch"] = False
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any("post-operation mismatch" in error for error in errors),
                errors,
            )



    def test_validator_derives_failed_hashcore_identity_transition_flags(self):
        cases = (
            ("pre-identity-evidence", "captured"),
            ("post-identity-evidence", "captured"),
            ("post-identity-evidence", "unchanged"),
        )
        for event_name, field in cases:
            with self.subTest(event=event_name, field=field):
                with tempfile.TemporaryDirectory() as tmp:
                    tmp_fixtures = self._copy_corpus(tmp)
                    module = self._tmp_validator(tmp_fixtures)
                    victim = (
                        tmp_fixtures
                        / "firmware"
                        / "stock-to-vnish-failure.json"
                    )
                    fixture = json.loads(victim.read_text())
                    payload = next(
                        event["payload"]
                        for event in fixture["replayInputs"]["events"]
                        if event["event"] == event_name
                    )
                    payload[field] = False
                    fixture["sourceHash"] = module.canonical_source_hash(
                        fixture
                    )
                    victim.write_text(json.dumps(fixture, indent=2))
                    errors = module.validate_fixture(victim)
                    self.assertTrue(
                        any(
                            "captured must derive from its validated "
                            "raw observation" in error
                            or "unchanged must derive from validated "
                            "pre/post identities" in error
                            for error in errors
                        ),
                        errors,
                    )

    def test_validator_requires_persisted_supersession_link_verdict(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = self._copy_corpus(tmp)
            module = self._tmp_validator(tmp_fixtures)
            victim = (
                tmp_fixtures
                / "reporting"
                / "versioned-correction.json"
            )
            fixture = json.loads(victim.read_text())
            link = next(
                event["payload"]
                for event in fixture["replayInputs"]["events"]
                if event["event"] == "original-linked-superseded"
            )
            link["linkPreserved"] = False
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any(
                    "supersession link must persist linkPreserved true"
                    in error
                    for error in errors
                ),
                errors,
            )



    def test_validator_binds_chain_detection_to_raw_topology(self):
        cases = {
            "chainCount": 3,
            "detectedChains": [0, 1],
            "expectedChainCount": 4,
            "failedChain": 2,
        }
        for field, bad_value in cases.items():
            with self.subTest(field=field):
                with tempfile.TemporaryDirectory() as tmp:
                    tmp_fixtures = self._copy_corpus(tmp)
                    module = self._tmp_validator(tmp_fixtures)
                    victim = tmp_fixtures / "s21" / "failed-asic-chain.json"
                    fixture = json.loads(victim.read_text())
                    topology = next(
                        event["payload"]
                        for event in fixture["replayInputs"]["events"]
                        if event["event"] == "chain-detection"
                    )
                    topology[field] = bad_value
                    fixture["sourceHash"] = module.canonical_source_hash(
                        fixture
                    )
                    victim.write_text(json.dumps(fixture, indent=2))
                    errors = module.validate_fixture(victim)
                    self.assertTrue(
                        any(
                            "chain-detection must match the shared raw "
                            "chain topology and failed chain" in error
                            for error in errors
                        ),
                        errors,
                    )

    def test_validator_derives_standalone_preflight_passed_flags(self):
        cases = (
            "stock-to-vnish-success.json",
            "stock-to-vnish-failure.json",
            "post-reboot-identity-mismatch.json",
        )
        for filename in cases:
            with self.subTest(fixture=filename):
                with tempfile.TemporaryDirectory() as tmp:
                    tmp_fixtures = self._copy_corpus(tmp)
                    module = self._tmp_validator(tmp_fixtures)
                    victim = tmp_fixtures / "firmware" / filename
                    fixture = json.loads(victim.read_text())
                    preflight = next(
                        event["payload"]
                        for event in fixture["replayInputs"]["events"]
                        if event["event"] == "preflight-exact-target"
                    )
                    preflight["passed"] = False
                    fixture["sourceHash"] = module.canonical_source_hash(
                        fixture
                    )
                    victim.write_text(json.dumps(fixture, indent=2))
                    errors = module.validate_fixture(victim)
                    self.assertTrue(
                        any(
                            "passed must derive from the raw single "
                            "exact-target comparison" in error
                            for error in errors
                        ),
                        errors,
                    )



    def test_validator_binds_successful_raw_tool_identity(self):
        cases = (
            (
                "stock-to-vnish-success.json",
                "raw-hashcore-success-output-001",
                "version",
            ),
            (
                "stock-to-vnish-success.json",
                "raw-hashcore-success-output-001",
                "buildName",
            ),
            (
                "braiins-to-stock-success.json",
                "raw-braiins-success-output-001",
                "version",
            ),
            (
                "braiins-to-stock-success.json",
                "raw-braiins-success-output-001",
                "name",
            ),
        )
        for filename, raw_ref, field in cases:
            with self.subTest(fixture=filename, field=field):
                with tempfile.TemporaryDirectory() as tmp:
                    tmp_fixtures = self._copy_corpus(tmp)
                    module = self._tmp_validator(tmp_fixtures)
                    victim = tmp_fixtures / "firmware" / filename
                    fixture = json.loads(victim.read_text())
                    raw = next(
                        artifact
                        for artifact in fixture["replayInputs"][
                            "rawArtifacts"
                        ]
                        if artifact["ref"] == raw_ref
                    )
                    raw["payload"]["tool"][field] = "unapproved-tool-value"
                    raw["sha256"] = module.canonical_json_hash(
                        raw["payload"]
                    )
                    fixture["sourceHash"] = module.canonical_source_hash(
                        fixture
                    )
                    victim.write_text(json.dumps(fixture, indent=2))
                    errors = module.validate_fixture(victim)
                    self.assertTrue(
                        any(
                            "successful firmware raw tool identity must "
                            "match the pinned" in error
                            for error in errors
                        ),
                        errors,
                    )

    def test_validator_binds_generation_event_report_ids(self):
        cases = (
            ("original-report-generated", "originalReportId"),
            ("original-report-generated", "newReportId"),
            ("new-immutable-report-generated", "newReportId"),
            ("new-immutable-report-generated", "supersedesReportId"),
        )
        for event_name, field in cases:
            with self.subTest(event=event_name, field=field):
                with tempfile.TemporaryDirectory() as tmp:
                    tmp_fixtures = self._copy_corpus(tmp)
                    module = self._tmp_validator(tmp_fixtures)
                    victim = (
                        tmp_fixtures
                        / "reporting"
                        / "versioned-correction.json"
                    )
                    fixture = json.loads(victim.read_text())
                    generated = next(
                        event["payload"]
                        for event in fixture["replayInputs"]["events"]
                        if event["event"] == event_name
                    )
                    generated[field] = "report-synthetic-unrelated"
                    fixture["sourceHash"] = module.canonical_source_hash(
                        fixture
                    )
                    victim.write_text(json.dumps(fixture, indent=2))
                    errors = module.validate_fixture(victim)
                    self.assertTrue(
                        any(
                            "generation report IDs must match" in error
                            for error in errors
                        ),
                        errors,
                    )

    def test_validator_rejects_vendor_account_credentials(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = self._copy_corpus(tmp)
            module = self._tmp_validator(tmp_fixtures)
            victim = tmp_fixtures / "control" / "already-paused.json"
            fixture = json.loads(victim.read_text())
            discovery = next(
                event["payload"]
                for event in fixture["replayInputs"]["events"]
                if event["event"] == "discovery"
            )
            discovery["account"] = "real-admin-operator"
            fixture["dataTypes"]["account"] = "string"
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any("credential field" in error for error in errors),
                errors,
            )



    def test_validator_derives_initial_firmware_identity_match(self):
        for filename in (
            "stock-to-vnish-success.json",
            "braiins-to-stock-success.json",
        ):
            with self.subTest(fixture=filename):
                with tempfile.TemporaryDirectory() as tmp:
                    tmp_fixtures = self._copy_corpus(tmp)
                    module = self._tmp_validator(tmp_fixtures)
                    victim = tmp_fixtures / "firmware" / filename
                    fixture = json.loads(victim.read_text())
                    identity = next(
                        event["payload"]
                        for event in fixture["replayInputs"]["events"]
                        if event["event"] == "identity-verified"
                    )
                    identity["matchConfirmed"] = False
                    fixture["sourceHash"] = module.canonical_source_hash(
                        fixture
                    )
                    victim.write_text(json.dumps(fixture, indent=2))
                    errors = module.validate_fixture(victim)
                    self.assertTrue(
                        any(
                            "matchConfirmed must derive from the validated "
                            "raw identity match" in error
                            for error in errors
                        ),
                        errors,
                    )

    def test_validator_derives_report_stabilization_health(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = self._copy_corpus(tmp)
            module = self._tmp_validator(tmp_fixtures)
            victim = tmp_fixtures / "reporting" / "pass-and-fail.json"
            fixture = json.loads(victim.read_text())
            completion = next(
                event["payload"]
                for event in fixture["replayInputs"]["events"]
                if event["event"] == "stabilization-completed"
            )
            completion["healthy"] = False
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any(
                    "stabilization-completed healthy must derive" in error
                    for error in errors
                ),
                errors,
            )

    def test_validator_rejects_unbacked_post_transition_hashrate(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = self._copy_corpus(tmp)
            module = self._tmp_validator(tmp_fixtures)
            victim = (
                tmp_fixtures
                / "firmware"
                / "stock-to-vnish-success.json"
            )
            fixture = json.loads(victim.read_text())
            final = next(
                event["payload"]
                for event in fixture["replayInputs"]["events"]
                if event["event"] == "final-verification"
            )
            final["postTransitionHashrate"] = "arbitrary"
            fixture["normalizedResults"]["postTransitionHashrate"] = (
                "arbitrary"
            )
            fixture["dataTypes"]["postTransitionHashrate"] = "string"
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any(
                    "post-transition hashrate must be omitted" in error
                    for error in errors
                ),
                errors,
            )



    def test_report_validator_ignores_non_report_stabilization(self):
        module = load_validator()
        victim = FIXTURES_DIR / "s21" / "healthy-pass.json"
        fixture = json.loads(victim.read_text())
        errors = module.validate_report_source_raw_evidence(
            fixture,
            "s21/healthy-pass.json",
        )
        self.assertEqual(errors, [])



    def test_validator_scans_nested_capture_hash_fields(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = self._copy_corpus(tmp)
            module = self._tmp_validator(tmp_fixtures)
            victim = tmp_fixtures / "control" / "already-paused.json"
            fixture = json.loads(victim.read_text())
            raw = fixture["replayInputs"]["rawArtifacts"][0]
            raw["payload"]["captureHash"] = (
                "https://admin:secret@production.poolcompany.com/private"
            )
            raw["sha256"] = module.canonical_json_hash(raw["payload"])
            fixture["dataTypes"]["captureHash"] = "string"
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any("URL credentials" in error for error in errors),
                errors,
            )

    def test_validator_cross_checks_every_firmware_readback_projection(self):
        cases = {
            "buildName": "tampered-build",
            "firmwareVersion": "tampered-version",
        }
        for field, value in cases.items():
            with self.subTest(field=field):
                with tempfile.TemporaryDirectory() as tmp:
                    tmp_fixtures = self._copy_corpus(tmp)
                    module = self._tmp_validator(tmp_fixtures)
                    victim = (
                        tmp_fixtures
                        / "firmware"
                        / "braiins-to-stock-success.json"
                    )
                    fixture = json.loads(victim.read_text())
                    readback = next(
                        event["payload"]
                        for event in fixture["replayInputs"]["events"]
                        if event["event"] == "stock-firmware-readback"
                    )
                    readback[field] = value
                    fixture["sourceHash"] = module.canonical_source_hash(
                        fixture
                    )
                    victim.write_text(json.dumps(fixture, indent=2))
                    errors = module.validate_fixture(victim)
                    self.assertTrue(
                        any(
                            f"firmware readback {field} does not match raw"
                            in error
                            for error in errors
                        ),
                        errors,
                    )

    def test_validator_binds_healthy_stopped_state_summaries(self):
        cases = {
            "averageHashrate": "1 TH/s",
            "averagePower": "1 W",
            "finalHashrate": "2 TH/s",
            "finalPower": "2 W",
            "finalTemperature": "1 C",
            "maximumTemperature": "2 C",
            "shareCount": 1,
            "boardCount": 2,
            "chipCount": 323,
            "firmwareVersion": "tampered-version",
            "poolUrl": "stratum+tcp://other.invalid:3333",
            "workerName": "other-worker",
        }
        for field, value in cases.items():
            with self.subTest(field=field):
                with tempfile.TemporaryDirectory() as tmp:
                    tmp_fixtures = self._copy_corpus(tmp)
                    module = self._tmp_validator(tmp_fixtures)
                    victim = tmp_fixtures / "s21" / "healthy-pass.json"
                    fixture = json.loads(victim.read_text())
                    stopped = next(
                        event["payload"]
                        for event in fixture["replayInputs"]["events"]
                        if event["event"] == "stopped-state-verified"
                    )
                    stopped[field] = value
                    fixture["sourceHash"] = module.canonical_source_hash(
                        fixture
                    )
                    victim.write_text(json.dumps(fixture, indent=2))
                    errors = module.validate_fixture(victim)
                    self.assertTrue(
                        any(
                            "stopped-state" in error
                            and "summary" in error
                            for error in errors
                        ),
                        errors,
                    )

    def test_validator_derives_rediscovery_reachability(self):
        for filename in (
            "braiins-to-stock-success.json",
            "post-reboot-identity-mismatch.json",
        ):
            with self.subTest(fixture=filename):
                with tempfile.TemporaryDirectory() as tmp:
                    tmp_fixtures = self._copy_corpus(tmp)
                    module = self._tmp_validator(tmp_fixtures)
                    victim = tmp_fixtures / "firmware" / filename
                    fixture = json.loads(victim.read_text())
                    rediscovery = next(
                        event["payload"]
                        for event in fixture["replayInputs"]["events"]
                        if event["event"] == "rediscovery"
                    )
                    rediscovery["reachable"] = False
                    fixture["sourceHash"] = module.canonical_source_hash(
                        fixture
                    )
                    victim.write_text(json.dumps(fixture, indent=2))
                    errors = module.validate_fixture(victim)
                    self.assertTrue(
                        any(
                            "rediscovery reachable must derive from the "
                            "validated raw identity capture" in error
                            for error in errors
                        ),
                        errors,
                    )

    def test_validator_rejects_vendor_pass_credentials(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = self._copy_corpus(tmp)
            module = self._tmp_validator(tmp_fixtures)
            victim = tmp_fixtures / "control" / "already-paused.json"
            fixture = json.loads(victim.read_text())
            artifact = fixture["replayInputs"]["rawArtifacts"][0]
            artifact["payload"]["pass"] = "real-device-password"
            artifact["sha256"] = module.canonical_json_hash(
                artifact["payload"]
            )
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any("credential field" in error for error in errors),
                errors,
            )

    def test_validator_rejects_delimiter_free_mac_key_values(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = self._copy_corpus(tmp)
            module = self._tmp_validator(tmp_fixtures)
            victim = tmp_fixtures / "control" / "already-paused.json"
            fixture = json.loads(victim.read_text())
            artifact = fixture["replayInputs"]["rawArtifacts"][0]
            artifact["payload"]["mac_key"] = "aabbccddeeff"
            artifact["sha256"] = module.canonical_json_hash(
                artifact["payload"]
            )
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any("MAC address" in error for error in errors),
                errors,
            )

    def test_validator_binds_rediscovery_to_raw_reachability(self):
        for filename in (
            "braiins-to-stock-success.json",
            "post-reboot-identity-mismatch.json",
        ):
            with self.subTest(fixture=filename):
                with tempfile.TemporaryDirectory() as tmp:
                    tmp_fixtures = self._copy_corpus(tmp)
                    module = self._tmp_validator(tmp_fixtures)
                    victim = tmp_fixtures / "firmware" / filename
                    fixture = json.loads(victim.read_text())
                    rediscovery = next(
                        event["payload"]
                        for event in fixture["replayInputs"]["events"]
                        if event["event"] == "rediscovery"
                    )
                    raw_ref = rediscovery["rawObservationRefs"][0]
                    artifact = next(
                        artifact
                        for artifact in fixture["replayInputs"][
                            "rawArtifacts"
                        ]
                        if artifact["ref"] == raw_ref
                    )
                    raw_record = artifact["payload"].get(
                        "discovery", artifact["payload"]
                    )
                    raw_record["reachable"] = False
                    artifact["sha256"] = module.canonical_json_hash(
                        artifact["payload"]
                    )
                    fixture["sourceHash"] = module.canonical_source_hash(
                        fixture
                    )
                    victim.write_text(json.dumps(fixture, indent=2))
                    errors = module.validate_fixture(victim)
                    self.assertTrue(
                        any(
                            "rediscovery reachable must derive from the "
                            "validated raw identity capture" in error
                            for error in errors
                        ),
                        errors,
                    )

    def test_validator_scans_sensitive_dictionary_member_names(self):
        cases = {
            "10.23.45.67": "operational IP address",
            "aabbccddeeff": "MAC address",
            "https://production.poolcompany.com/private": (
                "private or operational URL"
            ),
        }
        for member_name, category in cases.items():
            with self.subTest(member_name=member_name):
                with tempfile.TemporaryDirectory() as tmp:
                    tmp_fixtures = self._copy_corpus(tmp)
                    module = self._tmp_validator(tmp_fixtures)
                    victim = (
                        tmp_fixtures / "control" / "already-paused.json"
                    )
                    fixture = json.loads(victim.read_text())
                    artifact = fixture["replayInputs"]["rawArtifacts"][0]
                    artifact["payload"]["deviceMap"] = {
                        member_name: {"state": "ready"}
                    }
                    artifact["sha256"] = module.canonical_json_hash(
                        artifact["payload"]
                    )
                    fixture["dataTypes"]["deviceMap"] = "object"
                    fixture["dataTypes"][member_name] = "object"
                    fixture["dataTypes"]["state"] = "string"
                    fixture["sourceHash"] = module.canonical_source_hash(
                        fixture
                    )
                    victim.write_text(json.dumps(fixture, indent=2))
                    errors = module.validate_fixture(victim)
                    self.assertTrue(
                        any(
                            "<member-name> contains prohibited unredacted "
                            f"{category}" in error
                            for error in errors
                        ),
                        errors,
                    )

    def test_validator_binds_print_timeout_duration_to_timeline(self):
        cases = (
            ("accepted-never-completes.json", "bounded-timeout"),
            ("manual-after-failure.json", "automated-failure-timeout"),
        )
        for filename, timeout_name in cases:
            with self.subTest(fixture=filename):
                with tempfile.TemporaryDirectory() as tmp:
                    tmp_fixtures = self._copy_corpus(tmp)
                    module = self._tmp_validator(tmp_fixtures)
                    victim = tmp_fixtures / "printing" / filename
                    fixture = json.loads(victim.read_text())
                    timeout = next(
                        event["payload"]
                        for event in fixture["replayInputs"]["events"]
                        if event["event"] == timeout_name
                    )
                    raw_ref = timeout["rawObservationRefs"][0]
                    artifact = next(
                        artifact
                        for artifact in fixture["replayInputs"][
                            "rawArtifacts"
                        ]
                        if artifact["ref"] == raw_ref
                    )
                    timeout["timeoutAfterSeconds"] = 999999
                    artifact["payload"]["responses"][-1][
                        "afterSeconds"
                    ] = 999999
                    artifact["sha256"] = module.canonical_json_hash(
                        artifact["payload"]
                    )
                    fixture["sourceHash"] = module.canonical_source_hash(
                        fixture
                    )
                    victim.write_text(json.dumps(fixture, indent=2))
                    errors = module.validate_fixture(victim)
                    self.assertTrue(
                        any(
                            "print timeout duration must match the replay "
                            "timeline" in error
                            for error in errors
                        ),
                        errors,
                    )

    def test_validator_rejects_internal_placeholder_marker_substrings(self):
        cases = {
            "password": (
                "production-example-password",
                "credential field",
            ),
            "host": (
                "prod-example-mining.com",
                "operational hostname",
            ),
        }
        for field, (value, category) in cases.items():
            with self.subTest(field=field):
                with tempfile.TemporaryDirectory() as tmp:
                    tmp_fixtures = self._copy_corpus(tmp)
                    module = self._tmp_validator(tmp_fixtures)
                    victim = (
                        tmp_fixtures / "control" / "already-paused.json"
                    )
                    fixture = json.loads(victim.read_text())
                    artifact = fixture["replayInputs"]["rawArtifacts"][0]
                    artifact["payload"][field] = value
                    artifact["sha256"] = module.canonical_json_hash(
                        artifact["payload"]
                    )
                    fixture["dataTypes"][field] = "string"
                    fixture["sourceHash"] = module.canonical_source_hash(
                        fixture
                    )
                    victim.write_text(json.dumps(fixture, indent=2))
                    errors = module.validate_fixture(victim)
                    self.assertTrue(
                        any(category in error for error in errors),
                        errors,
                    )

    def test_validator_distinguishes_artifact_filenames_from_hosts(self):
        module = load_validator()
        safe = {
            "ref": (
                "evidence/run-synthetic-201/"
                "samples-collected.json"
            )
        }
        self.assertEqual(
            module.validate_redacted_content(safe, "safe-artifact"),
            [],
        )
        leaked_host = {
            "ref": (
                "evidence/prod-example-mining.com/"
                "samples-collected.json"
            )
        }
        errors = module.validate_redacted_content(
            leaked_host,
            "leaked-host",
        )
        self.assertTrue(
            any("operational hostname" in error for error in errors),
            errors,
        )

    def test_validator_rejects_cookie_and_session_credentials(self):
        module = load_validator()
        cases = (
            {"cookie": "sessionid=abc123"},
            {"setCookie": "auth=abc123"},
            {"session_id": "abc123"},
            {"session": {"id": "abc123"}},
            {"log": "cookie=sessionid=abc123"},
            {"url": "https://pool.invalid/?session_id=abc123"},
        )
        for fixture in cases:
            with self.subTest(fixture=fixture):
                errors = module.validate_redacted_content(
                    fixture,
                    "session-credential-case",
                )
                self.assertTrue(
                    any("credential" in error for error in errors),
                    errors,
                )
                self.assertNotIn("abc123", "\\n".join(errors))
        self.assertEqual(
            module.validate_redacted_content(
                {"cookie": "synthetic-cookie"},
                "synthetic-cookie-case",
            ),
            [],
        )

    def test_validator_rejects_schemeless_pool_endpoints(self):
        module = load_validator()
        cases = (
            {"pool": "private-pool:3333"},
            {"poolUrl": "private-pool:3333"},
            {"pools": ["private-pool:3333"]},
            {"poolUrls": ["private-pool:3333"]},
        )
        for fixture in cases:
            with self.subTest(fixture=fixture):
                errors = module.validate_redacted_content(
                    fixture,
                    "schemeless-pool-case",
                )
                self.assertTrue(
                    any("operational address" in error for error in errors),
                    errors,
                )
                self.assertNotIn("private-pool", "\n".join(errors))
        self.assertEqual(
            module.validate_redacted_content(
                {
                    "poolUrl": (
                        "stratum+tcp://synthetic-pool.invalid:3333"
                    )
                },
                "safe-pool-case",
            ),
            [],
        )

    def test_validator_rejects_customer_phone_data(self):
        module = load_validator()
        cases = (
            {"phone": "+1 (415) 555-0199"},
            {"phoneNumber": "4155550199"},
            {"phone": 4155550199},
            {"contact": "Call +1 (415) 555-0199"},
        )
        for fixture in cases:
            with self.subTest(fixture=fixture):
                errors = module.validate_redacted_content(
                    fixture,
                    "customer-phone-case",
                )
                self.assertTrue(
                    any(
                        "customer" in error and "phone" in error
                        for error in errors
                    ),
                    errors,
                )
                self.assertNotIn("415", "\n".join(errors))
        self.assertEqual(
            module.validate_redacted_content(
                {"phone": "synthetic-phone"},
                "safe-phone-case",
            ),
            [],
        )

    def test_validator_rejects_customer_owner_aliases(self):
        module = load_validator()
        cases = (
            {"owner": "Alice Smith"},
            {"correctedOwner": "Alice Smith"},
            {"correctedOwner": 12345},
            {"log": "correctedOwner=Alice_Smith"},
        )
        for fixture in cases:
            with self.subTest(fixture=fixture):
                errors = module.validate_redacted_content(
                    fixture,
                    "customer-owner-case",
                )
                self.assertTrue(
                    any("customer" in error for error in errors),
                    errors,
                )
                self.assertNotIn("Alice", "\n".join(errors))
        for safe_fixture in (
            {"leaseOwner": "internal-workflow-owner"},
            {"owner": "unassigned"},
            {"content": "Owner: (unassigned)"},
        ):
            self.assertEqual(
                module.validate_redacted_content(
                    safe_fixture,
                    "safe-owner-case",
                ),
                [],
            )

    def test_validator_binds_healthy_terminal_status_to_stopped_state(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = self._copy_corpus(tmp)
            module = self._tmp_validator(tmp_fixtures)
            victim = tmp_fixtures / "s21" / "healthy-pass.json"
            fixture = json.loads(victim.read_text())
            fixture["normalizedResults"]["status"] = "miner still hashing"
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any(
                    "normalized terminal status must derive" in error
                    for error in errors
                ),
                errors,
            )

    def test_validator_rejects_lone_unicode_surrogates(self):
        module = load_validator()
        for codepoint in range(0xD800, 0xE000):
            with self.subTest(codepoint=codepoint):
                with self.assertRaises(ValueError) as caught:
                    module.reject_non_scalar_unicode({"nested": ["prefix" + chr(codepoint) + "suffix"]})
                self.assertEqual(
                    str(caught.exception),
                    "non-scalar Unicode surrogate in JSON string at $.nested[0]",
                )
        with self.assertRaises(ValueError) as caught:
            module.reject_non_scalar_unicode({"\udfff": "safe value"})
        self.assertEqual(
            str(caught.exception),
            "non-scalar Unicode surrogate in JSON string at $.<member-name>",
        )
        module.reject_non_scalar_unicode({"": ["", "\x00", "\ud7ff", "\ue000", "\U00010000", "\U0010ffff"]})
        module.reject_non_scalar_unicode(json.loads('"\\ud800\\udc00"'))
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = self._copy_corpus(tmp)
            module = self._tmp_validator(tmp_fixtures)
            victim = tmp_fixtures / "control" / "already-paused.json"
            source = victim.read_text().replace(
                '"relativeTiming": "',
                '"relativeTiming": "\\ud800',
                1,
            )
            victim.write_text(source)
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any(
                    "non-scalar Unicode surrogate" in error
                    for error in errors
                ),
                errors,
            )

    def test_validator_binds_normalized_braiins_tool_identity(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = self._copy_corpus(tmp)
            module = self._tmp_validator(tmp_fixtures)
            victim = (
                tmp_fixtures
                / "firmware"
                / "braiins-to-stock-success.json"
            )
            fixture = json.loads(victim.read_text())
            fixture["normalizedResults"]["toolUsed"] = "HashCore Toolkit"
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any(
                    "normalized successful Braiins toolUsed must "
                    "derive"
                    in error
                    for error in errors
                ),
                errors,
            )

    def test_validator_binds_failed_pause_evidence_leases(self):
        evidence_names = (
            "pause-acknowledged",
            "post-pause-readback",
            "non-zero-hashrate",
            "non-zero-power",
            "loss-of-reachability",
        )
        for event_name in evidence_names:
            for field in ("minerLeaseId", "slotLeaseId"):
                with self.subTest(event=event_name, field=field):
                    with tempfile.TemporaryDirectory() as tmp:
                        tmp_fixtures = self._copy_corpus(tmp)
                        module = self._tmp_validator(tmp_fixtures)
                        victim = (
                            tmp_fixtures
                            / "control"
                            / "pause-verification-failure.json"
                        )
                        fixture = json.loads(victim.read_text())
                        evidence = next(
                            event["payload"]
                            for event in fixture["replayInputs"]["events"]
                            if event["event"] == event_name
                        )
                        evidence[field] = "synthetic-unrelated-lease"
                        fixture["sourceHash"] = (
                            module.canonical_source_hash(fixture)
                        )
                        victim.write_text(json.dumps(fixture, indent=2))
                        errors = module.validate_fixture(victim)
                        self.assertTrue(
                            any(
                                "failed-pause acknowledgement and safety "
                                "evidence lease IDs must match" in error
                                for error in errors
                            ),
                            errors,
                        )

    def test_canonical_number_encoding_is_cross_runtime_stable(self):
        module = load_validator()
        encoded = module.canonical_json_encode(
            {
                "small": 1e-7,
                "negativeZero": -0.0,
                "large": 1e20,
                "integral": 1.0,
            }
        )
        self.assertEqual(
            encoded,
            (
                '{"integral":1,'
                '"large":100000000000000000000,'
                '"negativeZero":0,'
                '"small":0.0000001}'
            ),
        )
        self.assertNotRegex(encoded, r"(?<=\\d)[eE][+-]?\\d")
        self.assertNotIn("-0.0", encoded)
        self.assertEqual(
            module.canonical_json_number(120.0),
            "120",
        )

    def test_canonical_json_orders_keys_by_utf16_code_units(self):
        module = load_validator()
        astral_key = "\U0001F600"
        bmp_key = "\uE000"
        encoded = module.canonical_json_encode(
            {bmp_key: "bmp", astral_key: "astral"}
        )
        self.assertLess(
            encoded.index(module.canonical_json_encode(astral_key)),
            encoded.index(module.canonical_json_encode(bmp_key)),
        )

    def test_validator_dispatches_required_print_contract_by_identity(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = self._copy_corpus(tmp)
            module = self._tmp_validator(tmp_fixtures)
            victim = tmp_fixtures / "printing" / "completed.json"
            fixture = json.loads(victim.read_text())
            fixture["eventOrder"] = ["report-version-selected"]
            fixture["replayInputs"]["events"] = [
                event
                for event in fixture["replayInputs"]["events"]
                if event["event"] == "report-version-selected"
            ]
            fixture["replayInputs"]["rawArtifacts"] = []
            fixture["expectedResult"] = "BLOCKED"
            fixture["normalizedResults"]["result"] = "BLOCKED"
            fixture["normalizedResults"]["pass"] = False
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any(
                    "incomplete print workflow" in error
                    and "submission" in error
                    for error in errors
                ),
                errors,
            )

    def test_validator_dispatches_healthy_contract_from_declared_oracle(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = self._copy_corpus(tmp)
            module = self._tmp_validator(tmp_fixtures)
            victim = tmp_fixtures / "s21" / "healthy-pass.json"
            fixture = json.loads(victim.read_text())
            fixture["name"] = "s21/copied-healthy-pass"
            fixture["eventOrder"] = ["discovery"]
            fixture["replayInputs"]["events"] = [
                event
                for event in fixture["replayInputs"]["events"]
                if event["event"] == "discovery"
            ]
            fixture["replayInputs"]["rawArtifacts"] = []
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any(
                    "incomplete healthy evaluation contract" in error
                    and "pool-applied" in error
                    and "timed-test-completed" in error
                    and "final-pause" in error
                    and "stopped-state-verified" in error
                    for error in errors
                ),
                errors,
            )
            self.assertTrue(
                any(
                    "incomplete healthy sample contract" in error
                    for error in errors
                ),
                errors,
            )
            self.assertTrue(
                any(
                    "incomplete healthy setup contract" in error
                    for error in errors
                ),
                errors,
            )

    def test_validator_allows_read_only_power_observations(self):
        module = load_validator()
        fixture = {
            "replayInputs": {
                "events": [
                    {"event": "non-zero-power", "payload": {}},
                    {"event": "no-rise-in-power", "payload": {}},
                ]
            }
        }
        self.assertEqual(
            module.validate_mutation_classification(
                fixture,
                "power-observation-case",
            ),
            [],
        )

    def test_validator_rejects_private_key_fields_and_material(self):
        module = load_validator()
        cases = (
            (
                {"privateKey": "live-private-key-material"},
                "credential field",
            ),
            (
                {"sshKey": "live-ssh-key-material"},
                "credential field",
            ),
            (
                {"log": "ssh_key=live-private-key-material"},
                "credential",
            ),
            (
                {
                    "payload": (
                        "-----BEGIN OPENSSH PRIVATE KEY-----\n"
                        "live-key-body\n"
                        "-----END OPENSSH PRIVATE KEY-----"
                    )
                },
                "private key material",
            ),
        )
        for fixture, category in cases:
            with self.subTest(category=category, fixture=fixture):
                errors = module.validate_redacted_content(
                    fixture,
                    "private-key-case",
                )
                self.assertTrue(
                    any(category in error for error in errors),
                    errors,
                )
                self.assertNotIn("live-key", "\n".join(errors))

    def test_validator_rejects_structured_bearer_credentials(self):
        module = load_validator()
        cases = (
            {"bearer": "production-token"},
            {"bearer": 123456},
            {"bearer": {"value": "production-token"}},
            {"bearer": ["production-token"]},
            {"bearer": None},
        )
        for fixture in cases:
            with self.subTest(fixture=fixture):
                errors = module.validate_redacted_content(
                    fixture,
                    "bearer-credential-case",
                )
                self.assertTrue(
                    any("credential field" in error for error in errors),
                    errors,
                )
                self.assertNotIn("production-token", "\n".join(errors))

    def test_validator_scans_short_credentials_in_log_strings(self):
        module = load_validator()
        for alias in ("pw", "pass", "account"):
            with self.subTest(alias=alias):
                errors = module.validate_redacted_content(
                    {"log": f"{alias}=real-device-password"},
                    "vendor-log",
                )
                self.assertTrue(
                    any("credential" in error for error in errors),
                    errors,
                )
        self.assertEqual(
            module.validate_redacted_content(
                {"log": "pw=synthetic-password"},
                "placeholder-log",
            ),
            [],
        )

    def test_validator_excludes_only_root_metadata_files(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = self._copy_corpus(tmp)
            module = self._tmp_validator(tmp_fixtures)
            victim = tmp_fixtures / "control" / "manifest.json"
            victim.write_text(
                json.dumps(
                    {
                        "password": "real-device-password",
                        "host": "prod-mining.example.com",
                    },
                    indent=2,
                )
            )
            errors, checked = module.validate_corpus()
            self.assertEqual(checked, 20)
            self.assertTrue(
                any(
                    "control/manifest.json" in error
                    and (
                        "credential" in error
                        or "operational hostname" in error
                    )
                    for error in errors
                ),
                errors,
            )

    def test_validator_binds_failed_pause_command_name(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = self._copy_corpus(tmp)
            module = self._tmp_validator(tmp_fixtures)
            victim = (
                tmp_fixtures
                / "control"
                / "pause-verification-failure.json"
            )
            fixture = json.loads(victim.read_text())
            command = next(
                event["payload"]
                for event in fixture["replayInputs"]["events"]
                if event["event"] == "pause-command"
            )
            command["command"] = "resume"
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any(
                    "failed-pause raw pause command name" in error
                    for error in errors
                ),
                errors,
            )

    def test_validator_binds_all_stopped_state_temperatures(self):
        cases = (
            ("reporting", "pass-and-fail.json"),
            ("s21", "dead-fan-startup.json"),
            ("s21", "healthy-pass.json"),
        )
        for category, filename in cases:
            with self.subTest(fixture=filename):
                with tempfile.TemporaryDirectory() as tmp:
                    tmp_fixtures = self._copy_corpus(tmp)
                    module = self._tmp_validator(tmp_fixtures)
                    victim = tmp_fixtures / category / filename
                    fixture = json.loads(victim.read_text())
                    stopped = next(
                        event["payload"]
                        for event in fixture["replayInputs"]["events"]
                        if event["event"] == "stopped-state-verified"
                    )
                    stopped["temperature"] += 1
                    fixture["sourceHash"] = module.canonical_source_hash(
                        fixture
                    )
                    victim.write_text(json.dumps(fixture, indent=2))
                    errors = module.validate_fixture(victim)
                    self.assertTrue(
                        any(
                            "raw minerStatus.temperature does not match"
                            in error
                            for error in errors
                        ),
                        errors,
                    )

    def test_validator_binds_chain_failure_expected_count(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = self._copy_corpus(tmp)
            module = self._tmp_validator(tmp_fixtures)
            victim = tmp_fixtures / "s21" / "failed-asic-chain.json"
            fixture = json.loads(victim.read_text())
            detected = next(
                event["payload"]
                for event in fixture["replayInputs"]["events"]
                if event["event"] == "chain-failure-detected"
            )
            detected["expectedChainCount"] = 4
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any(
                    "chain-failure-detected expectedChainCount" in error
                    and "shared raw chain topology" in error
                    for error in errors
                ),
                errors,
            )


    def test_validator_binds_healthy_profile_rules_to_versioned_snapshot(self):
        for rewrite_snapshot in (False, True):
            with self.subTest(rewrite_snapshot=rewrite_snapshot):
                with tempfile.TemporaryDirectory() as tmp:
                    tmp_fixtures = self._copy_corpus(tmp)
                    module = self._tmp_validator(tmp_fixtures)
                    victim = tmp_fixtures / "s21" / "healthy-pass.json"
                    fixture = json.loads(victim.read_text())
                    completion = next(
                        event["payload"]
                        for event in fixture["replayInputs"]["events"]
                        if event["event"] == "timed-test-completed"
                    )
                    completion["evaluationRules"][
                        "maximumAllowedTemperatureC"
                    ] = 76
                    if rewrite_snapshot:
                        profile = next(
                            artifact
                            for artifact in fixture["replayInputs"][
                                "rawArtifacts"
                            ]
                            if artifact["ref"]
                            == "raw-profile-synthetic-1"
                        )
                        profile["payload"]["evaluationRules"][
                            "maximumAllowedTemperatureC"
                        ] = 76
                        profile["sha256"] = module.canonical_json_hash(
                            profile["payload"]
                        )
                    fixture["sourceHash"] = module.canonical_source_hash(
                        fixture
                    )
                    victim.write_text(json.dumps(fixture, indent=2))
                    errors = module.validate_fixture(victim)
                    expected = (
                        "pinned profile version"
                        if rewrite_snapshot
                        else "versioned profile snapshot"
                    )
                    self.assertTrue(
                        any(expected in error for error in errors),
                        errors,
                    )

    def test_validator_binds_healthy_setup_readbacks_to_leases(self):
        cases = (
            ("pool-readback-verified", "minerLeaseId"),
            ("pool-readback-verified", "slotLeaseId"),
            ("settings-readback-verified", "minerLeaseId"),
            ("settings-readback-verified", "slotLeaseId"),
        )
        for event_name, field in cases:
            with self.subTest(event=event_name, field=field):
                with tempfile.TemporaryDirectory() as tmp:
                    tmp_fixtures = self._copy_corpus(tmp)
                    module = self._tmp_validator(tmp_fixtures)
                    victim = tmp_fixtures / "s21" / "healthy-pass.json"
                    fixture = json.loads(victim.read_text())
                    readback = next(
                        event["payload"]
                        for event in fixture["replayInputs"]["events"]
                        if event["event"] == event_name
                    )
                    readback[field] = "synthetic-unrelated-lease"
                    fixture["sourceHash"] = module.canonical_source_hash(
                        fixture
                    )
                    victim.write_text(json.dumps(fixture, indent=2))
                    errors = module.validate_fixture(victim)
                    self.assertTrue(
                        any(
                            "readback lease IDs must match" in error
                            for error in errors
                        ),
                        errors,
                    )


    def test_validator_scans_auth_used_credentials_but_allows_status(self):
        cases = (
            ("operator/actual-secret", True),
            ("none", False),
        )
        for value, prohibited in cases:
            with self.subTest(value=value):
                with tempfile.TemporaryDirectory() as tmp:
                    tmp_fixtures = self._copy_corpus(tmp)
                    module = self._tmp_validator(tmp_fixtures)
                    victim = tmp_fixtures / "control" / "already-paused.json"
                    fixture = json.loads(victim.read_text())
                    fixture["sourceClass"] = "sanitized-capture"
                    fixture["provenance"]["origin"] = "sanitized-capture"
                    fixture["provenance"]["captureHash"] = "c" * 64
                    fixture["redacted"] = True
                    artifact = fixture["replayInputs"]["rawArtifacts"][0]
                    artifact["payload"]["auth_used"] = value
                    artifact["sha256"] = module.canonical_json_hash(
                        artifact["payload"]
                    )
                    fixture["sourceHash"] = module.canonical_source_hash(
                        fixture
                    )
                    victim.write_text(json.dumps(fixture, indent=2))
                    errors = module.validate_fixture(victim)
                    auth_errors = [
                        error for error in errors
                        if ".auth_used contains prohibited unredacted "
                        "credential field" in error
                    ]
                    self.assertEqual(bool(auth_errors), prohibited, errors)

    def test_validator_rejects_preassigned_print_submission_job_ids(self):
        cases = (
            ("accepted-never-completes.json", "print-job-submitted"),
            ("completed.json", "print-job-submitted"),
            (
                "manual-after-failure.json",
                "print-job-submitted-automated",
            ),
        )
        for filename, event_name in cases:
            with self.subTest(fixture=filename):
                with tempfile.TemporaryDirectory() as tmp:
                    tmp_fixtures = self._copy_corpus(tmp)
                    module = self._tmp_validator(tmp_fixtures)
                    victim = tmp_fixtures / "printing" / filename
                    fixture = json.loads(victim.read_text())
                    submission = next(
                        event["payload"]
                        for event in fixture["replayInputs"]["events"]
                        if event["event"] == event_name
                    )
                    submission["externalJobId"] = (
                        "synthetic-unrelated-preassigned-job"
                    )
                    fixture["sourceHash"] = module.canonical_source_hash(
                        fixture
                    )
                    victim.write_text(json.dumps(fixture, indent=2))
                    errors = module.validate_fixture(victim)
                    self.assertTrue(
                        any(
                            "externalJobId must remain empty" in error
                            for error in errors
                        ),
                        errors,
                    )


    def test_validator_rejects_write_set_and_update_mutation_aliases(self):
        for event_name in (
            "pool-write",
            "settings-set",
            "firmware-update",
            "pool-configured",
            "settings-change",
            "firmware-installed",
            "firmware-flashed",
            "firmware-restored",
            "firmware-upgraded",
            "settings-restart",
            "pool-replace",
            "factory-reset",
            "firmware-deploy",
            "miner-power-cycle",
            "start-mining",
            "enable-hashing",
            "stop-mining",
            "disable-hashing",
            "mining-start",
            "hashing-enabled",
            "power-enable",
            "firmware_flash",
            "firmwareFlash",
            "settings_restart",
            "settingsRestart",
            "pool_replace",
            "poolReplace",
        ):
            with self.subTest(event=event_name):
                with tempfile.TemporaryDirectory() as tmp:
                    tmp_fixtures = self._copy_corpus(tmp)
                    module = self._tmp_validator(tmp_fixtures)
                    victim = tmp_fixtures / "control" / "already-paused.json"
                    fixture = json.loads(victim.read_text())
                    fixture["replayInputs"]["events"].append(
                        {
                            "event": event_name,
                            "payload": {
                                "source": "synthetic-unknown-operation",
                                "timestamp": "+9999s",
                            },
                        }
                    )
                    fixture["eventOrder"].append(event_name)
                    fixture["sourceHash"] = module.canonical_source_hash(
                        fixture
                    )
                    victim.write_text(json.dumps(fixture, indent=2))
                    errors = module.validate_fixture(victim)
                    self.assertTrue(
                        any(
                            "unclassified mutation-like event" in error
                            and event_name in error
                            for error in errors
                        ),
                        errors,
                    )

    def test_validator_scans_non_string_sensitive_fields(self):
        cases = (
            ("password", 123456, "credential field"),
            ("auth_used", 123456, "credential field"),
            ("customer_id", 987654, "customer data"),
            ("serialNumber", 123456, "device identifier"),
        )
        for field, value, category in cases:
            with self.subTest(field=field):
                with tempfile.TemporaryDirectory() as tmp:
                    tmp_fixtures = self._copy_corpus(tmp)
                    module = self._tmp_validator(tmp_fixtures)
                    victim = tmp_fixtures / "control" / "already-paused.json"
                    fixture = json.loads(victim.read_text())
                    fixture["sourceClass"] = "sanitized-capture"
                    fixture["provenance"]["origin"] = "sanitized-capture"
                    fixture["provenance"]["captureHash"] = "d" * 64
                    fixture["redacted"] = True
                    artifact = fixture["replayInputs"]["rawArtifacts"][0]
                    artifact["payload"][field] = value
                    artifact["sha256"] = module.canonical_json_hash(
                        artifact["payload"]
                    )
                    fixture["sourceHash"] = module.canonical_source_hash(
                        fixture
                    )
                    victim.write_text(json.dumps(fixture, indent=2))
                    errors = module.validate_fixture(victim)
                    self.assertTrue(
                        any(
                            f".{field} contains prohibited unredacted "
                            f"{category}" in error
                            for error in errors
                        ),
                        errors,
                    )


    def test_validator_rejects_worker_suffix_identifiers(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = self._copy_corpus(tmp)
            module = self._tmp_validator(tmp_fixtures)
            victim = tmp_fixtures / "control" / "already-paused.json"
            fixture = json.loads(victim.read_text())
            artifact = fixture["replayInputs"]["rawArtifacts"][0]
            artifact["payload"]["worker_suffix"] = "aabbccddeeff"
            artifact["sha256"] = module.canonical_json_hash(
                artifact["payload"]
            )
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any(
                    ".worker_suffix contains prohibited unredacted "
                    "MAC address" in error
                    for error in errors
                ),
                errors,
            )
            self.assertTrue(
                any(
                    ".worker_suffix contains prohibited unredacted "
                    "pool worker or username" in error
                    for error in errors
                ),
                errors,
            )


    def test_validator_binds_successful_resume_verification_leases(self):
        cases = (
            ("resume-success", "minerLeaseId"),
            ("resume-success", "slotLeaseId"),
            ("mining-evidence", "minerLeaseId"),
            ("mining-evidence", "slotLeaseId"),
        )
        for event_name, field in cases:
            with self.subTest(event=event_name, field=field):
                with tempfile.TemporaryDirectory() as tmp:
                    tmp_fixtures = self._copy_corpus(tmp)
                    module = self._tmp_validator(tmp_fixtures)
                    victim = tmp_fixtures / "control" / "already-paused.json"
                    fixture = json.loads(victim.read_text())
                    evidence = next(
                        event["payload"]
                        for event in fixture["replayInputs"]["events"]
                        if event["event"] == event_name
                    )
                    evidence[field] = "synthetic-unrelated-lease"
                    fixture["sourceHash"] = module.canonical_source_hash(
                        fixture
                    )
                    victim.write_text(json.dumps(fixture, indent=2))
                    errors = module.validate_fixture(victim)
                    self.assertTrue(
                        any(
                            f"successful resume {event_name} lease IDs "
                            "must match" in error
                            for error in errors
                        ),
                        errors,
                    )

    def test_validator_binds_original_report_to_started_run_facts(self):
        for field, value in (
            ("owner", "synthetic-unrelated-owner"),
            ("stickerRating", "999 TH/s (synthetic)"),
        ):
            with self.subTest(field=field):
                with tempfile.TemporaryDirectory() as tmp:
                    tmp_fixtures = self._copy_corpus(tmp)
                    module = self._tmp_validator(tmp_fixtures)
                    victim = (
                        tmp_fixtures
                        / "reporting"
                        / "versioned-correction.json"
                    )
                    fixture = json.loads(victim.read_text())
                    started = next(
                        event["payload"]
                        for event in fixture["replayInputs"]["events"]
                        if event["event"] == "original-run-started"
                    )
                    started[field] = value
                    fixture["sourceHash"] = module.canonical_source_hash(
                        fixture
                    )
                    victim.write_text(json.dumps(fixture, indent=2))
                    errors = module.validate_fixture(victim)
                    self.assertTrue(
                        any(
                            "original report owner and sticker rating must "
                            "match" in error
                            for error in errors
                        ),
                        errors,
                    )


    def test_validator_binds_correction_attribution_report_id(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = self._copy_corpus(tmp)
            module = self._tmp_validator(tmp_fixtures)
            victim = (
                tmp_fixtures / "reporting" / "versioned-correction.json"
            )
            fixture = json.loads(victim.read_text())
            attribution = next(
                event["payload"]
                for event in fixture["replayInputs"]["events"]
                if event["event"] == "correction-attributed"
            )
            attribution["originalReportId"] = "report-synthetic-unrelated"
            fixture["sourceHash"] = module.canonical_source_hash(fixture)
            victim.write_text(json.dumps(fixture, indent=2))
            errors = module.validate_fixture(victim)
            self.assertTrue(
                any(
                    "correction attribution originalReportId must match"
                    in error
                    for error in errors
                ),
                errors,
            )

    def test_validator_binds_reporting_stopped_state_summaries(self):
        for field in ("boardCount", "chipCount", "shareCount"):
            with self.subTest(field=field):
                with tempfile.TemporaryDirectory() as tmp:
                    tmp_fixtures = self._copy_corpus(tmp)
                    module = self._tmp_validator(tmp_fixtures)
                    victim = (
                        tmp_fixtures / "reporting" / "pass-and-fail.json"
                    )
                    fixture = json.loads(victim.read_text())
                    stopped = next(
                        event["payload"]
                        for event in fixture["replayInputs"]["events"]
                        if event["event"] == "stopped-state-verified"
                    )
                    stopped[field] += 1
                    fixture["sourceHash"] = module.canonical_source_hash(
                        fixture
                    )
                    victim.write_text(json.dumps(fixture, indent=2))
                    errors = module.validate_fixture(victim)
                    self.assertTrue(
                        any(
                            f"stopped-state reporting summary {field} "
                            "must match" in error
                            for error in errors
                        ),
                        errors,
                    )

    def test_validator_binds_control_stopped_state_to_pause_leases(self):
        for field in ("minerLeaseId", "slotLeaseId"):
            with self.subTest(field=field):
                with tempfile.TemporaryDirectory() as tmp:
                    tmp_fixtures = self._copy_corpus(tmp)
                    module = self._tmp_validator(tmp_fixtures)
                    victim = (
                        tmp_fixtures / "control" / "already-paused.json"
                    )
                    fixture = json.loads(victim.read_text())
                    stopped = next(
                        event["payload"]
                        for event in fixture["replayInputs"]["events"]
                        if event["event"] == "stopped-state-verified"
                    )
                    stopped[field] = "synthetic-unrelated-lease"
                    fixture["sourceHash"] = module.canonical_source_hash(
                        fixture
                    )
                    victim.write_text(json.dumps(fixture, indent=2))
                    errors = module.validate_fixture(victim)
                    self.assertTrue(
                        any(
                            "control stopped-state lease IDs must match"
                            in error
                            for error in errors
                        ),
                        errors,
                    )


    def test_validator_rejects_empty_fixture_corpus(self):
        """The repository gate must fail if every replay fixture is removed."""
        with tempfile.TemporaryDirectory() as tmp:
            tmp_fixtures = self._copy_corpus(tmp)
            for path in tmp_fixtures.rglob("*.json"):
                if path.parent != tmp_fixtures:
                    path.unlink()

            manifest_path = tmp_fixtures / "manifest.json"
            manifest = json.loads(manifest_path.read_text())
            manifest["fixtureInventory"] = []
            manifest["sourceClass"] = "mixed"
            manifest_path.write_text(json.dumps(manifest, indent=2))

            module = self._tmp_validator(tmp_fixtures)
            errors, checked = module.validate_corpus()
            self.assertEqual(checked, 0)
            self.assertTrue(
                any(
                    "required fixture corpus is incomplete" in error
                    for error in errors
                ),
                errors,
            )
            joined = " ".join(errors)
            for name in module.REQUIRED_FIXTURE_NAMES:
                self.assertIn(name, joined)


class TestValidatorBehavior(unittest.TestCase):
    def test_validator_detects_tampered_fixture(self):
        """The validator must actually reach fixture files: a tampered copy
        in a temp tree must produce errors, and the real corpus must pass."""
        validator = load_validator()
        errors, checked = validator.validate_corpus()
        self.assertEqual(errors, [])
        self.assertGreaterEqual(checked, 19)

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
        self.assertNotIn("Flask", report)
        self.assertIn("Laravel/Livewire", report)
        self.assertIn("MariaDB-backed", report)

    def test_fixture_guide_uses_checked_in_entry_point_and_records_reviews(self):
        guide = (FIXTURES_DIR / "docs.md").read_text()
        self.assertNotIn("python3 scripts/validate-fixtures.py", guide)
        self.assertGreaterEqual(
            guide.count("python3 tests/scripts/validate-fixtures.py"),
            2,
        )
        self.assertIn("| 2 | 2026-08-30 | Codex | All 19 synthetic fixtures | Yes |", guide)


if __name__ == "__main__":
    unittest.main()
