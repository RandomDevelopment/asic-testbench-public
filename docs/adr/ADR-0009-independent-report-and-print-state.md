# ADR-0009: Independent Report and Print State

- Status: Accepted
- Date: 2026-09-17
- Accepted by: Nick Foster
- Accepted on: 2026-10-03
- Acceptance record: [Operator acceptance](acceptance-2026-10-03.json)
- Supersedes: None
- Superseded by: None

## Context

A completed test run, a generated report, and a printed report are different states. Coupling them makes a printer failure look like a test failure, encourages rerunning a miner, or leaves an operator unsure whether a report was produced. The physical workflow also needs a final pause that is independent of report delivery.

## Decision

Report generation and print delivery have independent persisted state machines. A completed evaluation can create an immutable report snapshot with a stable version and evidence references. A print job references that snapshot and records requested/queued, submitted, accepted, processing, completed, failed, canceled, timed-out/unknown, and manually confirmed states without changing the evaluation result. Rendering belongs to report generation, not proof of printer completion.

A report is generated from normalized facts and evidence references. Print state is idempotent and recoverable after a service or host restart. A printer failure is reported to the operator and does not trigger a new miner test.

A submitted or accepted job is not a completed print. An unknown or missing job status must not be converted into completed. Manual confirmation is recorded separately and does not turn an automated job into a success. After an ambiguous submission, reconcile the exact external job before resubmitting to prevent duplicate prints.

## Alternatives

### Inline printing

Printing directly after evaluation is simple but couples a physical safety workflow to an external device and makes retries ambiguous.

### Regenerate on every print request

Regeneration can produce a different report when profiles, parsers, or evidence availability change. It weakens historical reproducibility.

### Manual report handling

Manual export and printing avoid application state but remove auditability, retry visibility, and consistent access control.

## Consequences

- Reports and print jobs require their own rows, state transitions, and recovery rules.
- Report snapshots are versioned and tied to the evaluation profile and evidence set.
- Printer availability is an operational concern rather than a test outcome.
- Operators can reprint a historical snapshot without rerunning a miner.

## Security implications

- Report and print records require authorization and audit history.
- Reports are redacted before export and cannot expose private firmware locations, credentials, or customer data.
- Printer configuration and network details are access-controlled and excluded from report payloads.
- A print failure cannot authorize a retry of a device mutation.

## Testing implications

- Offline tests cover report generation, snapshot immutability, print queue recovery, printer failure, and restart.
- Report tests use normalized facts and replay fixtures.
- Hardware printer validation remains separately authorized and is not part of ordinary CI.

## Dependencies

- [ADR-0002: MariaDB-Backed Persisted Workflows](ADR-0002-mariadb-backed-persisted-workflows.md)
- [ADR-0008: Deterministic Profile-Versioned Evaluation](ADR-0008-deterministic-profile-versioned-evaluation.md)
- [Project specification](../../PROJECT_SPEC.md)

## Dependent work

- When separately authorized, [Issue #41](https://github.com/RandomDevelopment/asic-testbench/issues/41) defines versioned report-data schemas for frozen evaluation and final-state evidence.
- When separately authorized, [Issue #44](https://github.com/RandomDevelopment/asic-testbench/issues/44) preserves immutable report history and attributable correction versions.
- When separately authorized, [Issue #46](https://github.com/RandomDevelopment/asic-testbench/issues/46) tracks and reconciles printer jobs through verified completion.

## Supersession rules

A later operator-approved ADR may change report formats or printer integrations. It must preserve immutable report snapshots, independent print state, authorization, and the prohibition on rerunning a miner to repair printing.
