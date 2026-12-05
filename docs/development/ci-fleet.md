# ci-fleet consumption

Reviewed ci-fleet revision `02b7f53cf2197c6162aa29cc2eed13677d12b459`, its normative PROJECT-STANDARD contract, established consumer mmrss revision `8c57330915d05cb49cfe1968a0a9bdcc745fad8d`, and rd-delivery-config revision `96bbca6e5e051c0d8039279c8696bfd395fb2d87`. ASIC Testbench is already authorized for `docker-ci` in `trusted-ci` through selected-repository runner group `trusted-private-ci`. No delivery-config change is needed. ASIC Testbench remains CI-only. Rechecked current ci-fleet main `92462be969f702f773301f0841932692507b859c` on 2026-10-10. Its project contract and plan action are unchanged from the pinned revision. Also reviewed the current mmrss consumer at `db8fb0279d89e135a743e1f12c4f3c76cbcddd95`, including its task plan, shard adapter, and five-minute workflow jobs. Delivery configuration remains at the recorded revision.

`./scripts/ci/run.sh fast` and `full` expand the same plan used remotely. Direct reproduction uses `./scripts/ci/run.sh database --shard 1/30`, or `repository-contract --shard 1/8` through `8/8`. All application code, dependency tools, browsers, and fixture validation run in project-owned pinned containers. Host requirements are Linux, Bash, Git, Docker, and Compose. The plan parser also runs in a project container.

The repository regression task uses the reviewed existing deterministic partition from `b724d4cf78101f4acc940b8baff393c735480437`. Sorted discovered test IDs belong to exactly one of eight shards. The application task runs unit/feature tests once against its disposable MariaDB; the database task owns all MariaDB tests and migrations. One quality task shares a build and setup for formatting, syntax and policy. Static analysis, advisory audit and browser checks remain separate. Infrastructure scenarios cover persistent container startup/restart and controlled-failure, cancellation and concurrent lifecycle checks. No repository concurrency cap encodes fleet capacity.

Every task writes a source revision, shard, exit code, and measured duration under `artifacts/ci`. Application commands retain their own JUnit/tool output under `artifacts/testing`. Each shard verifies these files locally before reporting its verified status; raw results are temporary and are not uploaded as GitHub artifacts. No generated passwords, encryption keys, database environment, or customer data belong in artifacts. MariaDB always uses newly generated test credentials, a fresh project, and disposable storage. No fixed host ports, container names, hardware, host networking, or socket mounts exist.

Ordinary jobs stop at five minutes. Workflow tasks inherit `CI_HELPER_STARTED` from before checkout and share 225 seconds with verification. Payload work, including canonical child cleanup, stops by second 205 of that window. On timeout or failure, the task exits before helper verification, so both five-second termination graces and the 35-second fallback cleanup complete within 250 seconds of the five-minute job limit. On success, canonical cleanup is already verified and the remaining 20 seconds inside the 225-second helper window cover result handling and offline verification. Standalone tasks retain their 225-second payload allowance. Timeout returns exit 124 and remains a failing check. Full aggregates are local sequential reproductions and can exceed five minutes; the fleet schedules individual shards. Actual current-head timings must establish whether each workload fits. A canceled job is incomplete and must be rerun after correction.

The workflow runs automatically on same-repository pull requests and supports manual dispatch. [The stable final gate](ci-gate.md) validates exact-head selected-plan and cleanup evidence. Native merge enforcement remains blocked by the private-repository capability restriction. No runner access, credentials, fleet capacity, controller configuration, release, or deployment changes are included. Rollback keeps the prior manual runner route and reverts consuming-project scripts/workflow changes; it does not alter fleet hosts. Earlier timed-out run 37794114362 is rejected as passing application evidence.

Artifacts use a run-owned Docker volume. Cleanup copies its contents through the Docker API before removing the volume, so runner and daemon filesystems need not coincide. The eight repository shards reserve more time for cold image construction. Hard runner cancellation can bypass traps; resources retain project identity for fleet-owned recovery.

Compose project names and workflow-owned helper names include compact repository and task components, the full run ID and attempt, shard index and total, and a random ownership suffix. These names stay within a 63-character budget; Compose resource names and direct helper names use the project prefix. If the readable identity exceeds that budget, a digest of the complete repository/run/attempt/task/shard identity replaces its middle fields. Truncation never removes the ownership suffix.

