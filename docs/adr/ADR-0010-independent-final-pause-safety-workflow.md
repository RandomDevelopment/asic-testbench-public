# ADR-0010: Independent Final Pause Safety Workflow

- Status: Accepted
- Date: 2026-09-17
- Accepted by: Nick Foster
- Accepted on: 2026-10-03
- Acceptance record: [Operator acceptance](acceptance-2026-10-03.json)
- Supersedes: None
- Superseded by: None

## Context

The current physical workflow pauses a miner before moving to the next unit. The paused state must remain visible and enforced across a browser refresh, worker restart, container restart, or host reboot. A pause implemented only inside a long-running shell or coupled to report generation can be lost or skipped when another stage fails. Resume is a separate, explicitly authorized mutation; restart reconciliation must not blindly resume or mutate a paused unit.

## Decision

Final pause is an independent, persisted safety workflow with an explicit state machine. A terminal test outcome requests a pause for the exact target; the pause job performs identity preflight, executes the allowlisted pause operation, and verifies fresh readback. The workflow records paused, already-paused, pause-failed, and unresolved states. PASS, FAIL, BLOCKED, ABORTED, CONTAMINATED, timeout, and internal-error outcomes request final pause unless a separately authorized and persisted leave-running policy explicitly applies.

The safety workflow does not depend on report generation or print completion. A report or printer failure does not cancel a required pause. A restart or interrupted job reconciles the persisted safety state before the unit can be marked complete or moved; it must not blindly resume or mutate a paused unit. Resume is a separate, explicitly authorized exact-target action. Final-pause verification records verified stopped or safety attention required without changing the frozen test outcome.

## Alternatives

### Inline pause in the test script

An inline command is easy to overlook during interruption and couples safety to the test process that may have already failed.

### Best-effort pause without persisted state

A best-effort request cannot prove whether the miner was paused after a restart or command timeout.

### Pause before every test

Pausing before every test changes the intended workflow and can interfere with setup, firmware, or configuration operations. The proposed rule is a terminal final pause tied to the exact target and outcome.

## Consequences

- A pause failure blocks completion and movement until an operator resolves it.
- The workflow stores target identity, lease, command result, readback, and timestamps.
- Report and print failures remain separate from safety completion.
- Operators need a clear recovery path for already-paused and unresolved states.

## Security implications

- Pause and resume are authenticated, authorized, exact-target mutations.
- A stale lease, identity mismatch, or missing readback blocks the operation.
- Arbitrary command strings and broad target ranges are rejected.
- Safety events are append-only audit records and must not contain credentials.

## Testing implications

- Replay fixtures cover pause success, already-paused, pause failure, restart during pause, blocked or unresolved outcomes, and restart reconciliation without blind resume.
- Restart reconciliation tests run without live miners.
- Hardware-in-the-loop validation remains separately authorized.

## Dependencies

- [ADR-0002: MariaDB-Backed Persisted Workflows](ADR-0002-mariadb-backed-persisted-workflows.md)
- [ADR-0003: Exact-Target Mutation Contracts](ADR-0003-exact-target-mutation-contracts.md)
- [ADR-0009: Independent Report and Print State](ADR-0009-independent-report-and-print-state.md)
- [Current physical workflow](../operations/current-workflow.md)

## Dependent work

- When separately authorized, [Issue #29](https://github.com/RandomDevelopment/asic-testbench/issues/29) implements independent terminal pause and stopped-state verification on every terminal path and lists issues #23, #24, #27, and #36 as dependencies.

## Supersession rules

A later operator-approved ADR may refine pause triggers or recovery states. It must preserve exact-target verification, persisted safety state, restart reconciliation, and the rule that reporting failure cannot cancel a required pause.
