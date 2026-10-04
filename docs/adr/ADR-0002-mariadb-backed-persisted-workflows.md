# ADR-0002: MariaDB-Backed Persisted Workflows

- Status: Accepted
- Date: 2026-09-17
- Accepted by: Nick Foster
- Accepted on: 2026-10-03
- Acceptance record: [Operator acceptance](acceptance-2026-10-03.json)
- Supersedes: None
- Superseded by: None

## Context

A thirty-minute miner test cannot safely depend on a queue payload, process memory, or a long-running shell command. Workers can be interrupted, containers can restart, and a host can reboot while a miner is running. The application needs a durable description of what stage is active, what evidence exists, and what action is due next.

The project already selects MariaDB as the permanent system of record and intends to use database-backed Laravel queues, cache, sessions, and locks where practical.

## Decision

MariaDB is the system of record for inventory, observations, workflow state, stage evidence, artifacts, reports, print jobs, users, settings, locks, leases, and audit records. Each long workflow is represented by durable rows and append-only events. Queue payloads are scheduling hints, not the only copy of workflow state.

Laravel queue workers execute bounded, idempotent jobs. The scheduler can rebuild actionable work from MariaDB after a queue table is cleared, a worker dies, a container restarts, or the appliance reboots. A workflow row records the active stage, completed stages, evidence references, next safe action, and safety state.

## Alternatives

### Redis or another queue-only backend

A separate queue and cache backend could improve throughput, but it would add a second persistence engine before scale justifies it. Queue contents can disappear and must not be the authoritative workflow history.

### File-based state

Files could store stage snapshots and artifacts, but concurrent workers, recovery, transactions, audit history, and multi-site growth would require a second consistency model.

### External workflow engine

An external engine could provide orchestration primitives, but it would introduce another runtime and trust boundary while duplicating Laravel authorization and product rules.

## Consequences

- Database migrations and backup/restore procedures are part of the first application foundation.
- Workflow jobs must be idempotent and safe to redispatch.
- The scheduler must reconcile nonterminal runs and recover stale locks or leases.
- Important evidence is stored in rows and referenced artifacts, not only in serialized job payloads.
- Database availability affects workflow progress, so health checks and recovery behavior are product concerns.

## Security implications

- MariaDB is not exposed to the miner LAN or public network by default.
- Workflow and audit writes require authenticated Laravel authorization.
- Locks and leases include owners, expiry, heartbeats, and recovery rules to prevent concurrent mutations.
- Secrets are referenced through an approved secret mechanism and are never copied into queue payloads or workflow event text.
- Historical records are append-only where they represent evidence or audit events.

## Testing implications

- Test fresh migrations, upgrade migrations, rollback or recovery behavior, and historical-data preservation.
- Test lock exclusivity, idempotent dispatch, scheduler rebuild, worker interruption, and restart reconciliation.
- Use fixtures and simulated services in ordinary CI; do not run hardware or infrastructure tests there.

## Dependencies

- [ADR-0001: Laravel-Owned Orchestration](ADR-0001-laravel-owned-orchestration.md)
- [Project specification](../../PROJECT_SPEC.md)
- [Feature plan](../../FEATURES.md)
- [Migration architecture decisions](../architecture/migration-decisions.md)

## Dependent work

- When separately authorized, [Issue #9](https://github.com/RandomDevelopment/asic-testbench/issues/9) configures the MariaDB-backed queues, cache, sessions, and atomic locks used for durable coordination.
- When separately authorized, [Issue #23](https://github.com/RandomDevelopment/asic-testbench/issues/23) implements persisted workflow states and terminal outcomes.
- When separately authorized, [Issue #24](https://github.com/RandomDevelopment/asic-testbench/issues/24) implements bounded, idempotent jobs and scheduler reconciliation from persisted state.

## Supersession rules

A later operator-approved ADR may select a different database or split persistence by domain. It must define migration, recovery, audit preservation, and queue-rebuild behavior. Until then, MariaDB remains the accepted initial system of record.
