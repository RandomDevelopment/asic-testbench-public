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
