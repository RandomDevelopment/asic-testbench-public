#!/usr/bin/env python3
"""Guard the three reviewed safety clarifications in the proposed ADRs.

These are documentation-contract checks, not proof of hardware behavior.
"""

from pathlib import Path
import unittest


ADR_ROOT = Path(__file__).resolve().parents[1] / "docs" / "adr"


def adr_text(filename: str) -> str:
    return " ".join((ADR_ROOT / filename).read_text(encoding="utf-8").split())


class TestADRSafetyClarifications(unittest.TestCase):
    def test_mutations_require_both_applicable_fenced_leases(self) -> None:
        text = adr_text("ADR-0003-exact-target-mutation-contracts.md")
        for requirement in (
            "both applicable per-miner (MAC) and per-bench-slot leases",
            "validates their fencing tokens",
            "rejects stale workers after a lease is replaced",
        ):
            with self.subTest(requirement=requirement):
                self.assertIn(requirement, text)
        self.assertNotIn("per-miner or per-slot lease", text)

    def test_print_acceptance_and_unknown_status_are_not_completion(self) -> None:
        text = adr_text("ADR-0009-independent-report-and-print-state.md")
        for requirement in (
            "requested/queued, submitted, accepted, processing, completed, failed, canceled, timed-out/unknown, and manually confirmed states",
            "A submitted or accepted job is not a completed print.",
            "An unknown or missing job status must not be converted into completed.",
            "Manual confirmation is recorded separately and does not turn an automated job into a success.",
            "reconcile the exact external job before resubmitting",
        ):
            with self.subTest(requirement=requirement):
                self.assertIn(requirement, text)

    def test_artifact_policy_preserves_digest_and_required_signatures(self) -> None:
        text = adr_text("ADR-0011-third-party-provenance-outside-executable-code.md")
        for requirement in (
            "verify the approved cryptographic digest, reviewed admission/provenance record, and every verification requirement of the selected artifact policy",
            "Signature verification is mandatory when that policy requires it",
            "a missing or invalid required signature blocks use",
            "only through an explicitly reviewed policy",
            "absence of a signature is never an implicit waiver",
            "Project release manifests and OCI images must remain signed, with required signature verification before use",
        ):
            with self.subTest(requirement=requirement):
                self.assertIn(requirement, text)
        self.assertNotIn("verify the recorded hash and signature before use", text)


if __name__ == "__main__":
    unittest.main(verbosity=2)
