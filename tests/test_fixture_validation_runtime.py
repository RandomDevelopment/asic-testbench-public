"""Keep repeated replay strings cheap without dropping redaction diagnostics."""

import importlib.util
import unittest
from pathlib import Path
from unittest.mock import patch


VALIDATOR = Path(__file__).parent / "fixtures/scripts/validate-fixtures.py"


def load_validator():
    spec = importlib.util.spec_from_file_location("runtime_validator", VALIDATOR)
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module


class RedactionRuntimeTests(unittest.TestCase):
    def test_repeated_string_classification_preserves_every_path(self):
        validator = load_validator()
        value = "password=not-a-placeholder"
        with patch.object(validator, "PRIVATE_KEY_BLOCK_RE",
                          wraps=validator.PRIVATE_KEY_BLOCK_RE) as pattern:
            errors = validator.validate_redacted_content(
                {"details": [value] * 8}, "repeated.json")
        self.assertEqual(errors, [
            f"repeated.json: $.details[{i}] contains prohibited unredacted credential"
            for i in range(8)
        ])
        scans = [call for call in pattern.search.call_args_list
                 if call.args == (value,)]
        self.assertEqual(len(scans), 1, "classify equal strings once per context")

    def test_equal_strings_keep_sensitive_field_context(self):
        validator = load_validator()
        errors = validator.validate_redacted_content(
            {"details": "plain-value", "password": "plain-value"}, "fields.json")
        self.assertEqual(errors, [
            "fields.json: $.password contains prohibited unredacted credential field"
        ])

    def test_member_names_and_values_keep_distinct_mac_rules(self):
        validator = load_validator()
        for fixture in (
            {"": "aabbccddeeff", "aabbccddeeff": "ordinary-value"},
            {"aabbccddeeff": "ordinary-value", "": "aabbccddeeff"},
        ):
            with self.subTest(fixture=fixture):
                self.assertEqual(validator.validate_redacted_content(fixture, "keys.json"), [
                    "keys.json: $.<member-name> contains prohibited unredacted MAC address"
                ])

    def test_classification_cache_is_scoped_to_one_validation(self):
        validator = load_validator()
        value = "ordinary-value"
        with patch.object(validator, "PRIVATE_KEY_BLOCK_RE",
                          wraps=validator.PRIVATE_KEY_BLOCK_RE) as pattern:
            for _ in range(2):
                self.assertEqual(validator.validate_redacted_content(
                    {"details": [value] * 8}, "repeat.json"), [])
        scans = [call for call in pattern.search.call_args_list
                 if call.args == (value,)]
        self.assertEqual(len(scans), 2, "do not retain classifications between fixtures")

    def test_classification_cache_evicts_without_losing_diagnostics(self):
        validator = load_validator()
        value = "password=not-a-placeholder"
        values = [value] + [f"ordinary-value-{i}" for i in range(4096)] + [value]
        with patch.object(validator, "PRIVATE_KEY_BLOCK_RE",
                          wraps=validator.PRIVATE_KEY_BLOCK_RE) as pattern:
            errors = validator.validate_redacted_content(
                {"details": values}, "eviction.json")
        self.assertEqual(errors, [
            "eviction.json: $.details[0] contains prohibited unredacted credential",
            "eviction.json: $.details[4097] contains prohibited unredacted credential",
        ])
        scans = [call for call in pattern.search.call_args_list
                 if call.args == (value,)]
        self.assertEqual(len(scans), 2, "evict rather than retain an unbounded cache")

    def test_repeated_credential_categories_are_still_deduplicated_per_path(self):
        validator = load_validator()
        value = "password=first-value; token=second-value"
        self.assertEqual(validator.validate_redacted_content(
            {"details": [value, value]}, "categories.json"), [
                "categories.json: $.details[0] contains prohibited unredacted credential",
                "categories.json: $.details[1] contains prohibited unredacted credential",
            ])


if __name__ == "__main__":
    unittest.main()
