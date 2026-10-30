# Bounded workflow actions

Issue #24 adds durable typed actions and immutable attempt evidence. Queue messages contain an action ID and the expected attempt number. The application scheduler reconciles once per minute and rebuilds missing database-queue work without an open browser. It deduplicates queued jobs and reservations younger than the fifteen-second job timeout for each attempt under the action lock on the same MariaDB connection. Future actions receive delayed queue messages immediately. Retry messages use a new attempt number, so the reserved earlier message cannot suppress or execute the next attempt. No job sleeps through stabilization or a timed test.

`WorkflowScheduler::schedule` accepts the workflow ID, an allowlisted operation, bounded record references or sample time, an idempotency key, and a due time. It freezes the run version, request hash, transition UUID, and a 120-second execution window after the due time. Reusing a key with changed inputs fails. The window leaves time for the once-per-minute reconciler to replace a dead reservation and execute a bounded attempt. Existing action deadlines remain unchanged. Each delivery claims a new attempt token and a deadline of at most ten seconds. The job timeout is fifteen seconds, below the production worker's thirty-second timeout and the queue's ninety-second reservation interval.

The executor implements intake and reviewed-identity validation from persisted replay evidence. Those jobs reach `ready`; later stage handlers belong to their issue owners. The typed registry names reads, firmware planning/stages, configuration, resume, sampling, evaluation, reports, print submission/checks, pause, and stop verification. Issue #36 adds guarded fake/replay execution for pool replacement, settings, resume, and pause through [exact-target manifests](exact-targets.md), immediate preflight, and operation-specific post-operation readback. Issue #30 adds scheduled execution of supported strict versioned synthetic firmware plans through the [firmware-driver contract](firmware-drivers.md). After committed firmware verification, newly authorized control manifests use the destination firmware through that contract's retained-proof bridge; plans frozen against the old source remain stale. Verified replay mutations do not advance the test stage or declare PASS or safety completion. Empty legacy firmware payloads, real firmware operations, and other unsupported operations fail closed. No placeholder handler claims to execute them.

Expiry after a recorded attempt appends a separate immutable expiration document. Its hash is referenced by the terminal workflow event without replacing the earlier attempt result. Each attempt captures an immutable JSON document, content hash, code, attempt token, and time. Accepted transitions reference that exact database artifact. Completion verifies the original attempt token, deadline, workflow version, and both originally claimed fencing tokens. A replaced worker cannot commit through the new worker's leases. Successful stage effects and evidence commit atomically; a rejected commit records the actual failed or unknown outcome.

A lease rejection before an execution claim has its own immutable rejection document, including the lease failure reason. It does not increment the execution attempt count or replace an earlier result. Recovery preserves that diagnosis and references its hash from the terminal event. Cancelling a running mutation records an unknown attempt outcome and a separate operator cancellation; pending cancellation remains a known cancellation.

Deadline expiry or cancellation before the executor dispatches an operation is proven to have no effect. It remains a known cancellation and does not create write uncertainty or prevent a later safe action.

An interrupted read can retry at most three attempts within its original window. Retryable read failures wait two seconds before another attempt. An interrupted or unexpected write becomes `unknown` and is never automatically replayed. Unknown write results require explicit reconciliation by the downstream operation owner. Known unsupported operations fail without external effects. Cancellation retains the operator in an immutable cancellation row, including when an earlier attempt already has a result. It invalidates the token and prevents stale results from advancing the run. Cancelling an in-flight write preserves an unknown outcome. Aborting a run changes its version and invalidates its existing action callbacks, including handlers that return no stage transition. A cancelled mutation remains unknown unless its handler proves no effect occurred. Serialization releases a pending queue delivery within its original deadline; expired sibling attempts reconcile before another action can claim execution. A changed reviewed identity decision, expired initial action, or exhausted initial read retries finalize a safely owned run as BLOCKED with independent safety still pending. Reconciliation records expired pending actions before dispatch, preventing a loop of already-expired queue deliveries. Invalid target ownership still requires operator recovery.

The Workflows page shows operation, status, attempts, due time, deadline, and unknown-outcome warnings. Authorized operators can cancel a selected action belonging to the loaded workflow. Workflow results, report/print state, and independent final safety remain separate.

