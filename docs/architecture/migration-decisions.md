# Migration Architecture Decisions

These recommendations were first recorded in the initial previous-work inventory. The later cross-system archive supplied implementation evidence that reinforces them.

The eleven records in [ADR index](../adr/index.md) were accepted by Nick Foster on 2026-10-03; [recorded provenance](../adr/acceptance-2026-10-03.json) identifies the reviewed revision. [PR #73](https://github.com/RandomDevelopment/asic-testbench/pull/73) was merged by Nickfost on `2026-10-04T01:18:06Z` as commit `819ef06974ff0e11998f99d09c735fc76b32b8dc`. Issue #6 remains open for operator closure. Issue #4 is waived and PR #71 was closed without merging. Issue #5 is complete and its replay corpus is the offline fixture source.

The individual accepted ADRs establish implementation boundaries; acceptance does not authorize implementation, merge, deployment, or hardware operations.

The [threat model](threat-model.md) maps these decisions to Compose and appliance controls,
tests and remaining release checks.

1. **Laravel owns orchestration; agents expose typed operations.** Keep product state, authorization, and audit history in Laravel. Put ASIC.rs access and firmware tools behind authenticated internal APIs that never accept arbitrary shell commands.
2. **Use a MariaDB-backed persisted state machine.** Represent each long workflow as bounded, idempotent jobs with durable stage evidence and restart reconciliation. Do not recreate the nearly 2,000-line legacy Bash controller as another long-running shell workflow.
3. **Adopt an exact-target mutation contract.** Every pool, settings, pause, resume, or firmware mutation requires an expected identity manifest, a per-miner and per-slot lease, immediate preflight readback, and post-operation verification.
4. **Version adapter and fixture contracts.** Define normalized request and response schemas for ASIC.rs, VNish, Hashcore Toolkit, Braiins Toolbox, and printing. Validate parsers in ordinary CI using replay fixtures. Network and hardware access require a separately authorized hardware-in-the-loop environment.
5. **Separate raw evidence from normalized facts.** Store immutable raw artifacts by hash, derive normalized observations and faults with parser-version metadata, and preserve both so evaluator decisions can be reproduced after parser changes.
6. **Make redaction and retention artifact-class policies.** Credentials and private firmware never enter general artifacts. Sanitization must be explicit and testable, and public fixture manifests must record whether data is synthetic or derived from a capture.
7. **Model miner, chassis, controller, and location separately.** IP is an observation; MAC and serial are historical identifiers; sticker rating and ownership are attributed chassis facts. Identity conflicts block mutation instead of overwriting history.
8. **Keep evaluation deterministic and profile-versioned.** Fault parsing, stabilization completeness, chip-count tolerance, and pass thresholds must produce the same result from the same saved evidence and profile version. Reports render frozen results instead of deciding them.
9. **Version reports independently from print jobs.** Corrected reports create new immutable versions. Print submission, acceptance, progress, completion, failure, and manual confirmation are separate persisted states with duplicate prevention.
10. **Make final pause an independent safety workflow.** Report and print failures must not suppress pause. A command acknowledgment is insufficient. Fresh state, hashrate, or power evidence must verify stopping, otherwise the run requires safety attention.
11. **Record third-party provenance outside executable code paths.** Vendor tools and firmware use reviewed manifests containing exact versions, original sources, hashes, compatibility, notices, and redistribution status. Mutable URLs or filenames are not release identity.
12. **Require source-backed fixtures before claiming compatibility.** Synthetic fixtures can develop contracts, but a driver or fault parser is not production-supported until sanitized capture replay and separately authorized hardware validation cover success, failure, interruption, and identity mismatch.

The legacy catalog shows why these boundaries matter: old scripts mixed discovery, authentication, mutation, test policy, rendering, database writes, printing, notifications, and final pause in unit-specific processes.
