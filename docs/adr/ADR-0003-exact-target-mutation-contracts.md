# ADR-0003: Exact-Target Mutation Contracts

- Status: Accepted
- Date: 2026-09-17
- Accepted by: Nick Foster
- Accepted on: 2026-10-03
- Acceptance record: [Operator acceptance](acceptance-2026-10-03.json)
- Supersedes: None
- Superseded by: None

## Context

An IP address locates a miner at one moment but does not prove which physical chassis, controller, or historical miner record is intended. Firmware, pool, settings, resume, and pause operations can consume power or damage equipment when sent to the wrong target. Discovery may use a configured range, but mutation must not inherit that range.

The project safety model requires identity to be proven before any write and requires readback after important writes.

## Decision

Every mutation uses an exact-target contract. The request includes the intended miner and applicable bench slot, exact IP, expected MAC, expected model and control-board evidence where available, expected firmware state, the allowed action, and both applicable per-miner (MAC) and per-bench-slot leases. The adapter performs an immediate preflight readback, verifies the target and both applicable leases, validates their fencing tokens, executes only the allowed operation, and performs a fresh post-operation readback. It rejects stale workers after a lease is replaced; holding a lease does not replace identity verification.

Broad discovery results may suggest a target, but they never become a mutation list automatically. A missing or conflicting identity blocks the mutation. A command acknowledgment alone does not prove success.

## Alternatives

### IP-only targeting

Using the current IP as the sole target is simple but unsafe after DHCP changes, controller swaps, or duplicate miners. It cannot distinguish location from identity.

### Operator-confirmed one-off commands

An operator could approve each command manually, but manual confirmation does not replace machine-verifiable identity, leases, readback, or restart-safe recovery.

### Blind retries

Retrying a firmware or configuration operation until it appears to work can repeat a partially completed mutation. Exact-target state and idempotency checks are required before retrying.

## Consequences

- Some otherwise reachable miners are blocked until identity evidence is sufficient.
- Adapters need target manifests, lease checks, preflight and postflight parsers, and explicit retry classifications.
- Workflows must preserve the target contract with the run and audit event.
- A missing sticker rating does not by itself block a mutation, but unresolved target identity does.

## Security implications

- Target manifests and leases are authorization inputs and must be authenticated and integrity-protected.
- Discovery ranges, wildcards, and untrusted operator input cannot be passed to mutation adapters.
- Vendor commands are allowlisted and constructed from validated fields; arbitrary command strings are rejected.
- Failed preflight, identity mismatch, stale lease, or missing readback blocks the next mutation.
- Mutation evidence records the expected and observed identity without storing secrets.

## Testing implications

- Replay fixtures cover identity match, identity mismatch, stale lease, already-paused, resume-remains-paused, pause-verification failure, and post-reboot mismatch.
- Contract tests verify that discovery-only requests cannot invoke mutation operations.
- Restart tests verify that an interrupted mutation is classified before any retry.
- Hardware-in-the-loop validation remains separately authorized.

## Dependencies

- [ADR-0001: Laravel-Owned Orchestration](ADR-0001-laravel-owned-orchestration.md)
- [ADR-0002: MariaDB-Backed Persisted Workflows](ADR-0002-mariadb-backed-persisted-workflows.md)
- [Migration architecture decisions](../architecture/migration-decisions.md)
- [Current physical workflow](../operations/current-workflow.md)

## Dependent work

- When separately authorized, [Issue #22](https://github.com/RandomDevelopment/asic-testbench/issues/22) adds per-MAC and per-slot leases and retains exact preflight identity as a separate safety requirement.
- When separately authorized, [Issue #36](https://github.com/RandomDevelopment/asic-testbench/issues/36) implements the exact-target manifest contract for pool, settings, resume, pause, and firmware mutations and explicitly depends on the accepted exact-target ADR.
- Issue #4 was explicitly waived/not planned and is not a prerequisite. Issue #5 is complete and provides offline identity/control fixtures.

## Supersession rules

A later operator-approved ADR may refine the identity fields or lease mechanism. It must preserve the exact-target, preflight, post-operation readback, and block-on-ambiguity rules unless it explicitly replaces them with an equivalent safety contract.
