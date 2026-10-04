# ADR-0005: Replay Fixtures for Offline Validation

- Status: Accepted
- Date: 2026-09-17
- Accepted by: Nick Foster
- Accepted on: 2026-10-03
- Acceptance record: [Operator acceptance](acceptance-2026-10-03.json)
- Supersedes: None
- Superseded by: None

## Context

Ordinary CI cannot contact miners, vendor services, private firmware locations, or production infrastructure. Yet parser, policy, restart, and safety behavior must be tested before a release. Issue #5 is closed and its replay-fixture work is complete; the fixture corpus is an existing repository asset that this proposal uses rather than reopening that work.

Fixtures must be distinguishable from live evidence and must not imply that a synthetic or sanitized response proves physical behavior.

## Decision

Replay fixtures are the first-class offline source for ordinary CI and local contract tests. The supported source classes are synthetic fixtures and sanitized captures of non-sensitive behavior. Each fixture manifest records its source class, provenance, redaction status, schema version, tool or firmware version when known, and the behavior it is intended to exercise.

Tests load fixtures through a replay adapter with deterministic time and response selection. False, missing, unknown, and error fields are preserved as meaningful states; tests must not normalize them into a successful live result. A fixture run is labeled replayed and cannot be written as live hardware evidence.

## Alternatives

### Production captures as the default

Real captures provide realism but can contain private network, customer, credential, or firmware metadata. Making them the default would expand the secret and privacy surface of CI.

### Live smoke tests in CI

A live test could reveal integration failures, but it would make CI depend on private infrastructure, hardware availability, network policy, and operator authorization. It would also blur the boundary between development verification and safety-critical execution.

### No fixture contract

Ad hoc fixtures could cover happy paths, but would not provide provenance, schema compatibility, or a consistent answer about whether a result is replayed or observed.

## Consequences

- Fixture files, manifests, and replay behavior become part of the repository contract.
- Tests can run without network access and can cover negative and interrupted states deterministically.
- Fixture coverage is not a substitute for separately authorized hardware validation.
- New vendor versions may require a new fixture source or an explicit compatibility note.

## Security implications

- Fixtures must not contain credentials, private firmware locations, customer data, or actionable private-network details.
- Sanitized captures require a recorded redaction boundary and must preserve the distinction between absent and false data.
- Replay tests cannot invoke arbitrary commands, discover new targets, or write to live devices.
- A failed fixture validation blocks the relevant offline contract but does not authorize a live fallback.

## Testing implications

- The fixture manifest and corpus validator run in ordinary CI.
- Contract tests cover success, false, missing, unknown, timeout, interruption, identity mismatch, and restart states.
- Parser and policy tests use replayed responses and label their evidence source.
- Hardware-in-the-loop tests remain separately authorized and are never a fallback for a failed fixture.

## Dependencies

- [ADR-0004: Typed and Versioned Agent APIs](ADR-0004-typed-versioned-agent-apis.md)
- [Issue #5](https://github.com/RandomDevelopment/asic-testbench/issues/5)
- [Replay fixture plan](../migration/replay-fixture-plan.md)
- [Current physical workflow](../operations/current-workflow.md)

## Dependent work

- When separately authorized, [Issue #40](https://github.com/RandomDevelopment/asic-testbench/issues/40) adds source-backed firmware-transition fixtures and depends on the safe replay corpus.
- Issue #5 is complete and supplies the existing replay material; this ADR does not reopen issue #5.

## Supersession rules

A later operator-approved ADR may add a fixture source class or a new replay format. It must preserve deterministic offline execution, provenance, redaction, and the prohibition on live fallback.
