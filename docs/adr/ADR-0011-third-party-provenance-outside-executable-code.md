# ADR-0011: Third-Party Provenance Outside Executable Code

- Status: Accepted
- Date: 2026-09-17
- Accepted by: Nick Foster
- Accepted on: 2026-10-03
- Acceptance record: [Operator acceptance](acceptance-2026-10-03.json)
- Supersedes: None
- Superseded by: None

## Context

Firmware artifacts and third-party tools may come from private locations and may have licensing, provenance, or supply-chain requirements. The repository must not publish private URLs, embed untracked binaries, or make release evidence depend on an executable artifact that cannot be reviewed offline.

## Decision

Third-party provenance is stored as immutable release metadata outside executable application code. A provenance manifest records the artifact identifier, source class, private-location reference when authorized, content hash, signature or verification method, license, vendor, tool or firmware version, target compatibility, build or release time, and the operator or release process that admitted it.

Laravel and workers reference artifacts by manifest ID. Before use, they verify the approved cryptographic digest, reviewed admission/provenance record, and every verification requirement of the selected artifact policy. Signature verification is mandatory when that policy requires it; a missing or invalid required signature blocks use. An artifact without a vendor signature may be admitted only through an explicitly reviewed policy that defines its permitted verification method; absence of a signature is never an implicit waiver. Project release manifests and OCI images must remain signed, with required signature verification before use.

Executable code does not contain private firmware URLs, credentials, or untracked binaries. Release evidence records the manifest versions used by a test or deployment.

## Alternatives

### Embed firmware or tools in application code

Embedding makes the application large, obscures provenance, and can distribute private or licensed artifacts through source control.

### Store only a URL

A URL does not prove which bytes were used, whether the source changed, or whether the artifact was authorized for the target.

### Manual spreadsheet provenance

A spreadsheet can record human notes but cannot provide machine-verifiable hashes, signatures, compatibility checks, or release audit trails.

## Consequences

- Firmware and tool admission becomes a release process with durable metadata.
- Private artifacts require an approved access mechanism and must not be exposed in logs or reports.
- Release tests can validate manifests and hashes without downloading private artifacts.
- A missing or unverifiable provenance record blocks an automated release path.

## Security implications

- Manifests are integrity-protected and access-controlled.
- Private location references are not public URLs and are never placed in executable source.
- Credentials and signatures are handled through approved secret mechanisms.
- Artifact verification occurs before execution or deployment; a hash mismatch blocks use.

## Testing implications

- Offline tests validate manifest schema, required fields, hashes, signatures, and target compatibility.
- Missing, malformed, and mismatched provenance cases fail closed.
- Firmware execution or hardware validation remains separately authorized.

## Dependencies

- [ADR-0004: Typed and Versioned Agent APIs](ADR-0004-typed-versioned-agent-apis.md)
- [ADR-0006: Raw Evidence and Normalized Facts](ADR-0006-raw-evidence-and-normalized-facts.md)
- [Migration architecture decisions](../architecture/migration-decisions.md)
- [Configuration profiles](../architecture/configuration-profiles.md)

## Dependent work

- When separately authorized, [Issue #37](https://github.com/RandomDevelopment/asic-testbench/issues/37) verifies firmware and vendor-tool artifact version, provenance, and hashes before transition use.
- When separately authorized, [Issue #63](https://github.com/RandomDevelopment/asic-testbench/issues/63) adds complete third-party notices and redistribution metadata.
- When separately authorized, [Issue #64](https://github.com/RandomDevelopment/asic-testbench/issues/64) adds release SBOMs and end-to-end build provenance with operator-only publication.

## Supersession rules

A later operator-approved ADR may change the provenance format or signing mechanism. It must preserve immutable artifact identity, verification before use, private-location protection, and offline release validation.
