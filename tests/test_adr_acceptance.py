#!/usr/bin/env python3
"""Acceptance-provenance regressions; these checks do not grant approval."""

import json
import unittest

import test_adr_docs as adr_docs

run_validator = adr_docs.run_validator


class TestADRAcceptance(unittest.TestCase):
    # Reuse only the disposable documentation-copy lifecycle, not its tests.
    setUp = adr_docs.TestADRDocumentationValidator.setUp
    tearDown = adr_docs.TestADRDocumentationValidator.tearDown
    def record_path(self):
        return self.root / "docs/adr/acceptance-2026-10-03.json"

    def first_adr(self):
        return self.root / "docs/adr/ADR-0001-laravel-owned-orchestration.md"

    def assert_rejected(self, diagnostic):
        result = run_validator(self.root)
        self.assertNotEqual(0, result.returncode, result.stdout)
        self.assertIn(diagnostic, result.stdout)

    def test_recorded_operator_acceptance_passes(self):
        result = run_validator(self.root)
        self.assertEqual(0, result.returncode, result.stdout)
        self.assertIn("11 Accepted ADRs", result.stdout)

    def test_missing_acceptance_record_fails(self):
        self.record_path().unlink()
        self.assert_rejected("acceptance record")

    def test_malformed_acceptance_record_fails(self):
        self.record_path().write_text("{not json}")
        self.assert_rejected("acceptance record")

    def test_modified_approval_evidence_fails(self):
        original = self.record_path().read_text()
        mutations = {
            "boolean schema version": lambda r: r.update(schema_version=True),
            "operator": lambda r: r.update(accepted_by="Someone else"),
            "date": lambda r: r.update(accepted_on="2026-10-04"),
            "revision": lambda r: r.update(approved_revision="0" * 40),
            "missing decision": lambda r: r["adr_ids"].pop(),
            "duplicate decision": lambda r: r["adr_ids"].append("ADR-0001"),
            "approval response": lambda r: r["source"].update(response="not yet"),
            "missing source": lambda r: r.pop("source"),
        }
        for name, mutate in mutations.items():
            with self.subTest(name=name):
                record = json.loads(original)
                mutate(record)
                self.record_path().write_text(json.dumps(record))
                self.assert_rejected("acceptance record")
        self.record_path().write_text(original)

    def test_duplicate_record_keys_fail(self):
        text = self.record_path().read_text()
        self.record_path().write_text(text.replace('"decision": "Accepted",', '"decision": "Rejected", "decision": "Accepted",'))
        self.assert_rejected("duplicate acceptance record key")

    def test_missing_or_mismatched_accepted_metadata_fails(self):
        path = self.first_adr()
        original = path.read_text()
        for old, new in (
            ("- Accepted by: Nick Foster\n", ""),
            ("- Accepted by: Nick Foster", "- Accepted by: Someone else"),
            ("- Accepted on: 2026-10-03", "- Accepted on: 2026-10-04"),
            ("acceptance-2026-10-03.json", "https://example.invalid/approval.json"),
            ("- Accepted by: Nick Foster", "- Accepted by: Someone else\n- Accepted by: Nick Foster"),
        ):
            with self.subTest(new=new):
                path.write_text(original.replace(old, new))
                self.assert_rejected("acceptance metadata")
        path.write_text(original)

    def test_duplicate_status_metadata_fails(self):
        path = self.first_adr()
        original = path.read_text()
        for duplicate in ("- Status: Proposed", "- Status:"):
            with self.subTest(duplicate=duplicate):
                path.write_text(original + "\n" + duplicate + "\n")
                self.assert_rejected("exactly one Status")
        path.write_text(original)

    def test_unicode_status_whitespace_cannot_bypass_provenance(self):
        paths = list((self.root / "docs/adr").glob("ADR-*.md"))
        originals = {path: path.read_text() for path in paths}
        self.record_path().write_text("{}")
        for whitespace in ("\u00a0", "\u2003"):
            with self.subTest(whitespace=repr(whitespace)):
                for path, original in originals.items():
                    path.write_text(original.replace("- Status: Accepted", f"- Status: {whitespace}Accepted{whitespace}"))
                self.assert_rejected("acceptance record")

    def test_template_cannot_be_accepted_or_ambiguous(self):
        path = self.root / "docs/adr/template.md"
        original = path.read_text()
        for status in ("Accepted", "Proposed\n- Status: Accepted", "Proposed\n- Status:"):
            with self.subTest(status=status):
                path.write_text(original.replace("- Status: Proposed", f"- Status: {status}"))
                self.assert_rejected("template must use exactly one Proposed status")
        path.write_text(original + "\n- Status:\n")
        self.assert_rejected("template must use exactly one Proposed status")
        path.write_text(original)

    def test_proposed_record_cannot_retain_acceptance_metadata(self):
        path = self.first_adr()
        path.write_text(path.read_text().replace("- Status: Accepted", "- Status: Proposed"))
        self.assert_rejected("Proposed ADR must not carry acceptance metadata")

    def test_other_statuses_require_a_separate_transition(self):
        path = self.first_adr()
        original = path.read_text()
        for status in ("Superseded", "Deprecated", "Rejected", "Bogus"):
            with self.subTest(status=status):
                path.write_text(original.replace("- Status: Accepted", f"- Status: {status}"))
                self.assert_rejected("initial issue #6 ADR status")
        path.write_text(original)

    def test_proposed_set_remains_valid_without_acceptance(self):
        for path in (self.root / "docs/adr").glob("ADR-*.md"):
            lines = [line for line in path.read_text().splitlines() if not line.startswith(("- Accepted by:", "- Accepted on:", "- Acceptance record:"))]
            path.write_text("\n".join(lines).replace("- Status: Accepted", "- Status: Proposed") + "\n")
        index = self.root / "docs/adr/index.md"
        text = index.read_text().replace("Every ADR has status `Accepted`", "Every ADR has status `Proposed`").replace("| Accepted |", "| Proposed |")
        lines = ["- Operator approval is pending." if line.startswith("- Operator acceptance is recorded") else line for line in text.splitlines()]
        index.write_text("\n".join(lines) + "\n")
        self.record_path().unlink()
        result = run_validator(self.root)
        self.assertEqual(0, result.returncode, result.stdout)
        self.assertIn("11 Proposed ADRs", result.stdout)


if __name__ == "__main__":
    unittest.main(verbosity=2)
