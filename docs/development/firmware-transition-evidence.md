# Firmware transition evidence and fresh readback

Issues #38 and #39 extend the [firmware driver contract](firmware-drivers.md). Laravel retains every transition attempt, its original signed target, encrypted plan, stage results, raw read artifacts and later reconciliation. A successful tool result never replaces fresh identity, firmware and configuration readback. All execution here is synthetic. No miner, vendor release, firmware bytes or hardware compatibility has been validated.

## Storage and access

The implementation reuses `target_manifests`, `target_attempts`, `target_evidence` and `target_read_artifacts`. Existing MariaDB triggers reject updates and deletes to evidence, read artifacts and manifests. Terminal attempt outcomes cannot change, and attempts cannot be deleted. There is no second blob store or new migration.

A `firmware_audit` event freezes the redacted plan, signed-target document, actor, driver version and policy at execution start. The complete plan remains encrypted in the original manifest and bound by its keyed payload hash. The public audit plan omits pool configuration and secret references. Stage events retain timestamps, parser versions and evidence references. `firmware_stage_failure` retains the stage that failed, its timing and its effect uncertainty. The outer target executor retains preflight, receipt, postflight and terminal failures even if firmware dispatch never starts.

Every new audit start records these policies inside its immutable content-hashed document:

| Policy | Value |
|---|---|
| Artifact class | `redacted-firmware-transition` |
| Retention | `retain-with-workflow` |
| Redaction | `firmware-audit-allowlist-1.0` |
| Access | `authenticated-workflow-approval` |

Retention is indefinite with the workflow. There is no automatic expiry, deletion API or force-clear operation. Backups must retain the referenced evidence tables together. Historical events remain unchanged. Repeated read-only reconciliation appends new events and preserves the original attempt's result. A repeated execution callback returns the existing attempt without repeating its mutations or audit events. A separately authorized new plan has its own manifest and history.

`ReplaySession::record` removes unknown fields and sensitive fields before hashing and insertion. It excludes credentials, reusable tokens, private URLs, pool workers and passwords, arbitrary environment data and raw exception text. Its phase names are allowlisted. Diagnostic exports apply the same redaction again to older documents. Do not pass unvalidated free text into recognized structured fields.

The vendor integration records fixed structured invocation data, pinned tool metadata, stage results, exit classifications and reboot/readback observations. `record($result, 'firmware_vendor')` stores synthetic stdout and stderr as immutable `target_read_artifacts` with operations `firmware_stdout` and `firmware_stderr`. It replaces inline output with references in the normalized event. Only the exact synthetic output vocabulary is retained; other content becomes `[redacted]`. Stream hashes cover retained redacted content. Actual vendor tools, real captures and private output are outside this policy.

## Timeline and diagnostic export

The application API is:

```php
$transitions = app(\App\Application\FirmwareTransitions::class);
$timeline = $transitions->timeline($actor, $workflowId);
$bundle = $transitions->diagnosticBundle($actor, $workflowId);
```

Both methods require `workflow-approval` and an existing workflow. The authenticated workflow UI and HTTP download routes call these methods. The result version is `firmware-audit-1.0`. `attempts` contains the manifest ID, actor, target, redacted plan and destination, original state/code/timing, and ordered `events`. Each event includes its ID, sequence, phase, timestamp and safe document.

`diagnosticBundle` adds referenced read artifacts, including upstream typed agent reads and tool streams. Each artifact must exist in the same workflow and match its retained SHA-256. Missing, foreign or corrupt evidence fails with `invalid_manifest`. Exported documents have their own `sha256`; `retained_sha256` identifies the original stored document if export redaction changes it. `bundle_sha256` hashes canonical JSON of the bundle with that one field omitted. The timeline displays original unknown attempts independently from later verified read-only observations. An observation cannot clear a mutation blocker.

## Bounded fresh readback

`TransitionReadback` performs at most five reads with at most 100 ms between attempts. The original caller deadline, manifest expiry for execution, and a ten-second upper bound still apply. Every poll checks cancellation and time before and after reading, including failed reads, and after recording. Explicit cancellation from the read client remains cancellation even if its deadline also expired. If a record callback changes the stop reason, the helper appends a corrected event for the same poll rather than rewriting the earlier event. Only transient unreachable/transport failures or an explicitly incomplete boot can trigger another read. A target or firmware mismatch fails immediately. Polling never repeats a mutation.

