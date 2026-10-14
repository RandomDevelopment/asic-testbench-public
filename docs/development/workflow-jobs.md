# Bounded workflow actions

Issue #24 adds durable typed actions and immutable attempt evidence. Queue messages contain an action ID and the expected attempt number. The application scheduler reconciles once per minute and rebuilds missing database-queue work without an open browser. It deduplicates queued jobs and reservations younger than the fifteen-second job timeout for each attempt under the action lock on the same MariaDB connection. Future actions receive delayed queue messages immediately. Retry messages use a new attempt number, so the reserved earlier message cannot suppress or execute the next attempt. No job sleeps through stabilization or a timed test.

`WorkflowScheduler::schedule` accepts the workflow ID, an allowlisted operation, bounded record references or sample time, an idempotency key, and a due time. It freezes the run version, request hash, transition UUID, and a 120-second execution window after the due time. Reusing a key with changed inputs fails. The window leaves time for the once-per-minute reconciler to replace a dead reservation and execute a bounded attempt. Existing action deadlines remain unchanged. Each delivery claims a new attempt token and a deadline of at most ten seconds. The job timeout is fifteen seconds, below the production worker's thirty-second timeout and the queue's ninety-second reservation interval.

The executor currently implements intake and reviewed-identity validation from persisted replay evidence. Those jobs reach `ready`; later stage handlers belong to their issue owners. The typed registry names reads, firmware planning/stages, configuration, resume, sampling, evaluation, reports, print submission/checks, pause, and stop verification. Unsupported operations fail closed. No placeholder handler claims to execute them. Issue #36 must add exact-target preflight and post-operation readback before any miner write can run.

Expiry after a recorded attempt appends a separate immutable expiration document. Its hash is referenced by the terminal workflow event without replacing the earlier attempt result. Each attempt captures an immutable JSON document, content hash, code, attempt token, and time. Accepted transitions reference that exact database artifact. Completion verifies the original attempt token, deadline, workflow version, and both originally claimed fencing tokens. A replaced worker cannot commit through the new worker's leases. Successful stage effects and evidence commit atomically; a rejected commit records the actual failed or unknown outcome.

A lease rejection before an execution claim has its own immutable rejection document, including the lease failure reason. It does not increment the execution attempt count or replace an earlier result. Recovery preserves that diagnosis and references its hash from the terminal event. Cancelling a running mutation records an unknown attempt outcome and a separate operator cancellation; pending cancellation remains a known cancellation.

Deadline expiry or cancellation before the executor dispatches an operation is proven to have no effect. It remains a known cancellation and does not create write uncertainty or prevent a later safe action.

An interrupted read can retry at most three attempts within its original window. Retryable read failures wait two seconds before another attempt. An interrupted or unexpected write becomes `unknown` and is never automatically replayed. Unknown write results require explicit reconciliation by the downstream operation owner. Known unsupported operations fail without external effects. Cancellation retains the operator in an immutable cancellation row, including when an earlier attempt already has a result. It invalidates the token and prevents stale results from advancing the run. Cancelling an in-flight write preserves an unknown outcome. Aborting a run changes its version and invalidates its existing action callbacks, including handlers that return no stage transition. A cancelled mutation remains unknown unless its handler proves no effect occurred. Serialization releases a pending queue delivery within its original deadline; expired sibling attempts reconcile before another action can claim execution. A changed reviewed identity decision, expired initial action, or exhausted initial read retries finalize a safely owned run as BLOCKED with independent safety still pending. Reconciliation records expired pending actions before dispatch, preventing a loop of already-expired queue deliveries. Invalid target ownership still requires operator recovery.

The Workflows page shows operation, status, attempts, due time, deadline, and unknown-outcome warnings. Authorized operators can cancel a selected action belonging to the loaded workflow. Workflow results, report/print state, and independent final safety remain separate.

An expired pending action fails before another queue message is created. Exhausted
intake or identity-read retries preserve their attempt evidence and freeze a
BLOCKED result in `finalizing`, with final safety still pending. Recovery reacquires
the paired lease before the existing guarded workflow transition. A changed
identity or unavailable lease retains the failed action for operator recovery;
the scheduler does not bypass fencing or infer a hardware failure.
An idempotent scheduling retry repairs a lost queue hint. Cancelling required
intake or identity-review work aborts the safely owned workflow and leaves final
safety pending, rather than silently stranding or restarting the cancelled stage.
Report, print and terminal-safety handlers remain separate issue work. They must
not advance the main stage version for independent effects or suppress final
pause when reporting fails. Keep abort and stale-worker invalidation intact.

Tests were committed first as `0d375af`. The supplemental PHP 8.4 operation test failed with exit 2 because its class was absent. Canonical tests verify lost-queue recovery, concurrent separate-process delivery, restart after an interrupted read, unknown writes, cancellation, timeouts, retry evidence, and stale results after worker replacement:

```sh
./scripts/testing/run.sh unit --filter WorkflowActionTest
./scripts/testing/run.sh database --filter WorkflowSchedulerTest
./scripts/testing/run.sh test
./scripts/testing/run.sh browser
./scripts/testing/run.sh format
./scripts/testing/run.sh analyse
./scripts/ci/run.sh full
```

No miner, printer, firmware tool, LAN, production database, or fleet infrastructure is contacted. Preserve action history, result hashes, and lease fencing counters during application recovery. This issue does not implement timed profiles, telemetry, evaluation, firmware, reporting, printing, or terminal pause.

Identity review repeats its frozen-decision and conflict checks in the completion transaction under the registry lock. Rejected initial identity/lease conflicts remain failed and recoverable after reviewed resolution. Cancelling an aged required stage reacquires safe ownership before the existing abort transition.
