# Main CI budget investigation

The completion run began with 55 open issues and a target of 28 on main
`dc9f6cba4bc120e7d67e89ba755cee51978de199`. This investigation uses complete
GitHub job metadata and timestamped console logs. It does not infer success
from PHPUnit output or a verified receipt when the job itself failed.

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
