# Automatic CI and merge enforcement

Related issue: [#93](https://github.com/RandomDevelopment/asic-testbench/issues/93).

Planning, evidence verification and the `Full CI gate` reporter use the same
`docker-ci` route as task shards.
The [helper isolation and reproduction instructions](ci-fleet.md#helper-jobs-on-ci-fleet)
describe the pinned containers and their cleanup evidence. Detailed shard verification runs offline inside each runner. `Verify CI evidence` reads
verified shard statuses through the GitHub API. Neither requires host
Python or the GitHub CLI.

Every eligible same-repository pull request runs the required selection from
`scripts/ci/plan.json`, including drafts and PR retargeting.
[Selection and periodic full coverage](ci-fleet.md#avoiding-repeated-work) describe
the seven conditional infrastructure scenarios. The trusted final verifier independently
computes that selection from the exact base/head diff; all other tasks remain required. Planning and
commit/title validation exclude fork pull requests before requesting a private
runner. `Verify CI evidence` runs after planning and task jobs, including prerequisite
failures, and remains cancellable when validation is superseded or stopped manually.
The small workflow-owned `Full CI gate` reporter uses `always()` for eligible
validation, requires successful evidence verification, and explicitly fails on
cancellation. It performs no checkout, container execution or API calls. This
keeps expensive verification cancellable without publishing a skipped success
under the required check name. Ordinary metadata edits, including edits to
already closed PRs, skip validation under the different `CI metadata edit` check
name, preserving the existing required gate result. Closing a PR does not trigger
this workflow. For forks only, it selects
`ubuntu-latest` and immediately exits 1 with a workflow-owned rejection message,
before checkout or helper execution.
Eligible repository branches still run the gate on `docker-ci`.

This hosted rejection preserves a failing stable check while keeping fork source
off the private pool. It is the only GitHub-hosted execution path in Full CI;
it does not validate fork code. If account restrictions or required approval
prevent it from starting, that missing or unsuccessful result still cannot
satisfy acceptance. A skipped job can count as successful in GitHub merge checks,
so skipping the fork gate is not a substitute for rejection. A maintainer must
move reviewed fork work onto an eligible repository branch and obtain fresh
complete validation before merging.

The required application check name is `Full CI gate`, published by the
GitHub Actions app. Bind the requirement to that app, GitHub.com app ID `15368`,
after verifying the actual check-run publisher. Keep the separate existing
`Validate commit messages and PR title` requirement and any approval rules.
Individual matrix check names are diagnostics; the stable gate aggregates them.

Each shard uses the verifier and plan extracted from its selected trusted producer
before its ephemeral runner exits. It verifies the source
revision, run ID, run attempt, source cleanliness, task exit code, cleanup exit
code, duration and output. It verifies exactly-once repository test inventories and
rejects missing, failed or skipped required JUnit tests. It also checks nested
application results. Database work uses thirty case-balanced shards to reduce each job's workload within the existing payload deadline. The full plan contains 54 task shards after combining formatting, syntax and policy into one quality task, splitting browser coverage into five partitions, and splitting container checks into four scenarios. Planning, evidence verification and the final gate bring the Full CI total to 57 jobs.
The per-job five-minute limit and cleanup requirements are unchanged. Database shards must retain the same content-hashed PHPUnit
inventory, their deterministic selections, and matching JUnit execution. A missing
or duplicated database method or dataset fails the gate. The selector and trusted
verifier sort methods by descending expanded case count and then method ID,
assigning each complete method to the least-loaded shard with index as the tie-breaker.
They then make one ordered pass over ordinary method pairs, exchanging whole
methods of equal expanded case count between different shards/classes only when
the exchange strictly reduces class/shard combinations. The original per-shard
case counts, providers and dedicated proofs remain unchanged. The verifier
rejects the former assignment where it differs, even with complete matching JUnit.
The [class-grouping record](acceptance/class-grouping-2026-11.md) preserves the
original independent review. Accepted PR #161 contains the current selection
rules and producer `877a3c8bd3064250770bb2bb21ecae2d58351d4d`. Later application
changes require complete acceptance at their own current head and base.
Database commands retain JUnit and immediate PHPUnit debug events, so an earlier
test error remains visible if later work times out before the final summary. Lifecycle
shard 1 must retain the expected PHPUnit failure and exit 1; shard 3 must retain
the cancellation readiness and exit 143 proof. Interrupted sleep explicitly exits 143; a completed backstop failure is rejected even when outer cancellation markers exist. Both require successful cleanup.
Repository shards retain the complete sorted discovery inventory, which must match
across every shard. Each selection must match its deterministic partition and the
combined executions must cover that inventory exactly once. The repository launcher
emits captured test output and diagnostics on stdout so Docker's stream multiplexing
cannot insert stderr text into a JSON inventory record. Ordinary repository tests reject skipped tests, expected failures, and unexpected successes; a soft unittest result cannot satisfy required coverage. Lifecycle shard 1
permits exactly one expected failure and rejects every additional failure or error.
A failed, pending, cancelled, missing, duplicate, stale or skipped prerequisite
cannot produce a successful gate. PR validation checks out the exact head SHA,
and the gate reads the current PR head and base again before accepting its evidence.
It also compares both live branch refs with those revisions, so delayed PR metadata
cannot accept evidence after a source or base branch moves.
After a gate finishes, a push to the target branch does not automatically rerun
unchanged PR heads. Reconcile the PR with the current target and obtain fresh
validation before merging. Native strict up-to-date enforcement is required to
enforce that rule and remains part of the outstanding owner prerequisite.
Manual dispatches are accepted only on the default branch. The plan and final gate
reject other branches and tags before checking out or executing repository code.
The default-branch commit at dispatch time is the immutable trust root for that run.

A push to `main` runs Full CI on its exact commit. The separate
[development release workflow](../../.github/workflows/development-release.yml)
starts after Full CI succeeds on a main push to the public repository. It fetches
the exact source revision anonymously and passes one bundle to a separate publisher job.
The publisher verifies the successful gate for the same run and revision
before using the Actions token to update the development prerelease. A successful
newer publication supersedes queued older publications.

## Temporary evidence and verified statuses

Full CI and conventional-commit validation do not upload or download GitHub
Actions artifacts. Raw task metadata, logs, inventories and JUnit reports remain
in the job workspace until the ephemeral runner is destroyed. The canonical local
commands still write `artifacts/` for inspection and offline aggregate verification.

After offline verification, a shard emits exactly one GitHub notice titled
`ci-fleet verified shard v1`. Its small JSON record contains the schema version,
source revision, run ID, attempt, task and shard, plus SHA-256 fingerprints of
complete repository/database inventories where applicable. The existing verifier
checks deterministic selection and actual execution before emitting a record.
Workflow commands are disabled while the task runs, then restored with a random
marker before the trusted verifier executes. Candidate test output cannot supply
an extra accepted record. Duplicate records fail the final gate.

The evidence-verification job requires successful plan and matrix prerequisites, reads the exact
run attempt's jobs and their check annotations, and requires exactly the expected
selected-plan matrix names on `docker-ci`. Every expected job must have completed
successfully with the current source revision, run and attempt and exactly one
matching record. Repository and database inventory fingerprints must agree across
shards, preserving the exactly-once partition checks without transferring raw
reports between workers. Only database task shards carry database inventory
fingerprints. Lifecycle shard 2/3 verifies its two filtered database probes locally
without claiming full database-inventory coverage. Failed, skipped, missing, duplicate, stale, pending or
misrouted jobs and missing, malformed or conflicting records fail acceptance.
Database selection reserves one shard each for the 51-workflow report-history
pagination method, the 63-sample complete evaluation method, and the 63-sample
nonterminal stabilization-fault grading method when present,
in that order. It balances ordinary methods across the remaining shards without
changing the total of 30. The verifier independently repeats this rule and
checks actual JUnit execution against the complete inventory. No test or
dataset is omitted.
Unknown task jobs and API errors also fail. A partial retry lacks complete current-
attempt coverage; retry the complete workflow. Ordinary task tokens stay read-only;
only the evidence-verification job receives `actions: read` and `checks: read` for this lookup.

GitHub can publish a shard's successful steps before its job conclusion or
verified-receipt annotation becomes visible. The final verifier refreshes these
incomplete publication states for at most 60 seconds, including API requests and
five-second waits. Requests ask caches to revalidate. A pending job also receives
a direct job lookup; its ID, name, run, attempt, source revision, labels and check
URL must match the attempt listing. Only an actual completed/successful job
response and exactly one valid receipt can satisfy acceptance. Steps, logs and
the matrix dependency result cannot substitute for them.

Failed, cancelled or skipped jobs, stale identities, conflicting inventories,
duplicate or malformed receipts and API errors still fail without retry.
Persistently pending jobs or missing receipts fail when the observation window
expires. Diagnostics identify the shard name, job ID, status and conclusion.
The Linux verifier arms a process alarm while fetching evidence, so a trickled
response or an in-flight reader cannot hold it beyond the absolute deadline.
Its caught signal handler exits the process directly, including when the verifier
is container PID 1; unwinding an executor would wait for its blocked readers.
The workflow-owned launcher still owns helper-container cleanup after termination.
The window fits inside the existing shared 225-second helper budget; it does not
extend checkout, payload, cleanup, termination or five-minute job deadlines.
The workflow checks the live PR head/base and both branch refs again after
evidence verification, so a branch change during refresh cannot pass the gate.
Persistent platform publication failures require investigation, not repeated
unchanged task runs or acceptance of incomplete evidence.

The combined quality task additionally requires separate successful format, syntax
and policy result records and nonempty output for each command.

Helper cleanup still runs before a job can succeed and prints its payload and
cleanup exit codes. A helper cleanup failure invalidates its job even if it already
emitted a record. Repository cleanup failures print their retained log and raw
command exit status before the task exits. Their cleanup result remains failing,
and an earlier payload failure retains its original exit code. This reporting
does not establish why cleanup failed or change any deadline.
Cleanup operation markers retain their own timestamps even when the adapter
prints a buffered cleanup log later. Each start names an operation and owned
resource; its finish records elapsed whole seconds and the command's exit code.
An interrupted command can have a start without a finish. These diagnostics
preserve command output and failure handling and do not establish successful
cleanup without the required result metadata and resource checks.
Failure diagnostics remain in normal job logs; no separate archive
or storage service is provisioned. GitHub still provides Actions coordination,
check metadata and job-log hosting with platform-managed retention. This removes
the Actions artifact-storage dependency, not those remaining GitHub dependencies.
Retain required review evidence separately before platform logs expire.

Each job has a five-minute limit. The workflow starts its 225-second task and
verification window before checkout and passes `CI_HELPER_STARTED` to the task.
The task uses that start instead of resetting its clock. It allows payload work,
including canonical child cleanup, through second 205 of the shared window.
Checkout and task preparation consume that same allowance. On timeout or failure,
the workflow exits before helper verification, so five seconds of payload
termination grace, 35 seconds of fallback cleanup, and five seconds of cleanup
termination grace finish within 250 seconds of the five-minute job limit. On
success, canonical cleanup has already passed and the remaining 20 seconds inside
the 225-second window cover result handling and verification. A malformed or
future inherited start fails before payload execution.

Standalone tasks without `CI_HELPER_STARTED` retain their 225-second payload
allowance. With both termination graces and 35-second fallback cleanup, that totals
270 seconds and leaves 30 seconds within five minutes. The workflow helper still
refuses verification after its shared 225-second window; an expired window,
incomplete cleanup or missing evidence remains a failure. The helper's existing
termination and cleanup bounds also remain unchanged. These reservations do not
prove that a workload fits; current-head execution must establish that result.

## Outstanding owner prerequisite

Read-only inspection on 2026-10-12 returned HTTP 403 from both
`repos/RandomDevelopment/asic-testbench/branches/main/protection` and
`repos/RandomDevelopment/asic-testbench/rulesets`. GitHub stated that the private
repository needs a plan upgrade or public visibility for those capabilities.
The repository is private and `allow_auto_merge` is false. The owner must
separately authorize and provide a native enforcement capability. This work
does not change billing or visibility.

When that capability is available, an authorized maintainer must configure
active protection on `main` that requires pull requests, an up-to-date branch,
the app-bound gate and existing approvals, with no administrator, maintainer
or bot bypass. Record the before and after settings. Prove that a pending or
intentionally failing check blocks merging, a new commit invalidates older
success, and current-head successful validation satisfies the requirement.
Only then enable auto-merge. Keep #93 open until those proofs exist.

A workflow check alone does not enforce merging. Until native protection is
active, users with merge access can still merge despite a failed gate.
The verifier and expected plan come from an immutable trusted producer revision.
The immutable PR base is the first candidate. Additional exact commit SHAs come
only from `.github/ci-trusted-producers` at that base, never from the proposed
head or a caller input. The bootstrap adds reviewed commit
`db48243eaf840d58ef1deb33512e12fe7d363ad7` only when the base predates the gate.
Before matrix expansion, planning selects the first candidate. Workers and the
final gate independently select the first candidate whose
protected producer contents exactly match the tested revision. Those contents
include CI/testing scripts and `scripts/validate-adrs.py`, Dockerfiles, Compose
definitions, tool dependencies and test
configuration. No match fails before the task executes. The final verifier, selection policy and
plan are extracted from the same selected commit, so the PR cannot redefine
verification expectations without prior trusted approval.

The initial security bootstrap copies the exact admitted producer's four differences from
base `9e040e1`: `composer.lock`, `scripts/ci/gate.py`, `scripts/testing/database-shard.php`,
and `scripts/testing/syntax.php`. The lock updates only Symfony HTTP Foundation,
HTTP Kernel and Routing from 8.1.8 to 8.1.11. The selector and verifier use the
matching rules described above; syntax validation uses the pinned PHP's multi-file
lint support without executing source. Taking the complete protected set preserves
the exact producer match. It does not authorize new trust entries or waive checks.
The bootstrap must pass normal complete validation before merging. Later logging
changes still require their own producer admission and current-head acceptance.

The subsequent Laravel 13.40.0 security update changes `composer.json` and
`composer.lock` from that admitted producer. Those changed producer contents need
separate admission and complete current-head validation; the earlier approval does
not cover this update.

To advance producers after this rollout, first publish the proposed producer
commit for separate review and retain its immutable SHA. Open a separate
approval PR that adds that full SHA to `.github/ci-trusted-producers` without
changing producers. Its existing producers still match its base and can pass
validation. After that approval PR passes review and complete validation and
merges, reconcile the producer PR with main. Its producer contents can then
match the preapproved revision. Obtain fresh complete validation on that head.
Changing the approval file only in the producer PR cannot authorize it. Both
task and gate also validate the proposed head metadata for full commit SHAs
and local commit availability before accepting it. Missing metadata, malformed
SHAs, or nonexistent commits fail the approval PR itself. Proposed entries are
validation inputs only and never become authorization candidates for that run. Keep
approved commits reachable and fetched by the full-history checkout. Missing
commits or malformed SHAs fail validation. Remove superseded approvals in later
reviewed metadata-only PRs. Approval metadata itself does not authorize merging
failed checks, change native enforcement, or enable auto-merge.
The workflow definition itself remains subject to PR review. GitHub's ordinary
`pull_request` event permits PR changes to that definition; app-bound check names
alone do not prove which workflow produced them. Native trusted-workflow
enforcement or a separately owned verifier remains an outstanding enforcement
requirement. The repository workflow does not claim that capability is active.
Verified-status consistency does not authenticate the test payload itself. Native
enforcement must protect the trusted workflow and producer revision, and reviews
must verify changes to tests and application code. A PR can still change its
workflow definition until that external prerequisite is active.

## Build image cleanup

Built images carry the unique Compose project in their metadata. Concurrent classic builds cannot share their final image ID. Cleanup inspects the declared project image tags directly, removes them with `--no-prune`, and verifies their absence. It preserves shared parent images used by other builders. Daemon-wide image listings exceeded the cleanup deadline, so cleanup no longer uses them. Only an explicit Docker response that the exact tag does not exist proves absence; other inspection or removal errors fail cleanup. The built image names in `scripts/testing/remove-images.sh` must match the Compose definitions, enforced by a repository test. Compose teardown does not remove image IDs. The same cleanup policy applies to application, container, repository and fallback cleanup. All deadlines remain unchanged.
