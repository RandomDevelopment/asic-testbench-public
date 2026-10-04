# ADR-0008: Deterministic Profile-Versioned Evaluation

- Status: Accepted
- Date: 2026-09-17
- Accepted by: Nick Foster
- Accepted on: 2026-10-03
- Acceptance record: [Operator acceptance](acceptance-2026-10-03.json)
- Supersedes: None
- Superseded by: None

## Context

A test result is meaningful only when the evaluation profile, firmware, tool, and input evidence are known. The project uses profile versions and expects historical results to remain reproducible. A latest-profile rule would make old results change when a profile is edited, while free-form notes cannot drive deterministic pass, fail, warning, or unresolved states.

## Decision

Each evaluation run binds to an immutable profile version and a manifest of compatible firmware, tool, parser, and input-evidence versions. The profile defines criteria, thresholds, required fields, and handling of false, missing, unknown, or inapplicable values. The result records the profile version, tool and firmware versions, normalized-fact references, criteria outcomes, and overall state.

Changing a profile creates a new version and does not rewrite historical results. Re-evaluation is a new result that references the prior run and explains the version change. A result is not promoted to pass when required evidence is missing or ambiguous.

## Alternatives

### Evaluate against the latest profile

This is convenient for current operations but changes the meaning of historical results and makes release evidence non-reproducible.

### Manual operator grading

Manual grading can capture expert judgment but cannot provide deterministic CI, repeatable reports, or a reliable restart-safe workflow boundary.

### Free-form thresholds in settings

Unstructured thresholds are easy to edit but lack schema validation, version history, compatibility checks, and testable criteria.

## Consequences

- Profile versions and compatibility manifests are persisted with each run.
- Evaluation code and fixtures must cover false, missing, unknown, and inapplicable states.
- A profile change requires an explicit migration or compatibility statement.
- Historical results remain explainable even when current tools or firmware differ.

## Security implications

- Profile and compatibility manifests are authenticated and integrity-protected.
- Evaluation cannot invoke arbitrary commands or discover targets.
- A missing required fact blocks a pass and must be visible in the report.
- Operator overrides, if introduced later, require separate authorization and audit history.

## Testing implications

- Deterministic evaluation tests use replay fixtures and pinned profile versions.
- Tests cover threshold boundaries, missing evidence, false values, unknown values, and version incompatibility.
- Migration tests verify that old runs retain their original evaluation.
- Hardware and vendor-tool validation remains separately authorized.

## Dependencies

- [ADR-0002: MariaDB-Backed Persisted Workflows](ADR-0002-mariadb-backed-persisted-workflows.md)
- [ADR-0006: Raw Evidence and Normalized Facts](ADR-0006-raw-evidence-and-normalized-facts.md)
- [Configuration profiles](../architecture/configuration-profiles.md)
- [Project specification](../../PROJECT_SPEC.md)

## Dependent work

- When separately authorized, [Issue #25](https://github.com/RandomDevelopment/asic-testbench/issues/25) adds versioned stabilization and timed-test profiles and preserves the exact profile version for each run.
- When separately authorized, [Issue #27](https://github.com/RandomDevelopment/asic-testbench/issues/27) implements deterministic startup and runtime evaluation against those versioned profiles and saved evidence.

## Supersession rules

A later operator-approved ADR may change profile semantics or compatibility rules. It must preserve immutable historical evaluation versions, explicit missing-data behavior, and deterministic replay.
