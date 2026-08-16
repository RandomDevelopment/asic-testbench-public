# Previous Work Inventory

## Scope and Safety

This inventory covers `C:\Users\CodexWorkstation\source\asic-testbench` at commit
`12bb5b3`. The working tree, ignored files, hidden files, all local and remote Git
refs, and historical Git paths were enumerated on 2026-08-16.

The directory contains planning and policy documents only. It does not contain
the previous miner-testing scripts, reports, database rows, captured API
responses, logs, private firmware, vendor binaries, or printer artifacts that
were expected for migration. No scripts were executed, and no network scan,
miner contact, firmware operation, or print action was performed.

The inventory inspected file metadata and document content. No credential,
customer, pool, serial-number, MAC-address, or private-firmware source was found.
The IP addresses and MAC addresses shown in `PROJECT_SPEC.md` are illustrative
examples, not imported operational records.

Raw previous-work folders must remain outside public Git history when they
contain customer information, credentials, real pool configuration, private
firmware, or other sensitive material. The existing `.gitignore` reserves
`previous-work-private/`, `private-import/`, `firmware-private/`,
`vendor-tools/`, and `firmware-artifacts/` for local-only material.

## File Inventory

| Path | Type | Purpose | Sensitive material | Still useful | Supported component | Disposition |
|---|---|---|---|---|---|---|
| `.gitignore` | Git ignore rules | Prevents credentials, raw imports, vendor tools, and firmware artifacts from entering public history. | None. It names private storage classes but contains no private values. | Yes | Repository safety and artifact supply chain | Keep public and extend when new private import locations are introduced. |
| `README.md` | Markdown | Product overview, planned stack, safety model, profiles, and distribution summary. | None | Yes | Product onboarding and repository orientation | Keep public. |
| `MANIFESTO.md` | Markdown | Defines identity, mutation, evidence, reporting, printing, and final-pause principles. | None | Yes | Cross-cutting safety policy | Keep public and use as review criteria. |
| `FEATURES.md` | Markdown | Defines first-release capabilities, later work, and non-goals. | None | Yes | Product scope and release planning | Keep public. |
| `ROADMAP.md` | Markdown | Tracks phases from planning through public release. | None | Yes | Delivery planning | Keep public; the previous-work and replay items remain incomplete until actual source artifacts are supplied and sanitized. |
| `PROJECT_SPEC.md` | Markdown | Detailed product, data model, workflow, driver, evidence, reporting, printing, appliance, and testing specification. | No operational secrets. Contains synthetic example IP and MAC values. | Yes | All planned components | Keep public. Extract approved decisions into ADRs and executable contracts during implementation. |
| `THIRD_PARTY.md` | Markdown | Defines provenance, pinning, hashing, and redistribution policy for vendor tools and firmware. | None | Yes | Firmware worker, release pipeline, and artifact catalog | Keep public. Vendor binaries, private firmware, and download credentials remain private artifacts. |
| `UNLICENSE` | License text | Licenses original ASIC Testbench source code. | None | Yes | Repository governance | Keep public. It does not apply to third-party tools or firmware. |
| `docs/architecture/configuration-profiles.md` | Markdown | Defines MegaMiner, Random Development, and generic/custom profile boundaries. | No secrets; only non-secret policy examples. | Yes | Configuration profiles, firmware catalog, pools, settings, and reports | Keep public. Store credentials and customer records outside source control. |
| `docs/migration/previous-work-inventory.md` | Markdown | Records migration evidence, gaps, replay candidates, and architecture implications. | None | Yes | Migration planning and fixture acquisition | Keep public and update when actual private artifacts become available. |
| `docs/operations/current-workflow.md` | Markdown | Records the approved physical test sequence, outcomes, fail-fast behavior, and terminal pause requirements. | None | Yes | Workflow engine, evaluator, reporting, and final-pause handling | Keep public and translate into state-machine acceptance tests. |

## Missing Expected Material

No files in the reviewed directory satisfy the expected previous-work categories:

- Bash miner-testing scripts.
- PowerShell pool or firmware scripts.
- ASIC.rs captures or command examples.
- Miner-testing skill instructions.
- Existing database rows or miner inventories.
- Text or PDF report templates.
- Printer scripts or queue-recovery procedures.
- Healthy or faulty S21 logs.
- VNish, stock Bitmain, Braiins OS, or LuxOS response captures.
- HashCore Toolkit or Braiins Toolbox commands and outputs.
- Pause, resume, stopped-state, or print-completion evidence.

These gaps prevent source-backed parser fixtures, fault-code validation, exact
vendor command reconstruction, and report-layout migration. They do not prevent
the team from defining safe contracts and synthetic fixture schemas.

