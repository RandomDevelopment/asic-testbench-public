# ci-fleet consumption

Reviewed ci-fleet revision `02b7f53cf2197c6162aa29cc2eed13677d12b459`, its normative PROJECT-STANDARD contract, established consumer mmrss revision `8c57330915d05cb49cfe1968a0a9bdcc745fad8d`, and rd-delivery-config revision `96bbca6e5e051c0d8039279c8696bfd395fb2d87`. ASIC Testbench is already authorized for `docker-ci` in `trusted-ci` through selected-repository runner group `trusted-private-ci`. No delivery-config change is needed. ASIC Testbench remains CI-only. Rechecked current ci-fleet main `92462be969f702f773301f0841932692507b859c` on 2026-10-10. Its project contract and plan action are unchanged from the pinned revision. Also reviewed the current mmrss consumer at `db8fb0279d89e135a743e1f12c4f3c76cbcddd95`, including its task plan, shard adapter, and five-minute workflow jobs. Delivery configuration remains at the recorded revision.

`./scripts/ci/run.sh fast` and `full` expand the same plan used remotely. Direct reproduction uses `./scripts/ci/run.sh database --shard 1/2`, or `repository-contract --shard 1/4` through `4/4`. All application code, dependency tools, browsers, and fixture validation run in project-owned pinned containers. Host requirements are Linux, Bash, Git, Docker, and Compose. The plan parser also runs in a project container.

The repository regression task uses the reviewed existing deterministic partition from `b724d4cf78101f4acc940b8baff393c735480437`. Sorted discovered test IDs belong to exactly one of four shards. The application task runs unit/feature tests; the database task owns all MariaDB tests and migrations. Independent tasks cover formatting, static analysis, syntax, policy, advisory audit, browser checks, persistent container startup/restart, and controlled-failure, cancellation, and concurrent lifecycle checks. No repository concurrency cap encodes fleet capacity.

Every task writes a source revision, shard, exit code, and measured duration under `artifacts/ci`. Application commands retain their own JUnit/tool output under `artifacts/testing`. The workflow uploads results even on failure. No generated passwords, encryption keys, database environment, or customer data belong in artifacts. MariaDB always uses newly generated test credentials, a fresh project, and disposable storage. No fixed host ports, container names, hardware, host networking, or socket mounts exist.

Ordinary jobs stop at five minutes. The adapter bounds each task payload to four minutes and reserves the remaining time for cleanup and artifact upload. Timeout returns exit 124; it is a failing check. Full aggregates are local sequential reproductions and can exceed five minutes; the fleet schedules individual task shards. Record measured task durations and split a task if its payload exceeds four minutes. Passing evidence applies only to its exact source revision. A canceled job is incomplete and must be rerun after correction.

The workflow stays manual while the prerequisite stack is under review. No PR-trigger policy, runner access, credentials, fleet capacity, controller configuration, release, or deployment changes are included. Rollback keeps the prior manual runner route and reverts consuming-project scripts/workflow changes; it does not alter fleet hosts. Earlier timed-out run 37794114362 is rejected as passing application evidence.

Artifacts use a run-owned Docker volume. Cleanup copies its contents through the Docker API before removing the volume, so runner and daemon filesystems need not coincide. The four repository shards reserve more time for cold image construction. Hard runner cancellation can bypass traps; resources retain project identity for fleet-owned recovery.

The test service initializes the shared artifact volume with writable permissions before the browser starts. The browser image therefore needs no extra filesystem-preparation layer. This avoids an unnecessary image-layer commit on the fleet classic builder while preserving non-root browser execution.

Lifecycle checks use three deterministic shards for controlled failure cleanup, concurrent disposable databases, and cancellation. `./scripts/testing/lifecycle.sh` runs all three locally. Reproduce each fleet payload with `./scripts/ci/run.sh lifecycle --shard 1/3`, `2/3`, or `3/3`. Container image construction overlaps the no-database guard suite, and no database starts until that suite passes.

Container checks use three deterministic shards. `containers --shard 1/3` verifies the production queue timeout and worker and scheduler commands. `containers --shard 2/3` verifies service restart and database persistence after container replacement. `containers --shard 3/3` verifies proxy recovery after FPM address replacement. Each shard provisions and removes its own project and database.

Nested tasks register only their newly owned Compose projects after collision guards pass. If the payload timeout kills a nested cleanup trap, the outer adapter removes those projects by label and their exact image tags in a separate 35-second cleanup window. Payload termination and cleanup each have a 5-second termination grace, leaving fifteen seconds of the five-minute job budget after both deadlines for setup and reporting. Cleanup output is retained in `cleanup.log`. Cleanup failures fail the task and preserve an already failing payload's exit code. A failed Git status records unknown source cleanliness.

Before recording clean source evidence, both the task adapter and canonical application runner recheck source status, ignored source inputs, and the checkout revision after cleanup. A changed checkout marks the result dirty; failed Git reads leave cleanliness unknown.

The reaper inspects each resource type once for an empty project and verifies again after any removal. Its progress log identifies each inspection, so a slow Docker call can be located in retained cleanup diagnostics.

Task results record `cleanup_exit_code` independently from `exit_code`. A cleanup failure turns a successful payload into failure and preserves an already failing payload's code. The controlled-failure lifecycle shard requires the expected FailureProbe JUnit evidence and successful canonical cleanup before it passes, including standalone local execution.

The cancellation shard also requires successful canonical cleanup metadata before accepting exit 143. Canonical cleanup verifies removal of every built project image as well as containers, networks, and volumes.

The adapter and canonical runner share the Docker-allowlist input check. Ignored documentation, workflow, and container inputs mark source evidence dirty. The scanner fails unreadable sources rather than treating them as empty.

Repository-contract shards retain combined Docker build stdout and stderr in `build.log`, including failing or timed-out builds before the payload starts. Build failures preserve their original exit code in task metadata.

The repository image groups its allowlisted inputs into fewer copy layers to reduce cold construction time on the fleet classic builder. Image-input tests still verify every required validator input is packaged and quarantined sources are excluded.

The parent reaper reuses canonical cleanup metadata only when its revision matches the checkout and its cleanup exit code is zero. Missing, mismatched, or failed metadata requires resource inspection and cleanup.

Database coverage uses two deterministic method shards. Reproduce them with `./scripts/ci/run.sh database --shard 1/2` and `2/2`. The canonical standalone `./scripts/testing/run.sh database` still runs the entire database suite. Each fleet shard inventories PHPUnit methods inside its pinned application container, groups a method's datasets together, and records its selection under the owned artifact volume. Both selections must be disjoint and cover the complete inventory. Increasing the suite beyond one payload's four-minute budget changes its partition, not its five-minute job limit, four-minute payload deadline, thirty-five-second cleanup deadline, or either five-second termination grace.