The persisted replay observation includes MAC, serial, controller identity, model, current IP, firmware family/version/distributor/board/hash, keyed pool/settings digests, boot completeness, pool/settings capabilities and its freshness window. It links the original typed agent observation. New rows preserve millisecond timestamps. The simulator supports pools/settings by construction; these flags describe synthetic behavior and prove no live capability.

For deterministic replay scenarios, `replay_target_states` may explicitly set `firmware_reachable`, `firmware_boot_complete` or `firmware_capabilities`. Each immediate mutation preflight checks its fresh boot and capability flags, including a second flash, pool replacement and settings application after earlier verified rediscovery. Explicit null, false, malformed or unexpected flags block the next mutation. Unknown or false capability/boot values fail closed. Absent flags use the simulator's normal supported state. The driver never fills observed firmware from the requested destination. Legacy in-memory driver sessions and retained proof without new metadata remain compatible; persisted replay always supplies freshness metadata.

A changed single IPv4 location can pass rediscovery only when every retained identity field matches. A firmware readback compares the actual firmware with the requested artifact and checks required capabilities. The final outer verification also checks the typed postflight identity and the complete configuration digests. Subsequent mutations require the current reviewed IP to match the retained final read. The historical source comparison checks stable identity while ignoring its old location. A changed IP blocks another mutation until that location is separately reviewed. Location review can append a new observation; the transition never rewrites its signed source, inventory history or frozen workflow snapshot.

Each poll appends `firmware_readback` with version `firmware-readback-1.0`, attempt number, freshness/deadline window, evidence reference and classification:

| Classification | Meaning |
|---|---|
| `verified_success` | The required identity, firmware and supplied configuration checks passed. |
| `target_mismatch` | MAC, serial, model or controller evidence conflicts. |
| `firmware_mismatch` | The reachable firmware family, version, distributor, board or artifact differs. |
| `partial_transition` | Boot/configuration/capabilities are incomplete, or stock remains when destination firmware is required. |
| `unreachable_unknown` | Reachability, freshness or the deadline prevents verification. |
| `manual_recovery_required` | Cancellation, interruption or another failure requires operator review. |

Failed observations include a manual-recovery action. Driver results retain the original versioned `blocked`/`unknown`, error code and recovery contract. A mismatch after an effect remains `unknown`, and another mutation stays blocked. Read-only recovery after expiry can append fresh evidence but cannot alter the original attempt, repeat a flash or authorize a later write.

`VerifiedTransition` checks the retained final read's freshness, boot/capabilities, hashes and upstream ownership before using destination firmware for later control actions. New metadata must follow the final driver stage, fit the actual attempt window and original deadline, and agree with the upstream observation's recorded time. The wrapper read must be stored after that observation and before its deadline, and verification must not predate the read. Nonzero SQL milliseconds are exact. A zero fraction can represent discarded SQL milliseconds, so only that second remains a possible interval. Historical proof without new metadata keeps its original enclosing-second tolerance.

## Focused validation and limits

```sh
./scripts/testing/run.sh unit --filter 'FirmwareMutationReadinessTest|FirmwareReadbackTest|FirmwareReadbackProofTest|FirmwareDriverTest|VerifiedFirmwareTest'
./scripts/testing/run.sh database --filter 'FirmwareEvidenceReviewRegressionTest|FirmwareAuditTest|FirmwareTransitionTest'
```

The dedicated tests cover transient unreachable reads without repeat installation, changed IP, swapped identity, wrong firmware/branding, incomplete or unknown boot, unknown capabilities, stale evidence, timeout/cancellation, redaction before retention, safe bundles, missing artifacts, duplicate delivery and repeated read-only reconciliation. Regressions also cover readiness changing before each later mutation, reviewed versus unreviewed IP changes, correctly hashed but inconsistent attempt/upstream/read times, and cancellation or expiry during failed reads and record callbacks. Original contract tests remain unchanged. The original integrated final-pause regression executes against current main and verifies three fresh owned/hash-checked stop sources without repeating firmware or changing the frozen result.

Complete-suite, UI, policy and release checks are still required after integration. Ordinary tests do not prove vendor binaries, physical reboot timing, real rediscovery, authenticated hardware transports, actual firmware compatibility or manual recovery on a miner. Those need reviewed captures and separately authorized [hardware validation](../operations/hardware-in-the-loop.md).
