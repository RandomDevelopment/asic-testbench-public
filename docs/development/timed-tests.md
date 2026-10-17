# Continuous timed profiles

New defaults use profile schema 2 and `timing-1.0`. Existing schema-1 documents retain their original bytes and validator; they remain readable and editable as schema 1. They are rejected before workflow admission and lease acquisition until an administrator publishes an expanded schema-2 policy. No historical version is upgraded implicitly.

The frozen `test_policy` defines startup gates, a 60-second stabilization period, a 300-second startup deadline, 30-second sampling, a maximum 45-second evidence gap, 1800 continuous test seconds, continuity handling, component/performance thresholds and terminal-fault codes. The committed values are synthetic development policy, not calibrated hardware acceptance criteria. Administrators may publish different supported values as a new version. Startup is bounded by the verified resume time. Reaching the startup deadline without stabilization freezes BLOCKED, preserving evidence without inventing a hardware failure. Startup requires verified exact-target resume, `mining=true`, `paused=false`, complete evidence and positive hashrate/power above the policy thresholds.

`TimedTests::record` is an internal application evidence-writer contract. It records the source reference/hash, gate inputs, source time, verified-resume status, exact policy/profile version and resulting interval in an immutable `test_timing_events` document. It requires current workflow ownership and fences. Queue callers also supply their action claim; timing append atomically verifies the still-running token, deadline and absence of cancellation under the shared locks. A cancelled worker can retain raw history but cannot append eligible interval state. It has no browser input endpoint. The telemetry owner supplies saved measurements; callers must retain the referenced source artifact. Schema-1 policies and stale workflow versions fail closed.

The first qualifying observation starts stabilization. The observation that proves stabilization starts the timed interval. Only consecutive qualifying observations within the frozen maximum gap credit time. A pause, incomplete startup evidence or gap resets stabilization. Breaking an already-started interval either resets it or contaminates it according to the policy. Restart reloads saved state and cannot credit an unobserved interval. Duplicate canonically equal inputs are idempotent; changed inputs or backwards time fail. Completing the duration reaches evaluation and never declares PASS.

Deadline reads carrying `sample_at_ms` evaluate startup/continuity when no new observation arrives. They credit no healthy time and preserve immutable watchdog evidence. An expired or cancelled deadline action is replaced with a fresh immediate read during reconciliation. The startup deadline remains unset until the stage-bound resume is verified. Exact-target mutations are rejected during stabilization, testing and evaluation, including plans made before the interval. Finalizing still allows the independent safety pause. Only the resume manifest bound to the version that entered `resuming` authorizes stabilization. Matching legacy create retries return their existing run before rejecting new legacy admissions.

A bounded scheduler `read` action carrying the timing event's `artifact_id` consumes only the latest event bound to its workflow/profile, recorded at or before the current version. The scheduler reconciles saved completion/contamination through each timed stage after a restart without requiring a new observation. Older superseded events cannot advance the workflow. It advances resuming, stabilizing and testing through existing workflow transitions. Contamination freezes CONTAMINATED with final safety pending. The workflow view shows saved elapsed, required and remaining time, plus the interruption count; a browser poll does not extend the interval.

Run the controlled-time and database contracts:

```sh
./scripts/testing/run.sh unit --filter TestTimingTest
./scripts/testing/run.sh database --filter 'TimedTestTest|ProfileTest'
./scripts/testing/run.sh test
./scripts/testing/run.sh browser
./scripts/testing/run.sh format
./scripts/testing/run.sh analyse
./scripts/ci/run.sh full
```

Tests advance clocks through startup delay, completion, interruption, restart and contamination. No job sleeps through a test. #26 supplies cadence and source artifacts, #28 extracts components, and #27 evaluates saved evidence. #29 must independently pause every terminal outcome and preserve the frozen result.

The frozen thresholds include chip-deficit tolerance and minimum required fan count. Accepted-share progression is an explicit policy criterion. The maximum startup capture count plus the timed interval must fit within the supported 512-sample evaluation batch before workflow admission. These are schema-2 initial-contract fields; legacy schema-1 bytes remain unchanged.