Compose containers, built images, networks and volumes, and directly created helpers carry the exact `io.randomdevelopment.ci-fleet.repository`, `.run-id`, `.run-attempt`, `.task` and `.shard` labels. Shards use `INDEX/TOTAL`; local runs default to repository `local/asic-testbench`, run `local`, attempt `1` and shard `1/1`. These labels support diagnosis and fleet-owned recovery. They do not authorize removing running or shared workloads; project collision checks and existing ownership checks still govern cleanup.

Browser coverage uses five Playwright partitions, reproduced with `./scripts/ci/run.sh browser --shard 1/5` through `5/5`. Native `--fully-parallel` sharding partitions individual tests while each job retains one browser worker. Each partition owns a fresh disposable database and the full 51-run committed history fixture. After safety guards pass, the browser image builds while database startup, migrations and fixture seeding run, and the test web server starts alongside migrations and seeding before Playwright runs. The standalone `./scripts/testing/run.sh browser` still executes the whole suite. Tests and assertions are retained; the unchanged final verifier requires all five partition receipts, successful JUnit and cleanup. The additional partitions reduce test work per job while repeating setup. Actual current-head execution must prove that setup, tests and cleanup fit the shared window.

The test service initializes the shared artifact volume with writable permissions before the browser starts. The browser image therefore needs no extra filesystem-preparation layer. This avoids an unnecessary image-layer commit on the fleet classic builder while preserving non-root browser execution.

Lifecycle checks use three deterministic shards for controlled failure cleanup, concurrent disposable databases, and cancellation. `./scripts/testing/lifecycle.sh` runs all three locally. Reproduce each fleet payload with `./scripts/ci/run.sh lifecycle --shard 1/3`, `2/3`, or `3/3`. Before database setup, only `TestDatabaseGuardTest.php` repeats without MariaDB. No database starts until those guards pass. Full unit coverage belongs to the application task.

Container checks use four deterministic shards. `containers --shard 1/4` verifies the production queue timeout and worker and scheduler commands. `containers --shard 2/4` retains volume-backed storage and verifies service restart, scheduler SIGTERM shutdown, and database persistence after container replacement. `containers --shard 3/4` verifies proxy recovery after FPM socket replacement without recreating proxy. `containers --shard 4/4` verifies isolated backup creation, verification, and restore. The `runtime`, `proxy-recovery`, and `backup-restore` shards add `compose.runtime-test.yaml`, which puts disposable MariaDB data on tmpfs to reduce initialization and migration I/O while keeping production images, configuration, and migrations. `runtime`, `proxy-recovery`, and `backup-restore` verify private-socket permissions and deny peer access to the socket and FastCGI TCP port. Guard tests must pass before MariaDB starts; guard image cleanup overlaps container startup and still completes before the shard exits. Each shard provisions and removes its own project and database, including its socket volume. All deadlines are unchanged.

Nested tasks register only their newly owned Compose projects after collision guards pass. If the payload timeout kills a nested cleanup trap, the outer adapter removes those projects by label and their exact image tags in a separate 35-second cleanup window. Payload termination and cleanup each have a 5-second termination grace, leaving 30 seconds of the five-minute job budget after both deadlines for setup and reporting. Cleanup output is retained in `cleanup.log`. Cleanup failures fail the task and preserve an already failing payload's exit code. A failed Git status records unknown source cleanliness.

Before recording clean source evidence, both the task adapter and canonical application runner recheck source status, ignored source inputs, and the checkout revision after cleanup. A changed checkout marks the result dirty; failed Git reads leave cleanliness unknown.

The reaper inspects each resource type once for an empty project and verifies again after any removal. Project cleanup commands in the repository, application/browser, container and fallback runners record `cleanup-start` and `cleanup-finish` lines with their own timestamps, operation and owned resource. Finish lines also record whole elapsed seconds and the original command exit code. These markers cover artifact export, Compose teardown, resource checks and removal, and exact-tag image inspection and removal. They do not print command arguments or environment values. A start without a matching finish identifies an interrupted operation; it does not prove why Docker was slow. Repository cleanup output is printed from a retained file after failure, so use the timestamps inside these markers rather than the job log's publication times.

Task results record `cleanup_exit_code` independently from `exit_code`. A cleanup failure turns a successful payload into failure and preserves an already failing payload's code. The controlled-failure lifecycle shard requires the expected FailureProbe JUnit evidence and successful canonical cleanup before it passes, including standalone local execution.

