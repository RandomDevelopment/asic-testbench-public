# ADR-0001: Laravel-Owned Orchestration with Typed Internal Agents

- Status: Accepted
- Date: 2026-09-17
- Accepted by: Nick Foster
- Accepted on: 2026-10-03
- Acceptance record: [Operator acceptance](acceptance-2026-10-03.json)
- Supersedes: None
- Superseded by: None

## Context

The previous automation mixed discovery, authentication, mutation, test policy, rendering, database writes, printing, notifications, and final pause in unit-specific processes. That shape is difficult to resume after a browser refresh, worker restart, container restart, or host reboot. It also makes authorization and audit history depend on the place where a command happens to run.

ASIC Testbench needs one product owner for workflow state, operator approvals, and historical evidence while keeping miner protocols and vendor tools behind bounded internal services. The application must remain Laravel and Livewire based; a second application stack is outside this proposal.

## Decision

Laravel owns orchestration, product state, authorization, audit history, and the operator-facing workflow. Long-running work is divided into bounded jobs that read and update persisted workflow state. The miner agent and firmware worker expose authenticated, typed operations rather than accepting arbitrary shell commands or broad network targets.

The Laravel scheduler reconciles interrupted runs from MariaDB and dispatches the next safe action. Agents perform narrowly scoped reads and mutations, return structured results, and require exact-target preflight and readback. Laravel remains the source of truth even when an adapter or vendor tool is the execution mechanism.

## Alternatives

### Agent-owned orchestration

The agent could own the entire workflow and expose only a status stream to Laravel. This reduces application coordination but duplicates authorization, recovery, audit, and operator-review rules in a service that has direct device access. A failure in that service would obscure product state.

### One long-running shell controller

A shell workflow could call vendor tools directly and preserve the historical operating style. It would be familiar for one-off runs but would not provide durable stage evidence, bounded retries, restart reconciliation, or a clear authorization boundary.

### Separate application stack

A second web or API stack could own orchestration while Laravel remains a UI. This would introduce another runtime, deployment surface, data model, and security boundary without solving the workflow problem.

## Consequences

- Laravel application code must model workflow stages, idempotency keys, leases, evidence, and recovery actions.
- Workers and agents need stable request and response contracts and explicit timeout and error behavior.
- Browser requests stay short; the scheduler and queue carry bounded work.
- The miner agent and firmware worker remain separate deployment units with different privileges and dependencies.
- Existing planning documents that describe Laravel as the source of truth are reinforced rather than replaced.

## Security implications

- Internal APIs require authentication, request-schema validation, authorization, rate and concurrency controls, and an allowlist of supported operations.
- A mutation request must carry an exact target and expected identity; a discovery range is never converted into a write target list.
- Vendor commands are constructed by trusted adapters, not accepted as arbitrary shell strings.
- Credentials and private firmware locations must not appear in workflow payloads, logs, command plans, or artifacts.
- Every mutation records actor, target identity, intended change, tool, result, readback, and timestamps.

## Testing implications

- Ordinary CI uses typed contract tests and replay fixtures for agent and worker boundaries.
- Restart and reconciliation tests use persisted workflow rows and simulated worker interruption.
- Exact-target, lease, idempotency, and readback behavior are tested without live miners.
- Hardware-in-the-loop tests remain separately authorized and isolated from ordinary CI.

## Dependencies

- [Migration architecture decisions](../architecture/migration-decisions.md)
- [Project specification](../../PROJECT_SPEC.md)
- [Feature plan](../../FEATURES.md)
- [Configuration profiles](../architecture/configuration-profiles.md)

## Dependent work

- When separately authorized, [Issue #7](https://github.com/RandomDevelopment/asic-testbench/issues/7) implements the Laravel application foundation and explicitly identifies the issue #6 ADRs as its architecture boundary.
- The internal-agent boundary also informs later identity, workflow, and firmware work; their numbered dependents are recorded in the related ADRs.
- Issue #4 was explicitly waived/not planned and is not a prerequisite. Issue #5 is complete and supplies replay material, but neither changes this proposal's status.

## Supersession rules

A later operator-approved ADR may change the ownership or service boundary. It must name this ADR, explain the migration of persisted state and APIs, and preserve historical workflow and audit records. This record remains Accepted until an operator-approved supersession changes its status.
