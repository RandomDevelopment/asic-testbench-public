#!/usr/bin/env python3
"""Focused regression tests for the ADR documentation validator."""

from __future__ import annotations

import shutil
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path

REPO_ROOT = Path(__file__).resolve().parents[1]
VALIDATOR = REPO_ROOT / "scripts" / "validate-adrs.py"
ROOT_FILES = ("PROJECT_SPEC.md", "FEATURES.md", "ROADMAP.md")


def copy_documentation(destination: Path) -> None:
    shutil.copytree(REPO_ROOT / "docs", destination / "docs")
    for name in ROOT_FILES:
        shutil.copy2(REPO_ROOT / name, destination / name)


def run_validator(root: Path) -> subprocess.CompletedProcess[str]:
    return subprocess.run(
        [sys.executable, str(VALIDATOR), "--root", str(root)],
        check=False,
        capture_output=True,
        text=True,
        timeout=30,
    )


class TestADRDocumentationValidator(unittest.TestCase):
    def setUp(self) -> None:
        self.temporary = tempfile.TemporaryDirectory()
        self.root = Path(self.temporary.name)
        copy_documentation(self.root)

    def tearDown(self) -> None:
        self.temporary.cleanup()

    def test_repository_adrs_pass(self) -> None:
        result = run_validator(REPO_ROOT)
        self.assertEqual(0, result.returncode, result.stdout + result.stderr)
        self.assertIn("11 Accepted ADRs", result.stdout)

    def test_merged_initial_adrs_remain_separate_from_issue_closure(self) -> None:
        """Pin verified publication facts, not operator authentication or approval."""
        for name in ("docs/adr/index.md", "ROADMAP.md", "docs/architecture/migration-decisions.md"):
            with self.subTest(document=name):
                text = (REPO_ROOT / name).read_text(encoding="utf-8")
                self.assertIn(
                    "[PR #73](https://github.com/RandomDevelopment/asic-testbench/pull/73) "
                    "was merged by Nickfost on `2026-10-04T01:18:06Z` as commit "
                    "`819ef06974ff0e11998f99d09c735fc76b32b8dc`.",
                    text,
                )
                self.assertIn("Issue #6 remains open for operator closure.", text)
                for stale in ("PR #73 remains unmerged", "pending merge", "merge and issue closure remain pending"):
                    self.assertNotIn(stale, text)
        self.assertIn(
            "- [x] Write the initial architecture decision records",
            (REPO_ROOT / "ROADMAP.md").read_text(encoding="utf-8"),
        )

    def test_duplicate_id_fails(self) -> None:
        duplicate = self.root / "docs" / "adr" / "ADR-0001-duplicate.md"
        source = self.root / "docs" / "adr" / "ADR-0001-laravel-owned-orchestration.md"
        duplicate.write_text(source.read_text(encoding="utf-8"), encoding="utf-8")
        result = run_validator(self.root)
        self.assertNotEqual(0, result.returncode)
        self.assertIn("duplicate ADR ID", result.stdout)

    def test_missing_local_link_fails(self) -> None:
        adr = self.root / "docs" / "adr" / "ADR-0001-laravel-owned-orchestration.md"
        text = adr.read_text(encoding="utf-8")
        adr.write_text(text + "\n[missing](missing.md)\n", encoding="utf-8")
        result = run_validator(self.root)
        self.assertNotEqual(0, result.returncode)
        self.assertIn("missing local link target", result.stdout)

    def test_accepted_status_without_provenance_fails(self) -> None:
        adr = self.root / "docs" / "adr" / "ADR-0001-laravel-owned-orchestration.md"
        text = adr.read_text(encoding="utf-8")
        adr.write_text(text.replace("- Accepted by: Nick Foster\n", ""), encoding="utf-8")
        result = run_validator(self.root)
        self.assertNotEqual(0, result.returncode)
        self.assertIn("acceptance metadata", result.stdout)

    def test_index_order_and_coverage_fail(self) -> None:
        index = self.root / "docs" / "adr" / "index.md"
        text = index.read_text(encoding="utf-8")
        first = "[Laravel-Owned Orchestration with Typed Internal Agents](ADR-0001-laravel-owned-orchestration.md)"
        second = "[MariaDB-Backed Persisted Workflows](ADR-0002-mariadb-backed-persisted-workflows.md)"
        text = text.replace(first, second, 1)
        index.write_text(text, encoding="utf-8")
        result = run_validator(self.root)
        self.assertNotEqual(0, result.returncode)
        self.assertIn("numeric order", result.stdout)

    def test_missing_last_adr_and_matching_index_row_fails(self) -> None:
        adr = self.root / "docs" / "adr" / "ADR-0011-third-party-provenance-outside-executable-code.md"
        adr.unlink()
        index = self.root / "docs" / "adr" / "index.md"
        text = index.read_text(encoding="utf-8")
        lines = [line for line in text.splitlines() if not line.startswith("| ADR-0011 |")]
        index.write_text("\n".join(lines) + "\n", encoding="utf-8")
        result = run_validator(self.root)
        self.assertNotEqual(0, result.returncode)
        self.assertIn("required initial issue #6 set", result.stdout)
        self.assertIn("ADR-0011", result.stdout)

    def test_index_row_id_mismatch_fails(self) -> None:
        index = self.root / "docs" / "adr" / "index.md"
        text = index.read_text(encoding="utf-8")
        row = "| ADR-0001 | [Laravel-Owned Orchestration with Typed Internal Agents](ADR-0001-laravel-owned-orchestration.md) | Accepted |"
        changed = row.replace("| ADR-0001 |", "| ADR-0002 |", 1)
        index.write_text(text.replace(row, changed, 1), encoding="utf-8")
        result = run_validator(self.root)
        self.assertNotEqual(0, result.returncode)
        self.assertIn("index row", result.stdout)
        self.assertIn("metadata", result.stdout)

    def test_index_row_status_mismatch_fails(self) -> None:
        index = self.root / "docs" / "adr" / "index.md"
        text = index.read_text(encoding="utf-8")
        row = "| ADR-0001 | [Laravel-Owned Orchestration with Typed Internal Agents](ADR-0001-laravel-owned-orchestration.md) | Accepted |"
        changed = row.replace("| Accepted |", "| Proposed |", 1)
        index.write_text(text.replace(row, changed, 1), encoding="utf-8")
        result = run_validator(self.root)
        self.assertNotEqual(0, result.returncode)
        self.assertIn("index row", result.stdout)
        self.assertIn("metadata", result.stdout)


if __name__ == "__main__":
    unittest.main(verbosity=2)