The cancellation shard also requires successful canonical cleanup metadata before accepting exit 143. Canonical cleanup verifies removal of every built project image as well as containers, networks, and volumes.

The adapter and canonical runner share the Docker-allowlist input check. Ignored documentation, workflow, and container inputs mark source evidence dirty. The scanner fails unreadable sources rather than treating them as empty.

Repository-contract shards retain combined Docker build stdout and stderr in `build.log`, including failing or timed-out builds before the payload starts. Build failures preserve their original exit code in task metadata.
Repository cleanup failures also print `cleanup.log` and the cleanup command's raw exit status in the job log. The result metadata retains the existing cleanup failure flag and preserves an already failing payload's exit code. A nonzero status alone does not identify the failed Docker operation or prove a timeout. The 35-second cleanup deadline and five-second termination grace are unchanged.

The repository image groups its allowlisted inputs into fewer copy layers to reduce cold construction time on the fleet classic builder. Image-input tests still verify every required validator input is packaged and quarantined sources are excluded.

The repository image includes the appliance packaging and updater scripts and `Dockerfile.appliance-database` used by the MVP tests. The image-input check verifies these files are available to containerized test discovery and execution.

The parent reaper reuses canonical cleanup metadata only when its revision matches the checkout and its cleanup exit code is zero. Missing, mismatched, or failed metadata requires resource inspection and cleanup.

Database coverage uses thirty deterministic shards. Reproduce them with `./scripts/ci/run.sh database --shard 1/30` through `30/30`. The full plan contains 54 task shards, including 24 non-database shards after combining formatting, syntax and policy, splitting browser coverage into five partitions, and splitting container checks into four scenarios. The canonical standalone `./scripts/testing/run.sh database` still runs the entire database suite. Each fleet shard inventories PHPUnit methods inside its pinned application container, keeps a method's datasets together, and records its selection under the owned artifact volume.

When present, ReportTest's 51-workflow history pagination test, EvaluationTest's
controlled complete-interval proof, and EvaluationTest's nonterminal
stabilization-fault grading proof each occupy a dedicated shard, in that order.
They retain the real workflow commits, safety callbacks and all assertions. With
all three present, they use shards 1/30, 2/30 and 3/30; ordinary methods use
4/30 through 30/30. Fewer present methods reserve only those shards; none
present leaves all thirty ordinary. Disposable tmpfs test databases in
`compose.test.yaml` disable InnoDB per-commit flush and doublewrite overhead,
and sharded database runs overlap PHPUnit inventory discovery with MariaDB
startup after safety guards pass.

The selector sorts ordinary methods by descending expanded case count, then by
method ID. It assigns each method to the shard with the fewest assigned cases,
breaking ties by shard index. One deterministic pass exchanges equal-case methods
only when it reduces class/shard combinations, preserving each shard's case count.
The verifier independently repeats the dedicated selections, balancing
and exchanges. Discovery order
cannot change the selection. All thirty selections must be disjoint and cover
the complete content-hashed inventory, with matching JUnit execution. The
selection metadata format, task counts and deadlines are unchanged.

The [class-grouping proof and admission record](acceptance/class-grouping-2026-11.md)
records the approved extension to #124's original least-loaded assignment.
PR #161 later integrated these rules, three dedicated proofs and the current
lifecycle runner with complete 54-shard acceptance. PR #158 inherits those
protected inputs unchanged; its application changes still require their own
complete current-head acceptance.

Database PHPUnit commands use `--debug` alongside JUnit output. Test preparation, setup, execution and errors appear in `output.log` as they occur, with timestamps in hosted job logs. An error remains visible when a later test exhausts the budget before PHPUnit can print its final summary. The original test exit code and cleanup requirements still apply.

When its payload fails, the canonical application runner prints Compose service logs before removing its project and retains the same output in `services.log`. It replaces the generated database passwords, application key, database name and user with `[REDACTED]` before printing or saving them. Log collection is best effort and preserves the original task exit and cleanup requirements. This exposes startup errors that happen before database test discovery.

