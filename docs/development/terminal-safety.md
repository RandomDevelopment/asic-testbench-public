# Independent terminal safety

Issue #29 adds `terminal-safety-1.0`. Every newly frozen PASS, FAIL, BLOCKED, ABORTED, or CONTAMINATED result requests a persisted final pause after the result transaction commits. Timeout and internal-error results use the same path. There is no leave-running policy or browser override.

`terminal_safety_requests` holds the current bounded work item. `terminal_safety_events` is an append-only, content-hashed history of requests, attempts, target manifests, retry decisions, readings, and completion. The test outcome and its timestamp remain frozen. Report and print work do not authorize, cancel, or gate this job. The workflow reconciler finds terminal runs missing a request and rebuilds lost queue hints without an open browser. A unique request per run and an expected attempt number prevent duplicate delivery from repeating an effect.

The job has a ten-second application deadline and a fifteen-second queue timeout. Each automatic request permits three write attempts within 120 seconds. Application deadlines also stop at the request's expiry. Only a target attempt recorded as blocked before any mutation, with a transport, timeout, or busy result, may automatically retry. Acknowledgement without matching stopped readback becomes an unknown target outcome and requires attention. Unknown or interrupted mutations are never automatically replayed.

Every cancellation checkpoint reads the current attempt token and workflow version together. It compares both strictly with the claimed values and checks the original deadline before and after that read. A missing request, cleared or replaced token, changed workflow version, or deadline reached during the read cancels the stale worker. The check does not cache authority between checkpoints or replace the separate identity, authorization and paired-lease guards.

Reconciliation expires pending requests after their 120-second window even when no queue worker consumes them. It records timeout attention without dispatching another mutation. Before verified completion commits, the same transaction repeats current exact-target and operator-authorization checks while holding the identity registry lock. A concurrent controller replacement or authorization loss cannot inherit an earlier stopped-state proof.

The worker renews its existing paired leases before planning. An expired, displaced, or conflicting lease requires operator attention. It reuses the signed exact-target pause manifest, current operator authorization, immediate identity preflight, original fencing checks, and typed replay mutation from [exact targets](exact-targets.md). No hardware operation or external network request is added.

## Fresh stopped-state evidence

After the typed pause is verified, the worker collects a separate fresh identity and runtime reading through the targeted replay client. It records `stopped-evidence-1.0`, source class, observation time, identity, mining and pause flags, measurement capabilities, hashrate, power, fan speeds, and exactly three distinct read-artifact references in identity, runtime, and metrics order. The metrics artifact uses `replay-stop-metrics-1.0`, records its capture time and fresh runtime reference, and identifies whether values came from the synthetic runtime model or explicit replay state. These modeled values are synthetic observations, not physical measurements. It checks current authorization, reviewed identity, and both leases before and after collecting evidence.

Stopping requires `mining=false` and `paused=true`. Every declared hashrate or power capability must supply a finite, nonnegative zero reading. Declared fan capability must provide at least one bounded RPM value; an empty list requires attention. Cooling fans may remain active. An unavailable declared measurement cannot become zero. Unsupported measurements are explicitly null and use the best available runtime evidence. That fallback does not claim measured zero power. The built-in adapter supplies synthetic measurements only; it proves software behavior, not physical power consumption or ASIC.rs compatibility.

Every source artifact must belong to this workflow, have the expected operation and matching content hash, and have a capture time after verification starts and before its deadline. The saved raw identity, runtime, capabilities, and metric values must match the proof exactly. The proof time is the earliest of its three source times. Empty, duplicate, missing, cross-run, stale, future, wrong-operation, or mismatched references cannot complete the workflow. Wrong target, missing status, nonzero supported measurements, authorization loss, or malformed evidence requires safety attention. The frozen evaluation result remains unchanged.

The reviewed-identity guard checks the current canonical miner, chassis, controller, model, identifiers, and IP. When the current observation differs from the run's frozen intake observation, its firmware family and version must also match the signed pause manifest. A new review with contradictory or missing firmware requires safety attention, including when it arrives after stopped readback but before completion commits. The unchanged intake observation remains historical across a verified firmware transition. Fresh retained readback must still prove the signed destination firmware; historical firmware cannot replace it.