Startup hashrate/power minimums gate stabilization. Once timing starts, affirmative mining, unpaused state, positive hashrate/power and valid evidence preserve continuity. Non-terminal hardware or performance faults remain saved for evaluation rather than being relabelled as missing evidence. Separate frozen minimum-average and minimum-final hashrate thresholds grade the completed interval.

Timing appends reject running or unknown exact-target attempts under the shared registry lock. This fences direct mutation calls as well as scheduler calls. The startup origin uses the hash-verified postflight runtime observation's millisecond timestamp, preserving readback precision even when the attempt's SQL timestamp is second-granular. Required temperature sensor coverage per board is part of the frozen profile.

A repeated source instant is idempotent only when the complete frozen facts and source reference/hash match every retained observation at that instant. Different measurements or source evidence fail as conflicting_timing_evidence even when the caller supplies a new idempotency key. Watchdog checks remain separately identified clock events.

After the stage's resume is verified, further target mutations are rejected even before the first healthy sample. Configuration belongs to the preceding stage. Reset watchdogs retain an ordering watermark; delayed observations before that watermark cannot restart stabilization.

Intake offers only supported timing profiles and explains when an administrator must publish one. Future source timestamps fail without appending or advancing timing. A nonterminal pause before stabilization completes, under either continuity policy, or a reset-policy pause during testing invalidates earlier resume proof; only a newly authorized exact-target resume with readback later than that pause can restart stabilization. While pause recovery is waiting, only that resume is permitted. Configuration changes remain fenced, and the new stabilization period credits no earlier interval time.

Existing schema-1 runs in timed stages finalize as BLOCKED/internal_error with independent safety pending and their original profile evidence. Reconciliation reacquires available exact-target ownership after lease expiry before the fenced transition. It never substitutes a new profile or credits timing. Identity/ownership conflicts still require reviewed recovery before finalization; #29 must consume this terminal path.

Once an outcome is frozen, exact-target planning/execution permits only the independent safety pause. Resume, configuration and firmware writes cannot alter a unit during finalizing/reporting/printing/stopped verification. Cached historical results remain readable and never authorize redispatch.

A paused startup or reset awaiting a newly verified resume schedules a bounded read watchdog even without a startup or continuity deadline. Its ordinary scheduler claim reacquires and renews fenced ownership after lease expiry without resuming the target. Conflicted legacy ownership remains for reviewed recovery; the scheduler reports that failure and continues reconciling unrelated runs.

Controlled-clock database fixtures use exact milliseconds to match stored action deadlines. Legacy recovery fixtures insert a pre-upgrade run with its initial frozen profile and independent lease claim; they do not rewrite the binding of an existing run or disable immutability guards.

Backwards or watermark-conflicting writer inputs return conflicting_timing_evidence without appending a timing event.

Startup timeout must exceed one sampling cadence plus the cadence-rounded stabilization period, allowing the first healthy observation to arrive after verified resume. With 61-second stabilization and 60-second sampling, the timeout must exceed 180 seconds. Further collection delays and unhealthy observations can still exhaust that window. Continuity compares saved source timestamps; ingestion latency does not itself break an interval. Source references require string reference/hash fields before format validation. Future, conflicting and watermark-stale source timestamps remain rejected. Source freshness and parser completeness remain separate evidence checks.

The browser navigation check runs desktop and narrow layouts as separate bounded cases. The identity-lock probe freezes the application clock while its subprocess verifies the real database lock, so host scheduling does not consume the mutation deadline. Shell lifecycle mock subprocesses have a 30-second test deadline; production payload, cleanup and job limits are unchanged.

A contaminate-policy pause after the timed interval starts remains terminal contamination. Recovery cannot resume or restart that interval. Controlled-clock regression cases cover both policies with a pause before the first healthy observation and during stabilization, reject external unpause as resume proof, and require a new exact-target resume/readback followed by a complete new stabilization period.
