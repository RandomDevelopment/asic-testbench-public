#!/usr/bin/env python3
"""
Workflow/CI contract tests for conventional-commits.yml.

These tests pin the trusted-validator boundary of the commit validation
workflow:

1. The pull-request job must execute the validator from the trusted base
   revision whenever the base contains one.
2. During the one-time bootstrap (validator introduced by the same PR),
   the fallback must materialize the reference checker embedded in the
   workflow file itself (base64 payload), never copy or execute any
   contributor-controlled file from the PR tree. A digest pinned inside
   this same workflow would be equally editable and must not be relied on.
3. The embedded bootstrap checker must reject invalid input and accept
   valid input, matching the core rules of scripts/ci/commitlint.py.

Uses only the Python standard library.
"""

import base64
import os
import re
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path


ROOT = Path(__file__).resolve().parent.parent
WORKFLOW = ROOT / ".github" / "workflows" / "conventional-commits.yml"


def load_workflow() -> str:
    return WORKFLOW.read_text(encoding="utf-8")


def extract_payloads(wf: str) -> list[str]:
    return re.findall(
        r"printf %s '([A-Za-z0-9+/=]+)' \| base64 -d > \"\$input/commitlint\.py\"",
        wf,
    )


def test_bootstrap_fallback_is_workflow_embedded(wf: str):
    """Regression: Codex P1 findings - the bootstrap fallback must not use
    any PR-tree file (neither an unpinned copy nor a digest pinned inside
    this same contributor-controlled workflow)."""
    print("\n=== Bootstrap Fallback Source Tests ===")

    assert "BOOTSTRAP_VALIDATOR_SHA256" not in wf, (
        "A digest pinned inside the PR-editable workflow is itself "
        "contributor-controlled; bootstrap must not rely on it"
    )
    assert "cp scripts/ci/commitlint.py /tmp/commitlint.py" not in wf, (
        "Bootstrap fallback must never copy the PR-tree validator"
    )
    payloads = extract_payloads(wf)
    assert len(payloads) == 2, (
        "Both validation steps must embed the reference checker payload"
    )

    # Each fallback must decode to /tmp/commitlint.py and each step must run
    # the materialized /tmp copy; the trusted-base path must remain present.
    for step_name in ("Validate PR title", "Validate each commit message"):
        idx = wf.index(f"- name: {step_name}")
        chunk = wf[idx: idx + 14000]
        assert 'git show "${BASE}:scripts/ci/commitlint.py"' in chunk, (
            f"{step_name}: trusted-base path missing"
        )
        assert "python3 commitlint.py" in chunk, (
            f"{step_name}: must run the materialized /tmp copy"
        )
    print("  PASS: bootstrap fallback is workflow-embedded (base64)")


def test_embedded_checker_parses_and_enforces(wf: str):
    """The embedded checker must parse as Python and enforce the core rules
    on both sides of valid/invalid."""
    print("\n=== Embedded Checker Behavior Tests ===")

    payloads = extract_payloads(wf)
    for i, b64 in enumerate(payloads):
        code = base64.b64decode(b64).decode()
        compile(code, f"<embedded-checker-{i}>", "exec")

        with tempfile.NamedTemporaryFile("w", suffix=".py", delete=False) as f:
            f.write(code)
            path = f.name

        def run(args, stdin=None):
            r = subprocess.run(
                [sys.executable, path] + args,
                input=(stdin or "").encode(),
                capture_output=True,
            )
            return r.returncode

        # Valid inputs accepted
        assert run(["--pr-title", "fix(ci): scoped title"]) == 0
        assert run(["-"], "feat: add feature\n\nBody text.\n") == 0
        assert run(["-"], "feat: x\n\nBREAKING CHANGE: api changed\n") == 0

        # Invalid inputs rejected
        assert run(["--pr-title", "not a conventional title"]) != 0
        assert run(["--pr-title", "\nfeat: leading newline"]) != 0
        assert run(["--pr-title", "feat: trailing "]) != 0
        # Every recognized line separator, not just \n (Codex P2)
        assert run(["--pr-title", "feat: add parser\rsecond line"]) != 0
        # Missing blank line between header and body (earlier Codex P2)
        assert run(["-"], "feat: subject\nbody without separator\n") != 0
        # Missing blank line before BREAKING CHANGE footer (fresh Codex P2)
        assert run(
            ["-"], "feat: change API\n\nBody text\nBREAKING CHANGE: bad\n"
        ) != 0
        # Multiline footer value before BREAKING CHANGE must be accepted:
        # a continuation line that is not token-shaped belongs to the
        # preceding footer's value, not a missing separator (Codex P2
        # 3862314916). The embedded checker must match the canonical
        # validator so CI cannot drift from scripts/ci/commitlint.py.
        assert run(
            ["-"],
            "feat: change API\n\n"
            "Refs: issue details\n"
            "continued explanation\n"
            "BREAKING CHANGE: incompatible\n",
        ) == 0
        # Multiple continuation lines (Codex P2 3875591466)
        assert run(
            ["-"],
            "feat: change API\n\n"
            "Refs: details\n"
            "first continuation\n"
            "second continuation\n"
            "BREAKING CHANGE: incompatible\n",
        ) == 0
        # Indented body text must not masquerade as a footer (Codex P2
        # 3875591473): an indented token-shaped line is rejected.
        assert run(
            ["-"],
            "feat: x\n\n  Refs: #12\nBREAKING CHANGE: incompatible\n",
        ) != 0
        # Leading blank lines
        assert run(["-"], "\nfeat: leading blanks\n") != 0

        os.unlink(path)
        print(f"  PASS: embedded checker {i} enforces core rules")


def test_run_blocks_are_valid_shell(wf: str):
    """Every run block must pass bash syntax validation (no PyYAML needed)."""
    print("\n=== Run Block Shell Syntax Tests ===")

    # Extract run: | block scalars without PyYAML: a "run: |" key starts a
    # literal block whose lines are all indented deeper than the key.
    for m in re.finditer(r"^(\s*)run: \|\n((?:\1 {4}.*\n?)+)", wf, re.M):
        indent = len(m.group(1)) + 4
        body = "".join(
            line[indent:] if line.strip() else "\n"
            for line in m.group(2).splitlines(True)
        )
        r = subprocess.run(["bash", "-n"], input=body.encode(),
                           capture_output=True)
        assert r.returncode == 0, (
            f"bash -n failed for run block at offset {m.start()}: "
            f"{r.stderr.decode()[:200]}"
        )
    assert "run: |" in wf, "Workflow must contain run blocks to check"
    print("  PASS: all run blocks are valid bash")


def main():
    try:
        wf_text = load_workflow()
        test_bootstrap_fallback_is_workflow_embedded(wf_text)
        test_embedded_checker_parses_and_enforces(wf_text)
        test_run_blocks_are_valid_shell(wf_text)
        print("\n=== ALL TESTS PASSED ===")
        return 0
    except (AssertionError, ValueError) as e:
        print(f"\n=== TEST FAILED ===\n{e}")
        return 1
    except Exception as e:
        print(f"\n=== TEST ERROR ===\n{e}")
        return 1


class WorkflowContractTests(unittest.TestCase):
    def test_workflow_contract(self):
        self.assertEqual(main(), 0)


if __name__ == "__main__":
    sys.exit(main())
