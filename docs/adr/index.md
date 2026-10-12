# ASIC Testbench Architecture Decision Records

This index is the entry point for the initial architecture decision set. Nick Foster accepted ADR-0001 through ADR-0011 on 2026-10-03 after review of revision `2d33a8896f34e78861b0be83c4a2a281a54a3e57`. [PR #73](https://github.com/RandomDevelopment/asic-testbench/pull/73) was merged by Nickfost on `2026-10-04T01:18:06Z` as commit `819ef06974ff0e11998f99d09c735fc76b32b8dc`. Issue #6 remains open for operator closure.

## Current state

- Eleven ADRs are present in this branch.
- Every ADR has status `Accepted`.
- Operator acceptance is recorded in [the acceptance record](acceptance-2026-10-03.json).
- Issue #4 was explicitly waived/not planned after operator review; PR #71 was closed without merging. It is not a prerequisite, and no sanitizer or security verification is claimed.
- Issue #5 is closed and its replay-fixture work is complete. ADR-0005 records the fixture boundary without resuming issue #5 work.

## Status vocabulary

- `Proposed`: written for review; not yet approved.
- `Accepted`: approved by an operator and available as an implementation boundary.
- `Superseded`: replaced by a later accepted ADR; retained for history.
- `Deprecated`: retained but no longer recommended for new work.
- `Rejected`: considered and explicitly not adopted.

An autonomous agent must not accept an ADR on its own authority. Status changes require operator review and an explicit record of the approving decision. Accepted metadata must agree with the recorded operator, date, decision set, and reviewed revision. Static validation checks that recorded provenance is consistent; it does not authenticate an operator or grant approval. New proposals and the template remain Proposed.

## Numbering and file rules

- IDs use the form `ADR-NNNN`, with four ASCII digits and zero padding.
- The first initial record is `ADR-0001`; numbers increase by one with no gaps.
- The filename begins with the same ID: `ADR-NNNN-kebab-case-title.md`.
- IDs are never reused, even when an ADR is rejected or superseded.
- The heading, filename, index row, and metadata status must agree.
- New records are added at the next unused number and linked from this index in numeric order.

## Index contract

This index must link each ADR exactly once, in numeric order. ADR links, local document links, status metadata, required sections, dependency references, and numbering are checked by `scripts/validate-adrs.py`.

| ID | ADR | Status | Dependencies and dependent work |
|---|---|---|---|
| ADR-0001 | [Laravel-Owned Orchestration with Typed Internal Agents](ADR-0001-laravel-owned-orchestration.md) | Accepted | [Issue #7](https://github.com/RandomDevelopment/asic-testbench/issues/7): Laravel application foundation names issue #6 ADRs as its architecture boundary |
| ADR-0002 | [MariaDB-Backed Persisted Workflows](ADR-0002-mariadb-backed-persisted-workflows.md) | Accepted | [Issue #9](https://github.com/RandomDevelopment/asic-testbench/issues/9), [Issue #23](https://github.com/RandomDevelopment/asic-testbench/issues/23), [Issue #24](https://github.com/RandomDevelopment/asic-testbench/issues/24): MariaDB queues/locks, persisted workflow states, and bounded restart-safe jobs |
| ADR-0003 | [Exact-Target Mutation Contracts](ADR-0003-exact-target-mutation-contracts.md) | Accepted | [Issue #22](https://github.com/RandomDevelopment/asic-testbench/issues/22), [Issue #36](https://github.com/RandomDevelopment/asic-testbench/issues/36): lock leases and exact-target manifests; issue #36 explicitly depends on the accepted exact-target ADR |
| ADR-0004 | [Typed and Versioned Agent APIs](ADR-0004-typed-versioned-agent-apis.md) | Accepted | [Issue #16](https://github.com/RandomDevelopment/asic-testbench/issues/16), [Issue #30](https://github.com/RandomDevelopment/asic-testbench/issues/30): read-only versioned agent contract and versioned firmware-driver interface; both list issue #6 |
| ADR-0005 | [Replay Fixtures for Offline Validation](ADR-0005-replay-fixtures-for-offline-validation.md) | Accepted | [Issue #40](https://github.com/RandomDevelopment/asic-testbench/issues/40): source-backed firmware-transition fixtures depend on the safe replay corpus |
| ADR-0006 | [Raw Evidence and Normalized Facts](ADR-0006-raw-evidence-and-normalized-facts.md) | Accepted | [Issue #26](https://github.com/RandomDevelopment/asic-testbench/issues/26), [Issue #28](https://github.com/RandomDevelopment/asic-testbench/issues/28): traceable telemetry samples and normalized component facts retain raw evidence and parser versions |
| ADR-0007 | [Separate Miner, Chassis, Controller, and Location Identity](ADR-0007-separate-miner-chassis-controller-location-identity.md) | Accepted | [Issue #18](https://github.com/RandomDevelopment/asic-testbench/issues/18), [Issue #19](https://github.com/RandomDevelopment/asic-testbench/issues/19): durable identity matching and timestamped identity/location history |
| ADR-0008 | [Deterministic Profile-Versioned Evaluation](ADR-0008-deterministic-profile-versioned-evaluation.md) | Accepted | [Issue #25](https://github.com/RandomDevelopment/asic-testbench/issues/25), [Issue #27](https://github.com/RandomDevelopment/asic-testbench/issues/27): versioned test profiles and deterministic evaluation |
| ADR-0009 | [Independent Report and Print State](ADR-0009-independent-report-and-print-state.md) | Accepted | [Issue #41](https://github.com/RandomDevelopment/asic-testbench/issues/41), [Issue #44](https://github.com/RandomDevelopment/asic-testbench/issues/44), [Issue #46](https://github.com/RandomDevelopment/asic-testbench/issues/46): report schemas/history and printer-job completion |
| ADR-0010 | [Independent Final Pause Safety Workflow](ADR-0010-independent-final-pause-safety-workflow.md) | Accepted | [Issue #29](https://github.com/RandomDevelopment/asic-testbench/issues/29): independent terminal pause on every terminal path; explicitly depends on workflow, evaluator, and exact-target issues |
| ADR-0011 | [Third-Party Provenance Outside Executable Code](ADR-0011-third-party-provenance-outside-executable-code.md) | Accepted | [Issue #37](https://github.com/RandomDevelopment/asic-testbench/issues/37), [Issue #63](https://github.com/RandomDevelopment/asic-testbench/issues/63), [Issue #64](https://github.com/RandomDevelopment/asic-testbench/issues/64): artifact verification, third-party notices, and release SBOM/provenance |

## Cross-references

- [Project specification](../../PROJECT_SPEC.md)
- [Feature plan](../../FEATURES.md)
- [Migration architecture decisions](../architecture/migration-decisions.md)
- [Configuration profiles](../architecture/configuration-profiles.md)
- [Replay fixture plan](../migration/replay-fixture-plan.md)
- [Roadmap](../../ROADMAP.md)
