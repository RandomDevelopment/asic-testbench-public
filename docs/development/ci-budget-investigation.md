# Main CI budget investigation

The completion run began with 55 open issues and a target of 28 on main
`dc9f6cba4bc120e7d67e89ba755cee51978de199`. This investigation uses complete
GitHub job metadata and timestamped console logs. It does not infer success
from PHPUnit output or a verified receipt when the job itself failed.

## November 21 accepted correction

PR #161 merged as `e6b507171fcfdbaae8adc5b8182e65c9a91a13e2` after
[run 44926945632](https://github.com/RandomDevelopment/asic-testbench/actions/runs/44926945632)
passed all 54 task shards, cleanup verification and the Full CI gate. It includes
the lifecycle clock correction, three dedicated database proofs, five browser
shards and schema reuse across consecutive opt-in classes. The current
[deadline contract](ci-gate.md) retains the five-minute job cap and reserves
cleanup and verification time around a 185-second shared payload allowance.
The failures below remain historical evidence. PR #158 inherits the accepted
producer and still needs complete acceptance for its additional application
changes; no old failure was converted into a pass.

## Retained failures

[Scheduled run 41453182823](https://github.com/RandomDevelopment/asic-testbench/actions/runs/41453182823)
and [manual run 41147437384](https://github.com/RandomDevelopment/asic-testbench/actions/runs/41147437384)
both ran this main SHA, attempt 1. Each had 53 jobs. The scheduled run failed
five task jobs, verification and the final gate. The manual run failed three
database jobs, verification and the final gate. Neither attempt is accepted.

| Scheduled task and job | Runner suffix on fleet-01 | Measured stages and failure |
| --- | --- | --- |
| [Database 3/30, 125303334049](https://github.com/RandomDevelopment/asic-testbench/actions/runs/41453182823/job/125303334049) | `73dd2410` | Canonical start to PHPUnit suite start 96.4 seconds; 24 tests completed in 121.8 seconds with PHPUnit exit 0. Cleanup began at 13:32:15Z. Image removal completed, but the proxy image absence check started without a finish before job exit 124. No accepted complete cleanup/verifier result. |
| [Database 19/30, 125303334155](https://github.com/RandomDevelopment/asic-testbench/actions/runs/41453182823/job/125303334155) | `32f4904a` | Setup 102.5 seconds; 24 tests completed in 103.8 seconds with PHPUnit exit 0. Owned test-image removal started at 13:38:30Z without a finish before job exit 124. |
| [Database 8/30, 125303334236](https://github.com/RandomDevelopment/asic-testbench/actions/runs/41453182823/job/125303334236) | `948967fa` | Setup 77.1 seconds. The complete-interval EvaluationTest method took 89.9 seconds by itself. Termination arrived during a later test at 13:50:36Z; timeout escalation printed `Killed` five seconds later. Job exit 137 is explained by the timeout escalation, not evidence of OOM. |
| [Quality 1/1, 125303334434](https://github.com/RandomDevelopment/asic-testbench/actions/runs/41453182823/job/125303334434) | `1ddce90c` | Cached build finished at 13:42:46Z; formatter return appeared at 13:45:32Z. This buffered span includes container startup and formatting and cannot separate those costs. Syntax return followed 34.5 seconds later, policy 4.3 seconds later, cleanup completed at 13:46:14Z. Receipt appeared at 13:46:18Z, but helper returned payload 124 and cleanup 0 at 13:46:22Z. |
| [Containers 1/3, 125303334445](https://github.com/RandomDevelopment/asic-testbench/actions/runs/41453182823/job/125303334445) | `89269926` | Cold PHP-extension build took 129.6 seconds, Composer install 16.6 seconds, web image export 26.5 seconds. Database started at 13:47:19Z; timeout interrupted web startup at 13:47:39Z. The guard's artifact-export container creation took 43 seconds. Fallback removal of the owned web image took 23 seconds; proxy removal exhausted the separate 35-second cleanup window. Job exit 137, cleanup failed. |

The earlier manual run failed database jobs
[124375894596](https://github.com/RandomDevelopment/asic-testbench/actions/runs/41147437384/job/124375894596),
[124375894663](https://github.com/RandomDevelopment/asic-testbench/actions/runs/41147437384/job/124375894663) and
[124375894786](https://github.com/RandomDevelopment/asic-testbench/actions/runs/41147437384/job/124375894786),
on fleet-01 runners `837dd834`, `726166bf` and `b7a972f9`.
Database 5/30 spent 205.6 seconds before its suite began and timed out during tests.
Database 8/30 completed 24 tests in 152.5 seconds after 62.7 seconds of setup,
then timed out during owned-image removal. Database 24/30 did not reach its test
suite. Its build included 67.0-second extension compilation, 54.8-second Composer
installation and 38.3-second export before timeout. These are retained failures.

## Comparison with successful jobs

For database jobs in the scheduled run, fleet-01's median canonical setup was
63.4 seconds and median completed suite duration was 99.3 seconds. Fleet-02's
corresponding medians were 17.2 and 15.7 seconds. There were 9 database jobs on
fleet-01, including 3 failures, and 21 on fleet-02, all successful. The suite
median excludes the interrupted suite and is not a passing aggregate.

The same difference exists in historical successful
[PR #151 run 41001405242](https://github.com/RandomDevelopment/asic-testbench/actions/runs/41001405242),
at head `141ab9a74b87642a3762179722b238f70efe74d6`, base
`cbc7012f6649a4c07e8e1639d7de6eaf3446f6db`, attempt 1. Its tree exactly matches
the reviewed main tree, and all 53 jobs passed. Database 8/30 on fleet-01 spent
43.3 seconds in setup and 165.0 seconds in tests, leaving little headroom.
The historical success does not invalidate either later failure.

These observations correlate with runner placement. They do not identify host
CPU, storage, memory, contention, daemon locking or cache policy as the root
cause. No host diagnostics or fleet administration were performed.

## Repository corrections and remaining owner evidence

The schema-reuse and evaluation-read corrections below belong to application
commit `90f25a9`. The lint and partition corrections belong to the separately
reviewed immutable producer `f8deb392f922e77f2942c7b19a3c63ee9999b677`.
The application corrections are included in the integration branch, not in that
producer revision. Both still require final integrated acceptance.

The ComponentTest 12-case recovery family in database 3/30 spent 40.8 seconds
rebuilding its schema and 31.3 seconds in behavior assertions. It now uses the
existing schema-reuse fixture, with its temporary trigger changes restored in
`finally`. EvaluationTest uses the same fixture. Cases, safety commits and
assertions remain intact.

Saved evaluation reconstruction issued 40 queries for four sample/component
pairs. Batched reads retain the existing hash, provenance and parser validation.
The focused regression limits reads to eight and reproduces the same result.
This correction does not eliminate cumulative evaluation of the 63-sample
healthy interval. A local instrumented replay measured 70.0 seconds in the
sample loop and 0.46 seconds in saved-input reconstruction after batching.
The diagnostic instrumentation was removed after measurement.

The syntax command previously started PHP separately for every file. The locked
PHP supports multiple files in one lint invocation, preserving compile checks
without executing source. The regression also requires diagnostics for errors
in more than one file and preserves a nonzero exit if any file fails.

The complete-interval proof remains unchanged. Its measured workload needs a
dedicated database partition alongside the existing dedicated 51-workflow report
history proof. This changes selection and trusted recomputation together, keeps
30 database shards and the full inventory, and requires separate producer
approval before hosted acceptance.

The fleet owner can investigate the exact time windows and runner identities
above for Docker create/export/remove latency, cold-cache behavior and available
CPU/storage/memory measurements. The consuming repository cannot determine those
causes from console timing alone. No routing, capacity, concurrency cap, host
configuration or deadline change is proposed. The 225-second payload, 35-second
cleanup, both five-second termination graces and five-minute job ceiling remain.
Checkout and trusted verification still consume their existing shared allowance.

Fresh complete acceptance must use one final head/base and run attempt, including
cleanup and the final gate. Partial jobs and old attempts cannot be combined.

## Metadata-only approval attempt

Automatic [run 41588749524](https://github.com/RandomDevelopment/asic-testbench/actions/runs/41588749524),
attempt 1, tests approval head `8ed83b8cdd39bbe97009dec4ef3e56a9632815a7`
against unchanged base `dc9f6cba4bc120e7d67e89ba755cee51978de199`.
It uses the base producer, not the proposed `f8deb392` or application corrections.
Five inspected database jobs failed before completing their suites. The overall
run was still active when this snapshot was recorded; these are not final totals.

| Shard and job | fleet-01 runner suffix | Setup before suite | Suite before timeout |
| --- | --- | --- | --- |
| [1/30, 125760399357](https://github.com/RandomDevelopment/asic-testbench/actions/runs/41588749524/job/125760399357) | `63ebe90f` | 141.9 s | 81.3 s; dedicated report-history method incomplete. |
| [25/30, 125760399405](https://github.com/RandomDevelopment/asic-testbench/actions/runs/41588749524/job/125760399405) | `415793a0` | 159.7 s | 63.6 s; 7 of 24 cases completed. |
| [8/30, 125760399419](https://github.com/RandomDevelopment/asic-testbench/actions/runs/41588749524/job/125760399419) | `c1adbde8` | 123.9 s | 100.4 s; 11 of 24 cases completed. |
| [12/30, 125760399425](https://github.com/RandomDevelopment/asic-testbench/actions/runs/41588749524/job/125760399425) | `6d00030f` | 150.6 s | 73.7 s; 8 of 24 cases completed. |
| [27/30, 125760399446](https://github.com/RandomDevelopment/asic-testbench/actions/runs/41588749524/job/125760399446) | `e86952a4` | 98.8 s | 125.3 s; 23 of 24 cases completed. |

All five had cached PHP-extension and Composer layers. Cached image export took
24.0 to 35.1 seconds, and MariaDB start-to-healthy took 35.5 to 47.5 seconds.
Database 25 spent 32.9 seconds loading the 1.14 kB Dockerfile, between
06:17:17.349 and 06:17:50.143 UTC. Database 12 spent 36.9 seconds on that step,
between 06:21:22.703 and 06:21:59.489 UTC. Database 1's image write took
33.1 seconds between 06:16:44.136 and 06:17:17.090 UTC, followed by a further
33.7-second gap before provenance resolution. These windows need fleet-owner
correlation with Docker/BuildKit and existing system measurements; they do not
establish a host cause.

All five printed termination followed by the five-second timeout escalation and
exited 137. None reached a trusted receipt. Database 1's parent reaper ran for
about five seconds, then preserved Docker's error that a container removal was
already in progress. Subsequent absence checks completed. Its generic cleanup
failure message does not prove exhaustion of the 35-second deadline. The other
four interrupted cleanup paths also lack accepted complete cleanup evidence.
This cleanup race did not cause the preceding payload timeout.

Successful fleet-02 database jobs 125760399350, 125760399378 and 125760399524
reached their suites in 18.6, 17.6 and 24.5 seconds. Their complete suites took
21.6, 15.3 and 10.6 seconds, with verification helper payload and cleanup 0.
They are different workload samples and do not form a passing aggregate with
failed jobs. Even the already dedicated report-history method failed after
141.9 seconds of setup, so the new evaluation partition alone cannot guarantee
resolution of these setup delays.

PR #157 cannot merge with this evidence. A new attempt requires a concrete
correction or evidenced changed condition, not another unchanged retry. The
fleet owner must investigate the recorded runners and windows. Integration
work continues locally with all original deadlines, routing and capacity intact.

Four later failures in the same approval attempt were also inspected. All ran
on fleet-01, bringing the inspected task-failure count to nine.

| Task and job | Runner suffix | Measured budget and result |
| --- | --- | --- |
| [Database 24/30, 125760399480](https://github.com/RandomDevelopment/asic-testbench/actions/runs/41588749524/job/125760399480) | `420a7fbc` | Setup 84.5 s; suite interrupted after 138.7 s and 19 of 24 cases. Exit 137; cleanup unverified. |
| [Database 7/30, 125760399539](https://github.com/RandomDevelopment/asic-testbench/actions/runs/41588749524/job/125760399539) | `35020a5f` | Setup 93.0 s; suite interrupted after 129.8 s and 21 of 24 cases. Exit 137. Fallback cleanup lasted about 18 s and failed on container removal already in progress, not demonstrated deadline exhaustion. |
| [Quality 1/1, 125760399619](https://github.com/RandomDevelopment/asic-testbench/actions/runs/41588749524/job/125760399619) | `ca5a610f` | Build 31.4 s; buffered startup/formatter span 134.6 s; syntax 44.6 s; policy 5.7 s. Checks completed, but owned-image removal was interrupted. Exit 124. |
| [Database 17/30, 125760399646](https://github.com/RandomDevelopment/asic-testbench/actions/runs/41588749524/job/125760399646) | `f93e76aa` | Setup 68.8 s; all 24 tests completed in 146.6 s. Proxy-image absence verification was interrupted. Exit 124. |

Database 17's image export took only 0.3 seconds. Its test preparation consumed
100.8 seconds, so export latency alone cannot explain these failures. The
repeated migration work and syntax process starts support the bounded repository
corrections; setup variability still requires the fleet-owner evidence above.

## Completed approval result and operator merge

Approval run `41588749524`, attempt 1, finished with 41 passing and 12 failing
jobs. The tenth failed task was database 9/30, job `125760399428`, runner
`ci-fleet-rd-ci-fleet-01-a9acc21a`. Setup took 93.4 seconds; all 24 tests then
completed in 127.7 seconds. About four seconds of payload budget remained.
Compose teardown began at 06:54:34.890 UTC and database stopping reported an
error at 06:54:35.942 UTC. Exit 124 and missing accepted cleanup evidence mean
the job failed despite PHPUnit success.

Verifier `125773733326` rejected the failed prerequisites with payload 1,
cleanup 0. Final gate `125773878267` rejected failed evidence verification.
The complete job accounting is retained in
[PR #157 comment 6597543128](https://github.com/RandomDevelopment/asic-testbench/pull/157#issuecomment-6597543128).
Integration run `41593268957`, attempt 1, at `54e4d87` correctly rejected the
unapproved producer in planning and verification and ran no matrix. Its final
gate also failed. Neither run was retried.

Nick Foster subsequently merged metadata-only PR #157 at 2026-11-03 07:33:11
UTC as main `25f70b6b259b79dbdcfaa84c57dcb50be45f12ab`. The only main change
adds independently reviewed producer `f8deb392` to the trust file. This is an
operator merge, not passing acceptance. The failed approval attempt remains
failed and no integration check has passed at the new base. The coordinator
has not pushed, dispatched or retried CI in this continuation.

The separate local seed investigation and cancellation-check correction are in
the [bench acceptance map](acceptance/bench-2026-11.md#local-browser-seed-continuation).
They concern application database round trips and a deadline crossed during a
read. They do not explain fleet image-export/startup delays, prove a host fault,
or authorize any fleet/VM action. No additional producer change is required by
this local correction.

## Fleet owner's retained assessment

The fleet owner completed a retained-evidence assessment at
2026-11-03 07:47:42 UTC without a new host/VM connection or validation. It found
no Nov3 recurrence/lifecycle record or corrected live condition for these
failures. The Nov2 kernel evidence establishes memory-cgroup kills of exact
proxy `9ffa2bfa` in that earlier window; it does not establish Nov3 OOM.
Fleet PR #163 changes bounded upload-cache handling but has not been adopted
live. Its native memory proof is not a MariaDB, BuildKit or cleanup performance
benchmark. Database 17's 0.3-second export and 100.8-second test preparation
remain evidence against an export-only explanation.

The owner prepared, but did not authorize or execute, one worker01-only read
for 2026-11-03 06:16:30 through 06:22:15 UTC. It would collect two bounded
journal groups for the exact known proxy/daemon lifecycle and kernel OOM, once,
within 30 seconds and 65,536 projected bytes, with no retry or fallback. It
excludes container inspection and current resource inventory. It tests the
selected setup windows, not every later failure. Missing, capped or empty
coverage remains unknown. Existing grants do not cover this proposal.

Retained local records are under
`/root/pr157-timeout-qqj9iufv/retained-dependency-handoffs-20261103/`.
The assessment file `asic-retained-assessment.json` has SHA256
`000de43bec81aae369e7f4777b1161a9785b7b1e31267518d05817d193e1438c`.
The unapproved `worker01-asic-minimum-read-NOT-AUTHORIZED.json` has SHA256
`d9a6bb89b3fe78443172cdaa609d93e05b59960406ae47400352b7408707fb17`.
The source owner retains the application and producer admission boundaries.
No ASIC retry is released by this assessment. Native fleet run `41568942095`,
attempt 2, then the approved fresh worker02 read retain serial priority and
exclusive custody; this coordinator opened no new producer or host operation.
Passing individual test output does not turn either final 124 exit into success.

## Authorized final attempt on November 3

Nick's NEW decision 1A authorized independent review of candidate
`c256ce8d54853b0b9501d9b4c2e988cdd0ba6ef7` against main
`25f70b6b259b79dbdcfaa84c57dcb50be45f12ab`, then one automatic complete
acceptance attempt despite PR #157's failed earlier approval validation.
The [operator decision](https://github.com/RandomDevelopment/asic-testbench/pull/158#issuecomment-6599840231)
and [independent approval](https://github.com/RandomDevelopment/asic-testbench/pull/158#issuecomment-6600113288)
identify exact diff SHA256
`58d4958d31909c7df069857bb17d1b2cd7b21221617a406e589a3a25fdf5c38a`.
All protected inputs still match reviewed producer `f8deb392`. The source was
pushed once. No manual duplicate, old-run retry or full local duplicate ran.

[Full CI 41612143895](https://github.com/RandomDevelopment/asic-testbench/actions/runs/41612143895),
attempt 1, completed with failure at 10:11:29 UTC. All 53 jobs ran: 46 passed
and seven failed. The 50-task matrix had 45 passes and five failures. Planning
passed; verification and the final gate failed. No partial result supplies
acceptance. All five failed task runners were on fleet-01; successful tasks
also ran there. Placement remains correlation, not a diagnosis.

| Failed task and job | Runner suffix | Measured result and cleanup |
| --- | --- | --- |
| [Database 14/30, 125836795208](https://github.com/RandomDevelopment/asic-testbench/actions/runs/41612143895/job/125836795208) | `0605b3b7` | All 25 cases passed. Build/provenance 22.30 s, database startup 26.01 s, healthy-to-suite 21.95 s, suite 114.42 s including 76.51 s preparation. Logged task cleanup 16.31 s, image removal 10.69 s. Shared window 09:36:48–09:40:33 UTC; receipt appeared at 09:40:33.223. Helper returned payload 124, cleanup 0. The receipt cannot override failure. |
| [Database 28/30, 125836795469](https://github.com/RandomDevelopment/asic-testbench/actions/runs/41612143895/job/125836795469) | `93eab1c2` | All 25 cases passed. Build/provenance 8.78 s, database startup 23.51 s, suite 140.49 s including 74.06 s preparation. Logged cleanup 29.12 s, image removal 23.13 s. Shared window 09:49:16–09:53:01 expired during cleanup. Exit 124 at 09:53:09.687; no trusted receipt/helper result. The log does not distinguish outer task timeout from verification-start budget refusal. |
| [Database 1/30, 125836795251](https://github.com/RandomDevelopment/asic-testbench/actions/runs/41612143895/job/125836795251) | `01f29c06` | Dedicated report-history test did not finish. Build/provenance 70.30 s included 40.2 s Dockerfile-definition progress and 16.5 s export. Database startup 48.51 s. Test execution began 177.61 s after shared-budget start. TERM at 09:56:40.345 and escalation 4.98 s later explain exit 137 without proving OOM. Child cleanup entered service-log collection; fallback aggregate metadata is unavailable and cleanup acceptance remains unproved. |
| [Containers 1/3, 125836795413](https://github.com/RandomDevelopment/asic-testbench/actions/runs/41612143895/job/125836795413) | `50def86e` | Guard passed 14 tests; runtime probes completed, including six replay-agent reads and worker timeout. Runtime before cleanup 153.07 s. Agent build 41.78 s included 28.0 s export. Runtime cleanup 56.61 s included 44.64 s owned web-image removal. Shared window 09:55:09–09:58:54 expired before final resource checks at 09:58:58.782. Exit 124, no receipt/helper result. |
| [Database 24/30, 125836795629](https://github.com/RandomDevelopment/asic-testbench/actions/runs/41612143895/job/125836795629) | `1374c1fb` | All 25 cases passed. Build/provenance 46.43 s, database startup 36.51 s, suite 99.01 s including 67.20 s preparation. Logged cleanup 18.31 s, image removal 7.10 s. Shared window 10:06:42–10:10:27 expired before last cleanup at 10:10:28.256. Exit 124 at 10:10:28.749, no receipt/helper result. |

For DB28, Containers1 and DB24, the logged cleanup operations completed without
an explicit cleanup-deadline failure. Their aggregate canonical result files
are not exposed in the job logs and no trusted receipt accepted them. This is
not a claim of independently verified cleanup. Normal child cleanup remains
inside the task payload; the separate 35-second deadline bounds fallback
reaping and helper cleanup. Neither deadline nor either grace period changed.

Same-run [DB5, 125836795411](https://github.com/RandomDevelopment/asic-testbench/actions/runs/41612143895/job/125836795411)
passed on fleet-01 with a 97.19-second suite, 60.02 seconds of preparation and
29.02 seconds of cleanup, including 24.57-second image removal. Its helper
returned payload 0, cleanup 0. [DB10, 125836795234](https://github.com/RandomDevelopment/asic-testbench/actions/runs/41612143895/job/125836795234)
passed on fleet-02 with a 14.14-second suite, 8.70 seconds of preparation and
2.55 seconds of cleanup. These are different test selections, not controlled
host experiments. DB5's longer image removal and successful result rule out
image-removal duration alone as an explanation for DB14.

[Verifier 125852965178](https://github.com/RandomDevelopment/asic-testbench/actions/runs/41612143895/job/125852965178)
passed its current-head/base helper with payload 0, cleanup 0. Its evidence
helper then rejected `all prerequisite jobs must succeed`, with payload 1,
cleanup 0. [Final gate 125853331451](https://github.com/RandomDevelopment/asic-testbench/actions/runs/41612143895/job/125853331451)
reported `Evidence verification did not succeed: failure` and exited 1.
These were required rejections, not additional budget failures.

Both browser shards passed five cases each, including the intake/retest/abort
journey across refreshes. Their trusted receipts and helper payload/cleanup
exits were 0/0. Application, quality, analysis, security, all eight repository
shards, all three lifecycle shards and container shards 2/3 and 3/3 passed.
Those results do not replace the failed complete attempt.

Automatic conventional validation `41612144001` passed. The consolidated PR
body update caused metadata-only Full CI `41612325501`, which skipped task
validation, and conventional validation `41612325343`, which passed. It did
not cancel the acceptance attempt. No skip-CI directive or coverage reduction
was used. Subsequent result handoffs use comments and do not start task CI.

The final acceptance is failed and the single NEW1A attempt is consumed. No
remaining log establishes a new repository defect or a corrected live fleet
condition. The next acceptance needs a concrete correction or evidenced changed
condition under the existing admission and review requirements. Do not rerun
unchanged work, extend limits, change routing or remove cleanup. Keep PR #158
unmerged and all nine remaining selected issues open.

### Later historical-journal result

Nick separately approved NEW7A for the previously proposed worker01 journal
window, removing only its elapsed collection limit. The sole fleet owner
consumed the once-only grant at 09:21:28.863–09:21:30.281 UTC. The first
`docker.service` query exited 1 and collection stopped before the kernel group.
The sanitized result cannot distinguish no grep matches from another query
failure. It proves neither absence nor full coverage, November 3 OOM/lifecycle
correlation, current identity or recovery. No retry, fallback or mutation ran;
`activeRemoteTransaction` is false. The original November 2 evidence remains
limited to its own window. This journal result releases no ASIC retry.

The [public handoff](https://github.com/RandomDevelopment/asic-testbench/pull/158#issuecomment-6599931131)
and local `worker01-asic-journal-7A-20261103` receipts preserve the amended scope
SHA256 `9e21e00a899e31e29ae65484f964bf550e589008066bf8f44b4bf16d87ab2b64`.
This coordinator read retained sanitized files only and performed no host action.

## NEW3A source-only continuation

The [source-only investigation](acceptance/source-only-2026-11.md) maps retained
Database 14, 24 and 28 preparation time to repeated class migrations and measures
fresh migration versus the existing truncation path with identical disposable
data. The sole focused canonical probe passed 1 test and 27 assertions, with
cleanup 0 and source_dirty true. Fresh resets took 2.70s and 2.57s; truncation
took 0.127s and 0.108s. These are local control timings, not a demonstrated
change to hosted shard duration or acceptance.

An exact paired selector/verifier patch is prepared outside the worktree as an
unapplied, unexecuted protected-input proposal. It would exchange equal-sized
method groups only when doing so reduces class/shard combinations, preserving
per-shard case counts and both dedicated proofs. Current-inventory benefit,
selection cost and concentration of expensive bodies remain unmeasured. No
application correction for the five failures was established. Database 1's
build/startup delay and Containers 1's image-removal delay remain separate
unresolved costs. Neither optional fleet evidence nor this source control
proves a changed live condition or releases another acceptance attempt.

## NEW5A local protected-source correction

The operator authorized the exact paired proposal locally and released the
timing window. The [current-inventory and runtime proof](acceptance/class-grouping-2026-11.md)
records 705 cases, equal PHP/Python partitions, unchanged per-shard case counts
and both dedicated proofs. Class/shard starts change from 502 to 224, including
253 to 120 starts using the existing reuse fixture. A four-case control retains
12 assertions in both forms and reduces fresh migrations from four to one;
setup observations are 12.187s and 3.449s. Both new canonical receipts record
dirty source and cleanup 0. A concurrent local website build was authorized,
so wall-clock values are qualified observations. The exact reset and partition
counts establish the source mechanism independently of timing noise.

Retained ordinary body/teardown concentration changes from a maximum 66.230s
to 48.039s after regrouping. These sums are not runtime predictions. The largest
count of cases outside the reuse fixture rises from 19 to 21 in an ordinary
shard. The selector adds a pair scan; observed median CLI cost changes from
0.081s to 0.313s. No full-shard or hosted margin is claimed.

The unchanged DB1 build/startup delay and Containers1 owned-image removal still
need evidence before any claim of resolution. The protected pair differs from
`f8deb392`; trust metadata is unchanged. This local candidate has no independent
successor review, producer admission or next hosted-attempt authorization.
The failed final attempt and all prior failures remain failed, and the original
19/28 closure accounting remains unchanged.

## Metadata approval attempt and November 5 reconciliation

[PR #159](https://github.com/RandomDevelopment/asic-testbench/pull/159) tested
metadata head `88dbc35f22817b88297031822fd3923c53459f2c` against base `25f70b6`.
[Run 41774024527](https://github.com/RandomDevelopment/asic-testbench/actions/runs/41774024527),
attempt 1, failed two tasks and both final gates. It executed the base producer
and application, not the proposed class-grouping producer or PR #158's later
cancellation-query correction.

| Failed task | Retained timing and result |
| --- | --- |
| [Browser 2/2, job 126390153271](https://github.com/RandomDevelopment/asic-testbench/actions/runs/41774024527/job/126390153271) | 166.939 seconds elapsed before Playwright started. The interval from final migration output to web creation was 73.736 seconds, including seed startup/execution and the next Compose transition. Four of five cases completed before timeout; the final case had no result. The outer reaper spent 21 seconds removing the test image, then failed its 35-second cleanup deadline before browser-image absence was proved. Exit 137 followed the timed termination escalation and does not prove OOM. |
| [Containers 2/3, job 126390153180](https://github.com/RandomDevelopment/asic-testbench/actions/runs/41774024527/job/126390153180) | Service startup took 51.187 seconds, migrations/routing probes 57.942 seconds, backup/restore 50.033 seconds and restart/persistence checks 37.743 seconds. Assertions, canonical cleanup and resource absence checks completed. The trusted receipt appeared at 05:06:05.233 UTC, but the helper returned payload 124 and cleanup 0 after its shared window expired. The job remains failed. |

Historical same-producer passing jobs from run `41001405242` have different
runners, dates and resource conditions. Browser pre-test time there was 82.590
seconds; container startup, migration and restore were also shorter. These are
uncontrolled comparisons and do not establish a host, proxy or OOM cause.
The container callers already overlap guard/runtime builds, and the initial and
restore schemas test separate required behavior. No safe removable check follows
from those logs. PR #158's `c256ce8` attempt passed both browser shards with the
cancellation-query correction, but failed elsewhere; it is not complete acceptance.

The operator merged PR #159 as `fadfd5a245f70d0c9eb7172821cc59e365941890` on
November 5. The [current integration](acceptance/producer-admission-2026-11.md#november-5-integration)
preserves the reviewed class-grouping correction and application fixes, and
inherits that exact main metadata. Full-send now authorizes justified complete
validation of this changed final source/base and normal merge only if the current
required checks and reviews pass. The old attempts remain failed and consumed.
No timeout, cleanup, case inventory, assertion, producer comparison or routing
change accompanies this reconciliation.

## November 5 changed-head failures

Integration head `44b4d4de8864c405964fd7c406398be657d9eeab` against base
`fadfd5a245f70d0c9eb7172821cc59e365941890` triggered
[run 42001555133](https://github.com/RandomDevelopment/asic-testbench/actions/runs/42001555133),
attempt 1, completed with 41 passed and 12 failed jobs. Ten task jobs and both
final gates failed. The initial six-task snapshot remains retained separately.
This run cannot provide complete passing acceptance.

| Task and job | Observed work and failure | Cleanup evidence |
| --- | --- | --- |
| [Database 30](https://github.com/RandomDevelopment/asic-testbench/actions/runs/42001555133/job/127157898797) | Build 120.129s, database startup 38.362s; four of 25 cases passed before timeout, then exit 137. | Child compose-down interrupted; complete cleanup unproved. |
| [Database 8](https://github.com/RandomDevelopment/asic-testbench/actions/runs/42001555133/job/127157898520) | Build 80.236s, database startup 29.368s; 20 of 25 cases passed before timeout during safety preparation, then exit 137. | Fallback removal reported a container removal already in progress and failed cleanup. |
| [Database 3](https://github.com/RandomDevelopment/asic-testbench/actions/runs/42001555133/job/127157898389) | Build 33.372s, database startup 25.476s; 22 of 26 cases passed before timeout during lease preparation, then exit 137. | Child cleanup interrupted; complete cleanup unproved. |
| [Database 15](https://github.com/RandomDevelopment/asic-testbench/actions/runs/42001555133/job/127157898707) | Build 4.044s, database startup 41.941s, tests 126.600s. All 25 cases passed; the verification notice appeared 1.465s after the shared helper deadline and helper payload returned 124. | Canonical cleanup verified and helper cleanup 0; the job still failed. |
| [Repository-contract 7](https://github.com/RandomDevelopment/asic-testbench/actions/runs/42001555133/job/127157898391) | Build 50.183s, 57 tests passed in 147.353s. The verification notice appeared 3.816s after the shared helper deadline and helper payload returned 124. | Helper cleanup 0; the late notice does not make the job pass. |
| [Containers 3](https://github.com/RandomDevelopment/asic-testbench/actions/runs/42001555133/job/127157898709) | Build 23.280s, database startup 42.256s; proxy/FPM recovery and boundary checks completed. Owned web-image removal had no finish record before exit 124. | Compose-down finished; image absence and complete cleanup unproved. |
| [Database 19](https://github.com/RandomDevelopment/asic-testbench/actions/runs/42001555133/job/127157898945) | Build 30.923s, startup 37.149s, tests 110.152s. All 25 cases passed; owned image removal started 21.559s before exit 124 without a finish record. | Complete cleanup unproved; no accepted shard receipt. |
| [Database 21](https://github.com/RandomDevelopment/asic-testbench/actions/runs/42001555133/job/127157898936) | Build 32.464s, startup 35.112s; 24 of 25 cases passed. Timeout interrupted the final scheduler case's preparation, followed by exit 137. | Cleanup interrupted; complete cleanup unproved. |
| [Database 27](https://github.com/RandomDevelopment/asic-testbench/actions/runs/42001555133/job/127157898892) | Build 26.860s, startup 32.141s, tests 97.441s. All 25 cases passed. Image removal completed after 42.899s, followed by tag and project-resource absence checks. The shared budget expired before accepted helper verification, exit 124. | Canonical cleanup operations completed, but no accepted shard receipt or passing job. |
| [Security](https://github.com/RandomDevelopment/asic-testbench/actions/runs/42001555133/job/127157898918) | Composer audit found six advisories across three locked Symfony 8.1.8 packages, exit 1. | Canonical cleanup operations and absence checks completed; no accepted passing shard receipt. |

All nine budget failures ran on fleet-01; Security ran on fleet-02.
Placement and timestamps establish neither a common
cause nor CPU, I/O, daemon, proxy or OOM attribution. Database 8 reported only
0.2s writing its image, while Dockerfile-load and pre-provenance intervals
consumed much of its build time. Database 15 built in four seconds. An export-
only explanation does not cover these failures. TERM and five-second escalation
explain the 137 exits without OOM evidence.

[Verification](https://github.com/RandomDevelopment/asic-testbench/actions/runs/42001555133/job/127174149054)
rejected the unsuccessful prerequisites, helper 1 and cleanup 0.
The [final gate](https://github.com/RandomDevelopment/asic-testbench/actions/runs/42001555133/job/127174291848)
also failed. An initial assessment draft incorrectly grouped Database 27 with
Database 19's unfinished image removal. The complete Database 27 log proves
removal finished after 42.899s. The corrected assessment retains the original
draft and preserves the failed job and missing accepted receipt.

One canonical local Database 30 control at clean `44b4d4d` passed 25 tests and
181 assertions in 195s, exit 0 and cleanup 0. The unchanged trusted verifier
accepted its inventory, selection, JUnit and cleanup with `run_id:local`.
It did not reproduce a grouping/order failure and does not replace the hosted
result or prove recovery. The [PR handoff](https://github.com/RandomDevelopment/asic-testbench/pull/158#issuecomment-6654728459)
preserves that distinction.

### Stopped-evidence setup correction

Database 3 spent 74.061s in preparation for the 14 datasets of
`StoppedEvidenceArtifactsTest::test_unbound_sources_cannot_complete_a_workflow`.
The source ran `migrate:fresh` for every case. These tests only alter replay rows
and documents; they do not change schema or test migrations. The successor uses
the existing `ReusesDatabaseSchema` fixture, as the terminal safety tests do.
It preserves fresh schema at class boundaries, empty data and migration seed
rows between cases, real commits, independent reads, every test body, provider
and assertion. No protected producer or assignment rule changes. For the
14-case provider this removes 13 repeated schema rebuilds; it does not address
build or image-removal delays.

The baseline invocation added `--debug` to a wrapper that already supplies it.
All 16 cases and 69 assertions completed without assertion failures, but PHPUnit
returned 1 for the duplicate option. Its clean-source receipt records 139s and
cleanup 0 and remains failed. The corrected candidate command was:

```sh
./scripts/testing/run.sh database --filter 'StoppedEvidenceArtifactsTest|DatabaseFixtureTest'
```

It passed 17 tests and 83 assertions, exit 0 and cleanup 0, in 90s. This includes
the existing fixture regression for fresh data, triggers, foreign keys and
independent-connection visibility. The stopped-evidence class retained the
same ordered 16 cases and 69 assertions. Its JUnit time was 67.882s before and
24.977s after. The baseline option warning, additional isolation test and
uncontrolled local resource/cache conditions limit the comparison. These are
observations, not hosted guarantees or a failing/passing functional regression.

The candidate receipt retains `source_dirty:true` at parent `44b4d4d`.
The focused formatter passed with cleanup 0 and dirty-source metadata. Protected
producer equality, 17 relative documentation targets, nine ADR documentation
checks and diff whitespace checks passed. No visual design changed.
Evidence is under
`/tmp/asic-completion-evidence/full-send-20261105/run42001555133-attempt1/`,
including the job logs, `additional-failures-assessment.json`, both focused
receipts and `stopped-evidence-source-comparison.json`. The control summary
`stopped-evidence-control-results.json` has SHA256
`0c64c38cda37f86ecf4f77180ab00af2a0fbd330b2e332c5fe7248ad0455c109`.
No unchanged hosted retry, source push, host operation or issue closure was
performed while preparing this correction. The count remains 19/28.

Independent MASTER source review approved exact commit
`b5f22d22909e06c5a1226ad1a449dbf65a34839f` without findings. Receipt SHA256:
`2c6aecc2a48d5705d9cc5159c726a19f2c63c94ce77889e7f0e440de44a25d13`.
The review covers that five-path setup correction and preserves the earlier
application/producer reviews. It does not resolve the other runtime/cleanup
delays or approve a later lockfile change.

## November 5 security correction

The failed audit reported four advisories in `symfony/http-foundation`, one in
`symfony/http-kernel` and one in `symfony/routing`, all locked at 8.1.8. Retained
upstream advisory records identify 8.1.11 as the patched version in the existing
8.1 line. The correction updates only those three package records. All other
packages, root lock metadata and `composer.json` remain unchanged, including
Laravel 13.35.0, Livewire 4.4.8, PHP 8.5.12 and Composer 2.10.3.

Resolution ran in the pinned project test image with no scripts, plugins or
installation during solving. The disposable updater had no database network
or credentials. Composer validation passed with the existing warnings about
intentional exact root constraints. Canonical verification then ran:

```sh
./scripts/testing/run.sh security
./scripts/testing/run.sh application
```

The audit returned no advisories or abandoned packages, exit 0 and cleanup 0,
in 72s. The complete unit/feature application suite passed 691 tests and 7,665
assertions without failures, errors or skips, exit 0 and cleanup 0, in 128s.
It includes existing HTTP routing and trusted-proxy controls. Both receipts
retain `source_dirty:true` at parent `b5f22d2`, with only `composer.lock` changed
at execution. They are focused candidate evidence, not clean-commit or complete
hosted acceptance. No unchanged rerun was used to manufacture clean evidence.

Candidate lock SHA256 is
`4a59b9cb2bcffe182ee59c76e952c8cd21fc24a0384ab9944b7419b35d3656e4`.
Original lock SHA256 is
`062dd2bff79f21b375122075b1baf53c689759378be408448e15ef9eb3ffe9cc`.
The package comparison, advisory records, original failure, exact dirty diff,
canonical logs, JUnit and cleanup receipts are retained under
`/tmp/asic-completion-evidence/full-send-20261105/symfony-security-update/`.

This is a new protected producer because `composer.lock` participates in all
three workflow trust comparisons. Independent review approved `bdf5064`, and
the [separate admission record](acceptance/producer-admission-2026-11.md#november-5-security-patch-admission)
now records PR #160's normal merge under the exact one-time metadata exception.
The source correction changed no trust, workflow, deadline, coverage or cleanup
byte. The later approval PR added only the producer SHA. The security
patch does not establish a cause or resolution for the nine budget failures.

## Repository-contract Unicode scan

Repository-contract 7 passed all 57 tests in 147.353s but missed its shared
verification deadline. Its wrapper captures the regression subprocess output
before writing it to the job log, so adjacent hosted `test-start` timestamps
do not measure individual test durations. A new local profile therefore ran
only two existing cases from that shard in the pinned `Dockerfile.ci` image,
Python 3.12.3, with no network, a disposable non-root container and owned cleanup.
It did not repeat the whole shard or full acceptance.

The schema-type and timeout-print-state cases passed before and after. The
original profile recorded 890,849 Python `ord()` calls. Most came from the
character-by-character surrogate scan in `reject_non_scalar_unicode`.
Copying fixture trees took 0.056s and reading compiled bytecode took 0.015s;
these observations do not support a copying or recompilation correction.

The one-line source change uses `re.search(r"[\ud800-\udfff]", value)` for the
same invalid code-point range. It keeps recursive traversal, fresh JSON parsing,
error messages, hashes, fixture bodies and every existing assertion. The same
two profiled cases then made 571 `ord()` calls. Their single whole-corpus
validation call took 8.216s before and 5.856s after under profiling. These are
instrumented local observations with uncontrolled cache and shared-resource
conditions, not hosted margin or a prediction for all 57 tests. Repeated dynamic
validator imports also share profiler source labels, so individual recursive
function rows are not used as aggregate timing evidence.

The existing lone-surrogate regression now checks all 2,048 surrogate code
points in nested values, the exact member-name error path, empty/NUL strings,
adjacent valid boundaries, supplementary-plane characters and a decoded valid
surrogate pair. Its original corrupted-fixture assertion is preserved. That
regression and the existing lossy-decimal rejection case passed, and the
canonical fixture-validator CLI accepted all 19 fixtures. No test method was
added or removed, so repository shard assignment remains unchanged. Both
disposable profile invocations returned exit 0 and cleanup 0; the baseline was
clean at `bdf5064`, while the candidate had the two source files modified.
These external diagnostic receipts are not canonical CI-shard acceptance.

Evidence is under
`/tmp/asic-completion-evidence/full-send-20261105/repository7-focused-profile/`
and `repository7-unicode-after-profile/` beside it. The protected producer remains
byte-identical to approved `bdf5064`. Independent MASTER review approved the
one-line validator change and added assertions at exact `afb41e4`, receipt SHA256
`2fbf5c97b7dfb5e712691b419c44a3b8ea917913abb30bea3b073b4242fb5d53`.
The current reconciliation changes only inherited trust metadata and documents;
the focused evidence remains at its original source revisions and cleanliness.

The remaining database review found explicit migration replay or schema
operations in the ten inspected classes, including scheduler, lease,
authentication, discovery, identity, profile and telemetry tests. No blanket
reuse-fixture change was applied to those mixed classes. Container cleanup
already skips fallback removal when the canonical receipt proves cleanup;
removing required tag/resource absence checks would weaken acceptance.
Build/startup and image-removal delays remain unresolved. This local source
change supplies neither a common host cause nor a recovery claim.
