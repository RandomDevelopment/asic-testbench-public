# ADR-0004: Typed and Versioned Agent APIs

- Status: Accepted
- Date: 2026-09-17
- Accepted by: Nick Foster
- Accepted on: 2026-10-03
- Acceptance record: [Operator acceptance](acceptance-2026-10-03.json)
- Supersedes: None
- Superseded by: None

## Context

Laravel must coordinate miners and firmware tools without embedding every vendor protocol in web requests or accepting unstructured command output. ASIC.rs, VNish, HashCore Toolkit, Braiins Toolbox, and printing each have different capabilities, timeouts, errors, and evidence requirements.

A stable internal boundary is needed so adapters can evolve without making workflow state or operator authorization depend on raw CLI output.

## Decision

The miner agent, firmware worker, and print boundary expose typed, versioned request and response contracts. Each operation declares its API version, target, capabilities, timeout, authentication context, normalized result, raw-evidence references, and explicit error classification. Laravel validates the schema before dispatch and after response.

The APIs support read operations, exact-target mutations, status queries, and capability discovery. They do not expose arbitrary shell commands, unrestricted network ranges, or vendor-specific secrets. Adapter-specific parsers translate raw responses into versioned normalized records while retaining raw artifacts.

## Alternatives

### Raw CLI coupling

Laravel could invoke vendor commands and parse their output directly. This minimizes service boundaries but couples product logic to tool versions and makes authentication, timeouts, and retry classification harder to audit.

### Unversioned JSON

A single unversioned JSON shape could be easier to start with, but changing a field would silently alter parser and workflow behavior. Versioned contracts make compatibility and migration explicit.

### MCP or general-purpose agent bridge

A general bridge could provide flexible tool discovery, but it adds a broad trust and policy surface for operations that are known and narrowly scoped. Typed internal APIs are sufficient for the initial product boundary.

## Consequences

- Adapter contracts become part of the repository and must be tested with replay fixtures.
- Laravel and agents must coordinate API-version negotiation and backward-compatibility rules.
- Raw vendor output remains available for diagnosis, but normalized records are the workflow input.
- New capabilities require a contract change and explicit capability advertising.

## Security implications

- Internal APIs require authentication, schema validation, authorization, timeouts, and operation allowlists.
- Requests cannot contain arbitrary shell text or untrusted command fragments.
- Exact-target fields and leases are validated again by the executing adapter.
- Credentials, private firmware URLs, and customer data are excluded from request and response schemas or handled through approved secret references.
- API logs redact secrets and retain correlation IDs for audit.

## Testing implications

- Versioned request and response contract tests run in ordinary CI using replay fixtures.
- Parser tests cover success, failure, timeout, interruption, and identity mismatch.
- Compatibility tests verify that unsupported versions fail closed rather than being guessed.
- Hardware and vendor-tool validation remains separately authorized.

## Dependencies

- [ADR-0001: Laravel-Owned Orchestration](ADR-0001-laravel-owned-orchestration.md)
- [ADR-0003: Exact-Target Mutation Contracts](ADR-0003-exact-target-mutation-contracts.md)
- [Migration architecture decisions](../architecture/migration-decisions.md)
- [Replay fixture plan](../migration/replay-fixture-plan.md)

## Dependent work

- When separately authorized, [Issue #16](https://github.com/RandomDevelopment/asic-testbench/issues/16) creates the authenticated, versioned, read-only ASIC.rs agent contract and replay implementation and lists issue #6 as a dependency.
- When separately authorized, [Issue #30](https://github.com/RandomDevelopment/asic-testbench/issues/30) defines the versioned firmware-driver interface and lists issue #6 as a dependency.

## Supersession rules

A later operator-approved ADR may introduce a new API version or transport. It must preserve typed validation, authentication, exact-target enforcement, capability negotiation, and replayable contracts, and must document migration of existing adapters.