An expired pending action fails before another workflow-action delivery is queued.
Its terminal result still queues independent final-pause verification. Exhausted
intake or identity-read retries preserve their attempt evidence and freeze a
BLOCKED result in `finalizing`, with final safety still pending. Recovery reacquires
the paired lease before the existing guarded workflow transition. A changed
identity or unavailable lease retains the failed action for operator recovery;
the scheduler does not bypass fencing or infer a hardware failure.
An idempotent scheduling retry repairs a lost queue hint. Cancelling required
intake or identity-review work aborts the safely owned workflow and leaves final
safety pending, rather than silently stranding or restarting the cancelled stage.
Reports and [explicit print submission](printing.md) use independent queue jobs.
The registry's print submission/check operations remain unsupported. Independent
effects must not advance the main stage version. [Terminal safety](terminal-safety.md)
uses its own persisted request and bounded queue job. It runs independently of
these action states, including failed or unknown print work, and cannot be
cancelled through the generic action cancellation control. Keep abort and
stale-worker invalidation intact.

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

Exact-target mutations return a committed verification reference to scheduler finalization. The scheduler binds it to the persisted verified attempt's job ID, the current attempt token, action input, workflow, frozen version and operation. Recovery checks this same durable proof before recording an expired running mutation as interrupted. It completes only the matching historical action, even when reconciliation wins the action lock before worker finalization. A different attempt's verification remains insufficient. That historical effect can remain completed after a later deadline or lease loss, while the workflow's state and version remain unchanged. The reference does not authorize a new mutation or a stale workflow transition. An unverified or conflicting reference cannot bypass deadlines or fencing. Adapter failures proven to occur before the guarded write boundary remain no-effect rejections; post-invocation uncertainty remains unknown.

Cancellation preserves a verified current-attempt result as historical success while retaining the separate operator cancellation audit. A matching blocked result proves no effect, so cancellation remains known and recovery retains its failure code with no-effect evidence. These paths require the same immutable job-token, workflow, version, manifest and operation binding. Missing proof retains unknown invoked outcomes. Another attempt cannot prove success for the current action; its unique claim can prove only fresh-dispatch rejection. No workflow state/version change or blind replay is permitted.

A unique manifest claim by another job proves that a fresh scheduled action cannot dispatch that manifest. Recovery and cancellation derive a no-effect changed-plan rejection from that retained claim, even after the workflow version advances. They record its original target job ID and leave the foreign attempt unchanged. Matching-job verification still requires the frozen version to match. Foreign verification cannot complete the new action. Any foreign unknown target result still blocks later target writes. Target verification rechecks cancellation and scheduler job ownership under the registry lock before committing. If cancellation wins that lock, the target remains unknown/cancelled and its invoked effect is retained. If verification commits first, cancellation preserves historical success with its separate audit.

Cancellation of a running, bound target attempt records the actor and token immediately and stops further dispatch through the persisted cancellation request. It retains the scheduler claim until the bounded attempt commits its result or reaches its existing deadline. This permits a late no-effect rejection to keep its diagnosis rather than freezing premature uncertainty. The workflow view shows cancellation requested while that result is pending. Without terminal proof, deadline recovery still records unknown and never retries a write. Generic actions without a bound target claim retain their existing cancellation behavior.

Repeated cancellation reuses the original immutable actor/token request under the action lock. It still checks for newly committed terminal proof, so a retry can settle the action without inserting a second audit row or changing the recorded operator.

Cancellation before a valid matching target manifest has any attempt is proven no-effect under the shared registry/action locks. It records a known cancellation with before-claim evidence and clears the action token, preventing the later target claim from dispatching. Existing attempts with unrecognized or missing proof remain uncertain; generic actions without a valid matching target manifest retain their existing cancellation behavior.

Expired-attempt recovery uses the same locked pre-claim exclusion proof. A valid matching manifest with no attempt records a known no-effect timeout, clears the scheduler token and prevents a delayed worker from dispatching. It leaves generic mutations and existing uncertain attempts unknown, and never retries a write.

Print submission and exact-job status reconciliation use the `printing` queue.
The standard worker consumes `default,printing`; the release bundle can add a
dedicated print worker. Status observations, linked recovery attempts and manual
confirmation are independent from workflow outcome and terminal safety. See
[printing](printing.md) and the [maintenance gate](appliance-operations.md).
