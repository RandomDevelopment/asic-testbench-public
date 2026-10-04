# ADR-0007: Separate Miner, Chassis, Controller, and Location Identity

- Status: Accepted
- Date: 2026-09-17
- Accepted by: Nick Foster
- Accepted on: 2026-10-03
- Acceptance record: [Operator acceptance](acceptance-2026-10-03.json)
- Supersedes: None
- Superseded by: None

## Context

A miner can be identified by MAC, but a physical deployment also has a chassis, controller, slot, and location. IP addresses and discovery observations can change or conflict. Issue #4's sanitizer and inventory work was waived, but the identity problem remains and must not be confused with reopening that cancelled work.

The project requires per-MAC and per-slot locks, identity review, and history of component changes.

## Decision

The inventory model keeps separate canonical identities for miner, chassis, controller, and location. A MAC is a device-identity signal, not a complete physical identity. A slot or location is a contextual relationship that can change over time. Controller and chassis relationships are recorded separately with effective dates and evidence references.

Discovery observations and operator review create identity candidates; they do not overwrite canonical identity. Conflicts produce a review state and block exact-target mutations until resolved. Historical relationships remain available after a controller swap, relocation, or slot change.

## Alternatives

### IP as the primary identity

An IP is useful for communication but changes with DHCP and does not distinguish a controller or chassis. It is unsafe as the sole inventory key.

### One inventory row per physical unit

A single row is simple but cannot represent a controller swap, a moved chassis, or a location change without overwriting history.

### Reopen issue #4 sanitizer and inventory work

The waived issue is not a prerequisite and must not be resumed. This ADR defines only the identity boundary needed by the proposed workflow and exact-target contracts.

## Consequences

- Inventory and workflow data need relationships and history rather than one mutable descriptive row.
- Operators can see identity conflicts and resolve them explicitly.
- Exact-target manifests can refer to the canonical identity and its current location context.
- Historical reports can explain which controller, chassis, and location were associated with a run.

## Security implications

- Identity records and relationship changes require authenticated authorization and audit entries.
- Discovery data is treated as untrusted until reviewed; it cannot grant mutation authority.
- Location and customer information is access-controlled and excluded from public artifacts.
- A stale or conflicting identity blocks a write even when the network endpoint responds.

## Testing implications

- Replay fixtures cover controller swaps, location changes, duplicate MAC observations, and conflicting IP data.
- Lock tests verify per-MAC and per-slot exclusivity.
- Exact-target tests verify that unresolved identity conflicts block mutations.
- Hardware discovery is not part of ordinary CI.

## Dependencies

- [ADR-0002: MariaDB-Backed Persisted Workflows](ADR-0002-mariadb-backed-persisted-workflows.md)
- [ADR-0003: Exact-Target Mutation Contracts](ADR-0003-exact-target-mutation-contracts.md)
- [Migration architecture decisions](../architecture/migration-decisions.md)
- [Current physical workflow](../operations/current-workflow.md)

## Dependent work

- When separately authorized, [Issue #18](https://github.com/RandomDevelopment/asic-testbench/issues/18) implements durable application-owned miner identity records and conservative matching.
- When separately authorized, [Issue #19](https://github.com/RandomDevelopment/asic-testbench/issues/19) tracks timestamped identity and location history and explicitly distinguishes miner, chassis, controller, board, and location records.
- Issue #4 remains explicitly waived/not planned and is not resumed.

## Supersession rules

A later operator-approved ADR may refine the identity model or add identity signals. It must preserve separate historical relationships, conflict review, and exact-target blocking until identity is resolved.