## Reusable Scripts and Functions

There are no executable scripts or implemented functions in the reviewed
directory, so no code can be reused directly.

The following documented behaviors are reusable as requirements to reimplement:

- Read-only discovery over an explicitly configured range.
- Identity matching using MAC, serial, model, board, and operator evidence.
- Exact-target locking before any configuration or firmware write.
- Complete pool-list replacement followed by entry-by-entry readback.
- Resume followed by operational-state verification.
- Bounded stabilization with fail-fast fan, board, chain, chip, and temperature checks.
- Thirty continuous minutes of persisted sampling for a routine PASS.
- Deterministic evaluation from saved observations and a versioned profile.
- Immutable report generation and versioned corrections.
- Print submission separated from printer-confirmed completion.
- Final pause attempted independently of report or print success, followed by stopped-state verification.

These are process definitions, not reusable implementations. Their first code
form should be tests and adapter contracts rather than a new monolithic script.

## Obsolete or Duplicate Files

No duplicate or obsolete file exists in the current working tree.

Git history contains `PROJECT_BIBLE.md`, which was renamed to
`PROJECT_SPEC.md` and then deleted. It is an obsolete historical pathname, not a
second specification to restore or migrate. No other historical path contains
previous miner-testing implementation or evidence.

## Proposed Replay Samples

The following fixtures should be created only from reviewed private captures or
from clearly labeled synthetic data. Before a capture becomes public, replace
credentials, customer names, pool URLs and workers, serial numbers, MAC
addresses, IP addresses, private firmware URLs, tokens, and report identifiers
with deterministic test values. Preserve event order, data types, missing versus
false values, timestamps relative to fixture start, fault codes, and vendor
response structure.

| Fixture | Required evidence | Expected result | Current source status |
|---|---|---|---|
| `s21/healthy-pass` | Discovery and identity reads; approved firmware; pool and settings readback; resume; complete stabilization; 30 minutes of board, chip, fan, temperature, power, hashrate, and share samples; final pause. | PASS with deterministic aggregates and verified stopped state. | Proposed; no capture present. |
| `s21/dead-fan-startup` | Startup telemetry and raw vendor message showing a missing or stopped required fan, including code 2004 when the firmware emits it. | Immediate FAIL, report evidence saved, final pause attempted. | Proposed; no capture present. |
| `s21/dead-hashboard-startup` | Identity plus startup observations with one required hashboard absent or inactive. | Immediate FAIL naming the missing board. | Proposed; no capture present. |
| `s21/failed-asic-chain` | Per-chain chip detection and raw message containing chain ASIC-detection failure, including code 1005 when present. | Immediate FAIL naming the affected chain. | Proposed; no capture present. |
| `s21/dead-chip` | Three-board observations with one chain below expected chip count, including a 107-of-108 case. | Profile-dependent PASS or FAIL proving thresholds are data, not parser assumptions. | Proposed; no capture present. |
| `control/already-paused` | Initial paused-state readback and a successful resume with subsequent mining evidence. | Workflow proceeds without a false board failure. | Proposed; no capture present. |
| `control/resume-remains-paused` | Resume command success followed by repeated paused-state readback and no rising hashrate or power. | BLOCKED or safety-classified resume failure, not a hardware FAIL. | Proposed; no capture present. |
| `control/pause-verification-failure` | Pause command response followed by nonzero hashrate or power, or loss of reachability before verification. | SAFETY_ATTENTION_REQUIRED. | Proposed; no capture present. |
| `firmware/stock-to-vnish-success` | Exact-target preflight, pinned HashCore version, artifact hash, command plan, exit state, reboot observations, identity match, and target firmware readback. | Successful verified transition. | Proposed; no capture present. |
| `firmware/stock-to-vnish-failure` | HashCore failure output or ambiguous interruption with pre- and post-operation identity evidence. | Retryable, blocked, or manual-recovery classification without blind reflash. | Proposed; no capture present. |
| `firmware/braiins-to-stock-success` | Exact one-target Braiins input, pinned tool metadata, output, reboot, rediscovery, identity match, and stock readback. | Successful verified restoration. | Proposed; no capture present. |
| `firmware/braiins-restore-failure` | Unsupported version, tool failure, or post-reboot firmware mismatch. | BLOCKED with saved recovery evidence. | Proposed; no capture present. |
| `firmware/post-reboot-identity-mismatch` | Expected identity manifest and conflicting rediscovery result. | BLOCKED before any next-stage mutation. | Proposed; no capture present. |
| `reporting/pass-and-fail` | Frozen run data, profile version, normalized faults, raw evidence references, and expected text/PDF field values. | Stable report snapshots with no private pool or network data. | Proposed; no templates or reports present. |
| `reporting/versioned-correction` | Original report plus attributed sticker-rating or owner correction. | New immutable report version linked to the superseded version. | Proposed; no report history present. |
| `printing/completed` | Submission, external job ID, accepted, processing, and completed states for one report version. | COMPLETED exactly once. | Proposed; no printer record present. |
| `printing/accepted-never-completes` | Accepted job followed by bounded polling and timeout or unknown state. | UNKNOWN or FAILED, never false COMPLETED; duplicate submission prevented. | Proposed; no printer record present. |
| `printing/manual-after-failure` | Failed automated attempt followed by attributed manual-print confirmation. | MANUALLY_PRINTED without rewriting automated history. | Proposed; no printer record present. |

