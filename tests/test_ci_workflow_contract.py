#!/usr/bin/env python3
"""
Workflow/CI contract tests for conventional-commits.yml.

These tests pin the trusted-validator boundary of the commit validation
workflow:

1. The pull-request job must execute the validator from the trusted base
   revision whenever the base contains one.
2. During the one-time bootstrap (validator introduced by the same PR),
   the fallback copy taken from the PR tree must be integrity-checked
   against the pinned BOOTSTRAP_VALIDATOR_SHA256 digest, so an edited
   validator cannot silently weaken enforcement.
3. The pinned digest must match the actual scripts/ci/commitlint.py.

Uses only the Python standard library.
"""

import hashlib
import re
import sys
from pathlib import Path


ROOT = Path(__file__).resolve().parent.parent
WORKFLOW = ROOT / ".github" / "workflows" / "conventional-commits.yml"
VALIDATOR = ROOT / "scripts" / "ci" / "commitlint.py"


def load_workflow() -> str:
    return WORKFLOW.read_text(encoding="utf-8")


def test_bootstrap_fallback_is_integrity_checked(wf: str):
    """Regression: Codex P1 finding - bootstrap fallback must verify the
    PR-tree copy against a pinned digest instead of trusting it blindly."""
    print("\n=== Bootstrap Fallback Integrity Tests ===")

    assert "BOOTSTRAP_VALIDATOR_SHA256" in wf, (
        "Workflow must define a BOOTSTRAP_VALIDATOR_SHA256 digest for the "
        "bootstrap fallback"
    )
    assert "sha256sum" in wf, (
        "Bootstrap fallback must integrity-check the PR-tree copy with "
        "sha256sum"
    )

    # The digest check must sit inside the else (bootstrap) branch: it must
    # appear after the cat-file guard and the fallback cp.
    guard = wf.index('git cat-file -e "${BASE}:scripts/ci/commitlint.py"')
    fallback_cp = wf.index("cp scripts/ci/commitlint.py /tmp/commitlint.py")
    digest_check = wf.index("sha256sum")
    assert guard < fallback_cp < digest_check, (
        "Digest verification must happen in the bootstrap fallback branch, "
        "after copying the PR-tree validator"
    )
    print("  PASS: bootstrap fallback verifies pinned digest")


def test_pinned_digest_matches_validator(wf: str):
    """The pinned digest must equal the SHA-256 of the real validator."""
    print("\n=== Pinned Digest Match Tests ===")

    match = re.search(r"BOOTSTRAP_VALIDATOR_SHA256:\s*\"?([0-9a-f]{64})\"?", wf)
    assert match, "Workflow must pin a 64-hex-char SHA-256 digest"

    pinned = match.group(1)
    actual = hashlib.sha256(VALIDATOR.read_bytes()).hexdigest()
    assert pinned == actual, (
        f"Pinned digest {pinned} does not match scripts/ci/commitlint.py "
        f"({actual})"
    )
    print("  PASS: pinned digest matches scripts/ci/commitlint.py")


def test_pr_job_uses_trusted_copy(wf: str):
    """The pull-request job must validate through the trusted materialized
    copy (/tmp/commitlint.py), never the PR-tree validator directly."""
    print("\n=== Trusted Copy Usage Tests ===")

    # Isolate the validate-commits job body.
    job_start = wf.index("validate-commits:")
    job_end = wf.index("validate-version-tags:")
    job = wf[job_start:job_end]

    assert 'git show "${BASE}:scripts/ci/commitlint.py"' in job, (
        "PR job must prefer the validator from the trusted base revision"
    )
    assert "python3 /tmp/commitlint.py --pr-title" in job, (
        "PR-title validation must run the trusted copy"
    )
    assert "python3 /tmp/commitlint.py -" in job, (
        "Commit-message validation must run the trusted copy"
    )
    # Direct use of the PR-tree validator would defeat the boundary.
    assert "python3 scripts/ci/commitlint.py" not in job, (
        "PR job must not execute the PR-tree validator directly"
    )
    print("  PASS: PR job validates only through the trusted copy")


def main():
    try:
        wf = load_workflow()
        test_bootstrap_fallback_is_integrity_checked(wf)
        test_pinned_digest_matches_validator(wf)
        test_pr_job_uses_trusted_copy(wf)
        print("\n=== ALL TESTS PASSED ===")
        return 0
    except (AssertionError, ValueError) as e:
        print(f"\n=== TEST FAILED ===\n{e}")
        return 1
    except Exception as e:
        print(f"\n=== TEST ERROR ===\n{e}")
        return 1


if __name__ == "__main__":
    sys.exit(main())