On success the safety job records the hashed proof, advances through `verifying_stopped` to `complete`, and releases the paired leases. On failure it records `attention_required`, moves to `safety_attention` without requiring a surviving lease, and leaves completion unset. The Workflows page prioritizes these runs and identifies their miner and slot.

## Recovery

Claiming work reserves a write attempt before planning. If the worker stops before linking a manifest to its request, reconciliation returns that reservation and clears the old token. Repeated interruptions cannot exhaust the three-write budget without a linked plan. Recovery preserves the original expiry and attempt limit, and the append-only event keeps the interrupted claim's original counter and token. A stale worker cannot send a pause after its token is cleared. Once a plan is linked, its attempt remains charged even if target execution has not started.

Reconciliation restores the same two-second retry delay when a worker stops after persisting a blocked transport, timeout, or busy result but before scheduling its retry. The request must still have an unused write attempt and more than two seconds before expiry. Recovery retains the original target attempt and its evidence, then uses a new signed plan for the retry. Other blocked results and exhausted budgets require attention.

An interrupted job whose target pause was already recorded verified can collect new readback without sending another pause, including after its last permitted write attempt. Read-only recovery preserves the write-attempt counter, claims a new token, and gets a fresh application deadline bounded by the original request expiry. It still requires current authorization, exact identity, paired leases, and three fresh retained sources before completion. A verified historical manifest is an evidence reference for that read, not fresh write authority. An unclaimed plan can start a new bounded attempt. A running or unknown target attempt remains unresolved and is never retried as a new write.

An authenticated operator can request another bounded safety attempt with an attributed reason after reviewing the miner and restoring safe target ownership. This reacquires paired leases using the existing identity and slot guards, then renews both for sixty seconds before queueing the retry. A still-active claim retains its fences and receives the full renewal period. The worker must still renew current ownership when it starts; a queue delay beyond that period requires attention. A known blocked attempt receives a new signed plan; a verified pause receives read-only verification. The application rejects this action while the previous target mutation remains running or unknown. Preserve its evidence and use a separately reviewed exact-target recovery procedure; this issue does not invent a general unknown-mutation resolution or physical recovery command.

Do not move a miner while stopped state is unresolved. No UI action marks it stopped without evidence. Future hardware validation needs separate authorization and capability-specific captured fixtures.

## Verification

The first stopped-evidence test commit is `1b613cf`. On the supplemental PHP 8.4 runtime the seven tests failed with exit 2 because `StoppedEvidence` did not exist, then passed with 19 assertions after implementation. Database behavior tests were committed in `e2cd3ef` before the safety service and migrations. A missing Docker binary is an unavailable database check, not a failing behavior proof.

Target substitution and expired ownership use separate database tests. Each starts its own resumed target; a miner left in safety attention still has an incomplete workflow and cannot start another run merely to prepare an expiry fixture.

Run the canonical disposable checks:

```sh
./scripts/testing/run.sh unit --filter StoppedEvidenceTest
./scripts/testing/run.sh database --filter TerminalSafetyTest
./scripts/testing/run.sh test
./scripts/testing/run.sh browser
./scripts/testing/run.sh format
./scripts/testing/run.sh analyse
./scripts/testing/run.sh policy
./scripts/ci/run.sh full
```

Coverage includes all terminal outcomes, acknowledgement without stopping, nonzero power, target substitution, concurrent reviewed firmware changes before completion, expired ownership, known no-effect retry and interrupted retry scheduling, repeated unlinked-plan interruptions, stale-worker cancellation before and after plan creation, linked-plan budget preservation, duplicate delivery, queue reconstruction, restart after a committed first or final pause attempt, expired recovery, unresolved-write blockers, authorization recovery, immutable evidence, and report/print failure independence. Canonical PHP 8.5, MariaDB locking, browser execution, cleanup, and current-head hosted CI must be recorded separately before merge.