Each replay package should include a `manifest.json` with schema version, source
class (`sanitized-capture` or `synthetic`), firmware family and version,
expected parser output, expected workflow result, redaction checklist, file
hashes, and provenance restricted to non-sensitive identifiers.

## Recommended Architecture Decisions

These recommendations are informed by the documented lessons in the repository,
not by inspected previous-work source code, because no such code or evidence is
present.

1. **Laravel owns orchestration; agents expose typed operations.** Keep product state, authorization, and audit history in Laravel. Put ASIC.rs access and firmware tools behind authenticated internal APIs that never accept arbitrary shell commands.
2. **Use a MariaDB-backed persisted state machine.** Represent each long workflow as bounded, idempotent jobs with durable stage evidence and restart reconciliation. Do not recreate a long-running shell workflow.
3. **Adopt an exact-target mutation contract.** Every pool, settings, pause, resume, or firmware mutation requires an expected identity manifest, a per-miner and per-slot lease, immediate preflight readback, and post-operation verification.
4. **Version adapter and fixture contracts.** Define normalized request and response schemas for ASIC.rs, VNish, HashCore Toolkit, Braiins Toolbox, and printing. Validate parsers in ordinary CI using replay fixtures only; network and hardware access require a separately authorized hardware-in-the-loop environment.
5. **Separate raw evidence from normalized facts.** Store immutable raw artifacts by hash, derive normalized observations and faults with parser-version metadata, and preserve both so evaluator decisions can be reproduced after parser changes.
6. **Make redaction and retention artifact-class policies.** Credentials and private firmware never enter general artifacts. Sanitization must be explicit and testable, and public fixture manifests must record whether data is synthetic or derived from a capture.
7. **Model miner, chassis, controller, and location separately.** IP is an observation; MAC and serial are historical identifiers; sticker rating and ownership are attributed chassis facts. Identity conflicts block mutation rather than overwriting history.
8. **Keep evaluation deterministic and profile-versioned.** Fault parsing, stabilization completeness, chip-count tolerance, and pass thresholds produce the same result from the same saved evidence and profile version. Reports render frozen results rather than deciding them.
9. **Version reports independently from print jobs.** Corrected reports create new immutable versions. Print submission, acceptance, progress, completion, failure, and manual confirmation are separate persisted states with duplicate prevention.
10. **Make final pause an independent safety workflow.** Report and print failures must not suppress pause. A command acknowledgment is insufficient; fresh state, hashrate, or power evidence must verify stopping, otherwise the run requires safety attention.
11. **Record third-party provenance outside executable code paths.** Vendor tools and firmware use reviewed manifests containing exact versions, original sources, hashes, compatibility, notices, and redistribution status. Mutable URLs or filenames are not release identity.
12. **Require source-backed fixtures before claiming compatibility.** Synthetic fixtures can develop contracts, but a driver or fault parser is not production-supported until sanitized capture replay and separately authorized hardware validation cover success, failure, interruption, and identity mismatch.

## Follow-Up Acquisition Checklist

When actual previous-work material is made available, review it in a private,
non-Git location and update this document with one row per useful file. Record
its relative path, type, purpose, sensitive-data classes, reuse value, supported
component, and disposition. Do not copy a raw file into this repository merely
to inspect or sanitize it.

Prioritize acquisition in this order:

1. Healthy and terminal-fault S21 captures needed for read-only parser work.
2. Pause, resume, pool, and settings request/readback pairs.
3. Existing report templates and printer state histories.
4. HashCore and Braiins transition plans, outputs, versions, and artifact provenance.
5. Historical database rows or inventories needed to test identity matching and duplicate handling.

Every candidate replay sample requires a second review confirming that no
credential, customer, pool, serial, MAC, private firmware, or operational
network value remains.
