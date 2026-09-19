# Replay Fixture Plan

This plan originated in the first previous-work inventory on 2026-08-16, before the private legacy archive was located. The 2026-08-22 cross-system sweep found source candidates for several fixture classes, but no raw artifact is public-safe merely because it exists.

## Completion status

Issue #5 is closed and its representative replay-fixture corpus is complete. The status column below records the completed issue #5 corpus as the source for offline contract tests; it does not reopen sanitizer or inventory work. [ADR-0005](../adr/ADR-0005-replay-fixtures-for-offline-validation.md) records the proposed replay boundary.

Create fixtures only from reviewed private captures or clearly labeled synthetic data. Before a capture becomes public, replace credentials, customer names, pool URLs and workers, serial numbers, MAC addresses, IP addresses, private firmware URLs, tokens, and report identifiers with deterministic test values.

Preserve:

- event order;
- data types;
- missing versus false values;
- timestamps relative to fixture start;
- vendor fault codes;
- response and log structure;
- the evidence needed to reproduce the expected result.

## Planned Fixtures

| Fixture | Required evidence | Expected result | Current source status |
|---|---|---|---|
| `s21/healthy-pass` | Discovery and identity reads; approved firmware; pool and settings readback; resume; complete stabilization; 30 minutes of board, chip, fan, temperature, power, hashrate, and share samples; final pause | PASS with deterministic aggregates and verified stopped state | Available in completed issue #5 corpus |
| `s21/dead-fan-startup` | Startup telemetry and raw vendor message showing a missing or stopped required fan, including code 2004 when emitted | Immediate FAIL, report evidence saved, final pause attempted | Available in completed issue #5 corpus |
| `s21/dead-hashboard-startup` | Identity plus startup observations with one required hashboard absent or inactive | Immediate FAIL naming the missing board | Available in completed issue #5 corpus |
| `s21/failed-asic-chain` | Per-chain chip detection and raw message containing chain ASIC-detection failure, including code 1005 when present | Immediate FAIL naming the affected chain | Available in completed issue #5 corpus |
| `s21/dead-chip` | Three-board observations with one chain below expected chip count, including a 107-of-108 case | Profile-dependent PASS or FAIL proving thresholds are data, not parser assumptions | Available in completed issue #5 corpus |
| `control/already-paused` | Initial paused-state readback and a successful resume with subsequent mining evidence | Workflow proceeds without a false board failure | Available in completed issue #5 corpus |
| `control/resume-remains-paused` | Resume command success followed by repeated paused-state readback and no rising hashrate or power | BLOCKED or safety-classified resume failure, not a hardware FAIL | Available in completed issue #5 corpus |
| `control/pause-verification-failure` | Pause command response followed by nonzero hashrate or power, or loss of reachability before verification | SAFETY_ATTENTION_REQUIRED | Available in completed issue #5 corpus |
| `firmware/stock-to-vnish-success` | Exact-target preflight, pinned Hashcore version, artifact hash, command plan, exit state, reboot observations, identity match, and target firmware readback | Successful verified transition | Available in completed issue #5 corpus |
| `firmware/stock-to-vnish-failure` | Hashcore failure output or ambiguous interruption with pre- and post-operation identity evidence | Retryable, blocked, or manual-recovery classification without blind reflash | Available in completed issue #5 corpus |
| `firmware/braiins-to-stock-success` | Exact one-target Braiins input, pinned tool metadata, output, reboot, rediscovery, identity match, and stock readback | Successful verified restoration | Available in completed issue #5 corpus |
| `firmware/braiins-restore-failure` | Unsupported version, tool failure, or post-reboot firmware mismatch | BLOCKED with saved recovery evidence | Available in completed issue #5 corpus |
| `firmware/post-reboot-identity-mismatch` | Expected identity manifest and conflicting rediscovery result | BLOCKED before any next-stage mutation | Synthetic fixture available in completed issue #5 corpus |
| `reporting/pass-and-fail` | Frozen run data, profile version, normalized faults, raw evidence references, and expected text/PDF fields | Stable report snapshots without private pool or network data | Available in completed issue #5 corpus |
| `reporting/versioned-correction` | Original report plus attributed sticker-rating or owner correction | New immutable report version linked to the superseded version | Available in completed issue #5 corpus |
| `printing/completed` | Submission, external job ID, accepted, processing, and completed states for one report version | COMPLETED exactly once | Available in completed issue #5 corpus |
| `printing/accepted-never-completes` | Accepted job followed by bounded polling and timeout or unknown state | UNKNOWN or FAILED, never false COMPLETED; duplicate submission prevented | Available in completed issue #5 corpus |
| `printing/manual-after-failure` | Failed automated attempt followed by attributed manual-print confirmation | MANUALLY_PRINTED without rewriting automated history | Available in completed issue #5 corpus |

## Fixture Manifest

Each replay package should include a `manifest.json` with:

- schema version;
- source class, `sanitized-capture` or `synthetic`;
- firmware family and version;
- expected parser output;
- expected workflow result;
- redaction checklist;
- hashes for every fixture file;
- provenance restricted to non-sensitive identifiers;
- source hash references into the ignored private manifest when derived from a capture.

Every promoted fixture requires a second review confirming that no credential, customer, pool, serial, MAC, private firmware, or operational network value remains.