Issue [#124](https://github.com/RandomDevelopment/asic-testbench/issues/124) follows repeated six-shard budget failures. Supplemental PHP 8.4 discovery at main `e8b059e` has 344 cases; the new partition selects 11 or 12 per shard. At safety head `dc6641f`, it has 485 cases and selects 16 or 17, including an intact fourteen-case dataset family. Case counts describe workload distribution, not measured test duration. PR #126 approved partition producer `473592cd0c1d0aa20d18e86210b2cf7c7a919e6b`. PR #128 approved replacement producer `4f94feddc6f7b26b4b09fa6af242a8d3e96d9752`, including the service-log correction. Fresh complete hosted validation is still required before acceptance. The five-minute job limit, shared 225-second window, thirty-five-second cleanup deadline and both five-second termination graces remain. The adapter reserves cleanup and verification time as described above.

Container probes retain canonical cleanup metadata under `artifacts/containers`. Cleanup inspects each of the five declared project image tags directly, removes present tags with `--no-prune`, and inspects them again to prove absence. It performs no daemon-wide image listing. Only the exact missing-tag response proves absence; unexpected Docker errors fail cleanup. The parent reaper reuses this proof only when the revision matches and cleanup succeeded; missing or failed metadata still requires resource inspection within the existing deadline.

Database run 38544971260 at 26fa0455b2c8d233cb8eef7b528eb08dc988f641 showed all 75 selected methods passing in shard 4, followed by payload timeout 124 with successful owned-resource cleanup. That evidence led to the earlier six-shard partition, now superseded by the case-balanced partition above. Partitioning does not change fleet capacity. Native merge enforcement remains a separate #93 prerequisite.

The disposable test, browser web and advisory-audit services share the application image built by the test service under `${COMPOSE_PROJECT_NAME}-test`. Browser startup reuses that image after guards and migrations instead of building a separate web image. Service environments remain separate, and each invocation retains its unique project tag, containers, network, credentials and artifact volume. Canonical cleanup removes the owned tag after stopping containers. The payload, cleanup and five-minute job budgets are unchanged.

## Offline release evidence

The separate [Release evidence workflow](../../.github/workflows/release-evidence.yml)
runs on GitHub-hosted runners. It tests signed source, OCI, Compose and bootstrap
verification using offline fixtures, including missing files, tampered bytes,
mismatched inputs, invalid signatures and revocation. It also builds the
checked-out source candidate twice, verifies both test envelopes and compares
checksums before running the redacted candidate secret scan. The job retains
digests and timings in its log and removes local outputs and keys at exit.
The canonical repository test shards discover the same offline tests. Neither
path asserts that a complete OCI or appliance build passed. See the [release
build guide](release-builds.md) for full candidate gates.

## Secrets scan

`Scan new commits for secrets` runs in the separate [Secrets scan workflow](../../.github/workflows/secrets-scan.yml)
on GitHub-hosted runners for eligible pull requests and pushes to `main`. GitHub
currently disables fork PR workflows for this private repository. The job uses a read-only
token for checkout, removes the checkout credential, and runs checksum-verified
Gitleaks with default rules outside the checked-out tree. The scan covers commits from the pull request base
through the test merge, or from the previous `main` tip through the new tip.
A push that creates `main` scans all reachable commits at the new tip.
The Actions job log records elapsed step times and the redacted scan result.

Before publishing, require this check alongside the existing Full CI checks.
Enforce independent review of workflow changes and dismiss stale approvals after
new commits. A pull request can edit the workflow that publishes its own check.

To audit the entire candidate tree, use a clean export and Gitleaks 8.30.1.
If the export has a root `.gitleaksignore`, rename it within the export first.
Gitleaks loads that filename automatically even with an explicit ignore path.

```sh
candidate=/path/to/candidate-export
rules=$(mktemp -d)
printf '[extend]\nuseDefault = true\n' > "$rules/default.toml"
touch "$rules/ignore"
test ! -e "$candidate/.gitleaksignore" && test ! -L "$candidate/.gitleaksignore" &&
  gitleaks dir --config="$rules/default.toml" --gitleaks-ignore-path="$rules/ignore" \
    --ignore-gitleaks-allow --redact=100 "$candidate"
```

For history, fetch the intended refs into a bare repository and use the workflow's
scanner command with `--all` in place of the commit range. Keep the merge diff
options so the scan includes changes introduced by merge resolutions. Review
operational details, release artifacts, and historical attachments under #61 and #65.

## Helper jobs on ci-fleet

Fork PRs are ineligible for private-runner validation. Their stable `Full CI gate`
uses `ubuntu-latest` only to fail with a workflow-owned message before any checkout,
helper command. Planning and commit/title jobs are excluded.
This rejection is the only hosted exception; eligible validation still uses
`docker-ci`. A skipped gate can count as successful in GitHub merge checks, so
fork rejection must remain a failing check. Hosted minutes or account restrictions
can affect that rejection path and cannot provide accepted validation evidence.

Issue [#118](https://github.com/RandomDevelopment/asic-testbench/issues/118) moves
plan generation, evidence verification, commit/PR-title validation and version-tag
validation to `runs-on: docker-ci`. Application shards retain that route. On 2026-10-15, the reviewed current ci-fleet contract was
[`4b65e8ddc7e4617dbb0ff2239a15bc2ea7bcb84a`](https://github.com/RandomDevelopment/ci-fleet/blob/4b65e8ddc7e4617dbb0ff2239a15bc2ea7bcb84a/docs/PROJECT-STANDARD.md).
Delivery configuration at
[`60c81b9fc97dfa1cb343cc71e2eead5648fab11a`](https://github.com/RandomDevelopment/rd-delivery-config/blob/60c81b9fc97dfa1cb343cc71e2eead5648fab11a/fleet.json)
still authorizes this private repository in `trusted-ci` through
`trusted-private-ci` with the `docker-ci` label. This records the reviewed
configuration, not a live controller-health claim. PR #114's browser image
reuse remains separate.

The runner requires Linux, Bash, Git, Docker Engine, Compose and the GitHub
runner interface. Standard Linux file, archive and deadline utilities are used
for orchestration. No host Python, GitHub CLI, PHP or dependency installation is
required. The already pinned shared plan action executes its parser inside a
container. The workflow-owned helper launcher uses
`python:3.12.11-slim-bookworm@sha256:519591d6871b7bc437060736b9f7456b8731f1499a57e22e6c285135ae657bf7`
without installing additional packages. Inputs stream through tar into a
non-root container's disposable tmpfs, so the runner and Docker daemon can use
different filesystems. The non-root user creates a fresh directory inside the
tmpfs and extracts there. GNU tar can restore the archive's directory metadata
without trying to change the root-owned mount. Containers have a read-only root,
dropped capabilities, no bind mounts, resource limits and no network by default.

Only the workflow-embedded PR checker and final status aggregation receive the
job's read-only GitHub token and bridge networking. They read the current PR
head/base and branch refs, then this attempt's jobs and verified-status annotations.
Pending job status or absent annotations can refresh for up to 60 seconds total,
including requests and five-second waits. A direct lookup can resolve a stale
attempt listing only when the job identity matches. All jobs must still report
completed/successful and carry one valid receipt. Terminal failures, invalid
evidence and API errors fail immediately; persistent publication delays fail at
the deadline. A Linux process alarm bounds slow response reads; launcher cleanup
still runs if the verifier terminates. The refresh and a final head/base/ref recheck share the existing
225-second helper window, including checkout. No payload, cleanup, termination
grace or five-minute job deadline increases, and task payloads are not retried.
Each shard's offline verifier receives only the gate and plan extracted from the
tested commit plus that shard's local evidence. Task results cannot
supply the verifier or API checker. See [temporary evidence and verified statuses](ci-gate.md#temporary-evidence-and-verified-statuses). PR-title and commit
validation use the base revision's validator, with the existing workflow-embedded
bootstrap reference when that file is absent. Tag validation still uses the
tagged revision's validator. No tag is created by validation.

Each workflow helper invocation has a unique repository/run/attempt/task/shard/random
container name and ownership label, with the job name used when no task is set. Cleanup verifies that ownership before removal and
checks container absence afterward. It accepts the exact container-specific
`Error: No such container: NAME` and `Error response from daemon: No such container: NAME`
responses. Other daemon errors cannot prove absence.
Helper metadata under `helper-results/` records payload and cleanup exit codes,
run, attempt, job and elapsed time. It remains local to the ephemeral job; payload
and cleanup status are printed in the job log. A cleanup error fails the helper.
The helper jobs share a 225-second payload budget across their invocations. Shard
verification shares that window with task execution and cleanup, measured before
checkout; an exhausted window fails without creating another container. Each helper has
a five-second termination grace and a 35-second cleanup deadline with its
own five-second grace. Each job still stops at five minutes. The shared
225-second ceiling, 35-second cleanup bound and both five-second
graces remain. The adapter reserves cleanup and verifier time inside that shared
window as described above. The helper migration retained task counts;
issue #124 changes the database partition described above. This PR combines
the quality tasks and selects infrastructure scenarios by changed inputs.
Superseded-run cancellation does not set a fleet capacity limit.

Local helper regressions and safe tag replay need Python for the test harness:

```bash
python3 -m unittest discover -s tests -p test_ci_helper_migration.py -v
python3 -m unittest discover -s tests -p test_ci_gate.py -v
python3 tests/test_ci_workflow_contract.py
python3 scripts/ci/check-repository.py
```

The replay executes the workflow's tag step against synthetic valid and invalid
refs through a fake Docker transport. The transport runs the actual launcher
shell and GNU tar against a temporary directory. When the harness runs as root,
it drops the payload to UID/GID 65534. It checks preservation of the tmpfs root
permissions and both supported container-absence messages. It creates no Git tags
and proves no container isolation or hosted tag trigger. Docker-backed local
reproduction of the same validator uses:

```bash
input=$(mktemp -d)
trap 'rm -rf "$input"' EXIT
cp scripts/ci/commitlint.py "$input/commitlint.py"
chmod -R a+rX "$input"
tar -C "$input" -cf - . |
  docker run --rm -i --network none --read-only --cap-drop all \
    --security-opt no-new-privileges --user 65534:65534 \
    --tmpfs /tmp:rw,noexec,nosuid,nodev,size=4m \
    python:3.12.11-slim-bookworm@sha256:519591d6871b7bc437060736b9f7456b8731f1499a57e22e6c285135ae657bf7 \
    sh -c 'work=$(mktemp -d /tmp/asic-input.XXXXXX) && tar --no-same-owner -xf - -C "$work" && cd "$work" && python3 commitlint.py --version-tag "$1"' sh v1.2.3
```

Self-hosted execution does not consume GitHub-hosted compute minutes. These
workflows no longer use GitHub Actions artifact storage. ci-fleet runners validate
raw evidence before exiting; evidence verification receives compact verified statuses and
inventory fingerprints through GitHub check metadata. No Nextcloud, object-storage
service, shared filesystem, host configuration or new credential is required.
GitHub still schedules Actions jobs and hosts check metadata and console logs.
Account restrictions, unavailable APIs or missing verified statuses can still fail
required validation. This is not a migration away from Actions orchestration.

Review repository-contract routing changes in the implementation PR. Full CI
runs CI scripts and configuration directly from the same-repository PR head.
Keep #118 open until a fresh
eligible private-repository PR run at the final reconciled head proves planning,
all required shards, commit/title validation and the final gate on ci-fleet.
Record run/job IDs, task and cleanup exit codes and verified-status records. Safe tag
replay is separate from an actual tag-trigger run, which requires separately
authorized release activity. This migration does not satisfy #93's native merge
enforcement prerequisite or authorize auto-merge, billing or host changes.

## Avoiding repeated work

Related issue: [#129](https://github.com/RandomDevelopment/asic-testbench/issues/129).

Validation runs on opened, reopened and synchronized PRs, including drafts. Marking an already validated draft ready for review does not repeat validation. An edit validates only when the target base changes. Title and description edits do not request Full CI workers or cancel active validation. Their skipped gate is named `CI metadata edit`, so it does not publish a skipped success under the required `Full CI gate` name. Closing a PR does not trigger this workflow. Edits to an already closed PR skip validation under the metadata check name and cannot cancel default-branch work. New validation runs cancel obsolete validation for the same PR, including an already running evidence-verification job. The required `Full CI gate` is a separate small reporter that runs after failed or cancelled verification, requires verification success and explicitly fails on workflow cancellation. It performs no checkout, container execution or API calls, so cancellation cannot publish a skipped success under the required name. The full plan has 54 workers and three orchestration jobs, for 57 Full CI jobs. Commit/title checks have their own cancellation group.


The canonical full plan has 54 workers. Only PRs limited to eligible test and documentation inputs omit the seven container/lifecycle workers, leaving 47. The reviewed selector is `scripts/ci/selection.py`. Eligible inputs are database/feature/unit-test files, files under `docs/`, and root Markdown files. Database safety guard and quality-policy tests remain exceptions. Changes to `tests/Database/DatabaseLifecycleTest.php` or `tests/Database/CoordinationTest.php` also retain the full plan because lifecycle shard 2/3 runs those probes concurrently. Production application code, including domain/application, Livewire, HTTP, models, resources and routes, always retains the full plan because it can affect production image construction and proxy probes. Infrastructure, dependency, configuration, test-support, CI and unknown inputs also require all scenarios, including mixed changes. Empty diffs also require the full plan. Deletions and both sides of renames count as changed inputs.

The plan and evidence-verification jobs independently compute the NUL-delimited diff between the exact base and head, with external diff helpers and rename detection disabled. Both load the selection policy and canonical plan from the exact tested commit. Evidence verification does not trust the matrix or a reduced-plan output from the plan job. It rejects missing or unexpected jobs for its independently selected plan. Every selected worker still validates its own cleanup, output and exact revision before emitting evidence.

A weekly full validation runs Monday at 05:17 UTC on the default branch. Manual default-branch dispatch and local `./scripts/ci/run.sh full` also use every canonical task. Application/browser/MariaDB coverage and dependency audits remain required for ordinary PRs; only the infrastructure scenarios are conditional. Scheduled coverage does not provide evidence for another PR head or replace fresh required PR validation.

`./scripts/ci/run.sh quality --shard 1/1` runs formatting, syntax and policy using one application image and one owned project. Each command retains its own stdout, stderr and exit record. The first failure stops the task and still performs canonical cleanup. The verifier requires successful evidence for all three commands. Static analysis remains separate to preserve the existing task budget. Individual `scripts/testing/run.sh format`, `syntax` and `policy` commands remain available for focused reproduction.

All eight repository shards retain their disjoint regression inventories. Shared contract regressions and fixture validation execute only in shard 1. A standalone unsharded `python3 scripts/ci/check-repository.py` still runs everything. No task, cleanup, termination-grace or five-minute deadline is increased. Task counts are derived from the plan; runtime savings require hosted measurement. Database workload balancing is retained from issue [#124](https://github.com/RandomDevelopment/asic-testbench/issues/124).

Repository run 40280846405 at e3abff6 exhausted its payload budget in shard 4/4 after about 118 seconds of image construction and 106 seconds of tests. A cached local reproduction passed in 142 seconds; a classic-builder run with cache disabled passed in 213 seconds, leaving only 12 seconds below the 225-second payload limit. The repository suite now uses eight deterministic partitions to leave more test time after cold image construction. The complete discovered inventory still runs exactly once; shared contract and fixture checks remain in partition 1. All payload, cleanup, termination-grace and five-minute job limits remain unchanged. Fresh exact-head hosted validation remains required.


## Acceptance reconciliation on 2026-11-03

Issue #118's helper migration and temporary-result follow-up have complete
final-head acceptance in run 39006905631, attempt 1, at `3c7e804d082bae1ab3f6b65d0a0f0a6532d87cc3`.
Conventional validation run 39006845924 also passed. Later PR #151 acceptance
validates the retained implementation on a tree identical to current main.
The [completion ledger](completion-ledger.md) records its closure and the exact
source, base, run and cleanup evidence. Earlier pending-acceptance notes above
are historical; they do not replace these actual results.

PR #130's final acceptance was cancelled, not successful. Its retained CI
reductions later passed in the complete PR #151 run. Issue #129 remains open
until the corrected current counts and browser commands reach main. Historical
budget failures are tracked under #14/#124;
see the [stage measurements and owner action](ci-budget-investigation.md).

## Public source mirror

The private `RandomDevelopment/asic-testbench` repository remains the source of
truth. The **Sync public mirror** workflow publishes `main` and tags beginning
with `v` to [asic-testbench-public](https://github.com/RandomDevelopment/asic-testbench-public).
Treat those refs and their history as public, including annotated tag messages.
Push changes and cut release tags in the source repository. GitHub Actions is
disabled on the mirror.

Before the workflow can use the deploy key, Gitleaks scans commits reachable
from the outgoing refs beyond the audited initial mirror commit. It also scans
their commit messages and annotated release tags. Release tags must point to
commits. A finding stops the push.

The workflow runs on `docker-ci` and uses the source's
`PUBLIC_MIRROR_DEPLOY_KEY` Actions secret. Its corresponding SSH deploy key has
write access to the mirror only. To retry a failed sync, dispatch the workflow
from `main` in the source repository. The push fails if a destination ref would
need to be overwritten.

The push connects to GitHub SSH on port 443. On Debian fleet runners without
OpenSSH, the job uses packages verified by Debian's signed APT indexes and
unpacks them into a temporary directory.
