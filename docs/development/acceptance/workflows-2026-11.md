# Workflow, evaluation and terminal safety completion ledger

Inspected current-main baseline `dc9f6cba4bc120e7d67e89ba755cee51978de199`. All eight selected issue bodies were read completely, and each had zero issue comments. Complete PR metadata/discussion/review records are retained in `/tmp/asic-workflow-evidence/`. The later independent closure review accepted all eight bounded implementations on unchanged main using complete same-tree PR #151 acceptance. The [completion ledger](../completion-ledger.md) links the issue evidence. Current-main CI budget failures remain unresolved.

## Historical acceptance

| Issue | Implementation PR | Final PR head | Actual successful run, attempt 1 | Job evidence |
|---|---|---|---|---|
| #23 | #95 | `ed69d2679553195b46c7899cfa4b386db47951b9` | None at this head. Run 38313640389 failed. Later full-stack acceptance is required. | Historical failure remains retained. |
| #24 | #96 | `b58d634a88c17b67250690fef555e8a73935a5b9` | https://github.com/RandomDevelopment/asic-testbench/actions/runs/38484637711 | All 23 jobs succeeded, gate 115613559832. |
| #25 | #101 | `b92b42bc0c47379c9386aa9621ab3a98a2a167e5` | https://github.com/RandomDevelopment/asic-testbench/actions/runs/39025075428 | All 25 jobs succeeded, gate 117389583178. |
| #26 | #102 | `d786b8635691b357904888ce3f85e6a81d3c924d` | https://github.com/RandomDevelopment/asic-testbench/actions/runs/39056644222 | All 25 jobs succeeded, gate 117491796868. |
| #27 | #104 | `6a844aa2c26d3fde7b3280a8e481c5132c536c87` | https://github.com/RandomDevelopment/asic-testbench/actions/runs/39522380885 | All 48 jobs succeeded, verifier 118983294278 and gate 118983485911. |
| #28 | #103 | `16f67060bd87ed0148e8862b0291375aba0f21ab` | https://github.com/RandomDevelopment/asic-testbench/actions/runs/39515847093 | All 48 jobs succeeded, verifier 118960962373 and gate 118961178578. |
| #29 | #112 | `fe399a437be51d5f571c9a853e9bf7cc64235ba6` | https://github.com/RandomDevelopment/asic-testbench/actions/runs/39527844938 | All 48 jobs succeeded, verifier 118999097966 and gate 118999292564. |
| #36 | #98 | `c9c1c438c7dc6fea202e51a4284bd2b543631797` | https://github.com/RandomDevelopment/asic-testbench/actions/runs/38511090908 | All 23 jobs succeeded, gate 115686065055. |

GitHub Actions run listings and exact attempt job lists were fetched now, independently of stale PR descriptions that still said acceptance was pending. Later cancelled or metadata-skipped duplicate runs do not replace these complete runs, and current-main failures are separate evidence. This workflow investigation triggered no hosted runs.

## Criterion mapping

Test names below are existing canonical tests unless explicitly identified as new. Database tests use disposable MariaDB, and unit timing tests use controlled clocks.

### #23, persisted workflow state

| Acceptance criterion | Current implementation and proof |
|---|---|
| Versioned states for every listed stage | `WorkflowState::VERSION` and `TRANSITIONS`, `Workflows`, `WorkflowStateTest::test_every_state_pair_has_an_explicit_rule`. The registry models unsupported downstream stages without pretending they executed. |
| PASS/FAIL/BLOCKED/ABORTED/CONTAMINATED and independent safety attention | `WorkflowState`, `Workflows::transition`, `WorkflowStateTest::test_terminal_paths_require_an_explicit_result_and_verified_safety`, `test_pass_is_only_available_after_evaluation`. |
| Persist actor/job, reason, timestamps, frozen profile/target/evidence/idempotency | `workflow_runs`, append-only `workflow_events`, `WorkflowTest::test_creation_freezes_profile_identity_and_paired_leases_and_is_idempotent`, `test_historical_run_context_cannot_be_changed`. |
| Reject and audit unsafe transitions | `WorkflowTest::test_invalid_stage_and_unverified_completion_are_audited_without_advancing`, `test_stale_leases_and_unknown_versions_block_and_audit_progress`, `test_rejected_transition_key_cannot_be_reused_with_a_changed_request`. |
| Timeline/current state | Authenticated `WorkflowIndex`; `WorkflowTest::test_incomplete_workflows_remain_selectable_after_fifty_newer_completed_runs`, safety attention rendering and timeline assertions. |
| Exhaustive transitions and terminal paths | Unit all-state-pair coverage, `WorkflowTest`, `TerminalSafetyTest::test_every_terminal_path_dispatches_and_verifies_an_independent_pause`. |

No feature gap was reproduced in the state machine. PR #95's failed final-head run is not acceptance; use later complete integrated evidence and the final integration run. That reconciliation is recorded in the linked closure comment.

### #24, bounded scheduler and recovery

| Acceptance criterion | Current implementation and proof |
|---|---|
| Bounded typed jobs per operation | `WorkflowAction`, `ExecuteWorkflowAction`, `WorkflowExecutor`; `WorkflowActionTest::test_operations_are_typed_and_each_attempt_is_bounded`. Unsupported handlers fail with no-effect classification. |
| Keys/attempts/deadlines/retry/cancellation/artifacts | `WorkflowScheduler`, immutable result/rejection/cancellation/expiration tables; ten-second attempts and original 120-second windows; `test_retryable_reads_retain_attempt_evidence_and_mutations_fail_closed`, `test_expiry_after_a_retry_preserves_separate_timeout_evidence`. |
| Reconcile due/interrupted work | `reconcile`/`enqueue`, `test_reconciliation_rebuilds_lost_queue_work_and_duplicate_delivery_has_one_effect`, `test_dead_reservation_is_rebuilt_before_the_action_window_expires`. |
| Reject duplicates and stale workers | Attempt token, expected generation, version and fences; `test_a_worker_replaced_after_its_deadline_cannot_commit_its_old_result`, `test_a_version_stale_stateless_result_cannot_record_success`, ExactTargetTest concurrent/current-action binding cases. |
| Preserve partial success and unknown writes | Exact-target durable proof, `test_expired_read_attempt_can_retry_but_expired_write_is_unknown`, `test_an_unproven_cancelled_mutation_retains_uncertainty`, committed verification recovery tests. |
| Retry/queue-loss/restart/duplicate/timeout/cancellation tests | `WorkflowSchedulerTest`, `ExactTargetTest` pre-claim and post-invocation tests. Pending cancellation clears token before dispatch; invoked uncertainty retains its effect and blocks writes. |

No new scheduler defect reproduced. Configuration/firmware/report/print support remains bounded to separately implemented typed owners, as documented in workflow-jobs.md. No sleep or external operation was added.

### #25, timing profiles

| Acceptance criterion | Current implementation and proof |
|---|---|
| Versioned startup, cadence, duration, continuity, thresholds and faults | `TestTiming::defaults`, `Profiles::validate`, immutable profile versions, `TimedTests`; timing policy `timing-1.0`. |
| Default continuous 30 minutes | Defaults require 1800 seconds; `TestTimingTest::test_startup_delay_and_thirty_minutes_are_proven_without_sleeping`; full 63-sample database interval regression. |
| Start only after resume and stabilization | `TimedTests::resumeProof`, `TimedTestTest::test_hashing_without_verified_resume_never_starts_and_inputs_are_frozen`, `test_verified_resume_prevents_pre_stabilization_mutations`. |
| Reset/contaminate per frozen policy | `TestTiming::observe/watchdog`, pause/gap/reset tests, `TimedTestTest::test_paused_reset_requires_new_stage_bound_resume_and_restabilization`. |
| Elapsed/required/interrupted/remaining in UI | Existing WorkflowIndex timing display and timed-run rendering assertions. |
| Preserve profile/evaluation inputs | Immutable timing documents/profile references and frozen evaluation input refs; `test_restart_and_profile_edit_preserve_saved_interval_and_scheduler_transitions`, `test_raw_sql_cannot_rewrite_interval_evidence`. |
| Controlled startup/interruption/restart/contamination/completion | `TestTimingTest`, `TimedTestTest`, `EvaluationTest::test_controlled_complete_interval_freezes_pass_with_reproducible_inputs_and_safety_pending`. |

No timing-policy defect reproduced. The default long integration proof is preserved without reducing duration, sample count or assertions.

### #26, telemetry

| Acceptance criterion | Current implementation and proof |
|---|---|
| Normalized measurements and raw messages | `TelemetrySample`, `Telemetry`, versioned scalar/group/value states and immutable raw artifacts. |
| Bounded profile-cadence samples | `Telemetry::scheduleNext`, `WorkflowScheduler`, `TelemetryTest::test_cadence_restart_and_raw_provenance_use_bounded_jobs`. |
| Source/collection timestamps, units, nullable states, versions and refs | `Telemetry::store/interpret/documentFromRows`; `test_historical_metadata_must_match_the_retained_capture`, `test_binary_boundary_payload_and_versioned_interpretations_are_retained`. |
| false/zero distinct from missing | `TelemetrySampleTest::test_false_zero_and_missing_keep_their_value_states_and_paths`; malformed/partial payload tests. |
| Retention/aggregation guidance | docs/development/telemetry.md retains raw bytes and immutable interpretations; later reparse appends without rewriting frozen evidence. |
| Recent measurements/completeness UI | WorkflowIndex sample summaries, raw download links, `TelemetryTest` and ComponentTest rendering assertions. |
| Gaps/duplicates/backward/partial/malformed replay | `test_gap_after_stabilization_contaminates_without_counting_unobserved_time`, `test_out_of_order_conflicting_partial_and_malformed_samples_retain_raw_evidence`, duplicate recovery/cancellation tests. |

No telemetry defect reproduced. Unsupported or conflicting configuration remains incomplete; source provenance cannot be replaced by current runtime state.

### #27, deterministic evaluation

| Acceptance criterion | Current implementation and proof |
|---|---|
| Fans/boards/chains/temperature/no-start/interruption/performance | `TestEvaluator::evaluate`, `TestEvaluatorTest` covers each fault and thresholds, topology and applicability. |
| Parser facts separate from policy, pinned versions | `ComponentEvidence` extracts facts; evaluator 1.3 pins component parser 1.5; immutable `test_evaluations` saves policy/profile/parser/evaluator inputs. |
| Explicit fault code/severity/component/source/terminal status | `TestEvaluator::fault`, tests for observed/expected values and raw source paths. |
| Immediate proven terminal fault | `EvaluationTest::test_proven_terminal_fault_finalizes_immediately_and_links_saved_components`, unit terminal-fan/sensor cases. |
| FAIL versus BLOCKED versus CONTAMINATED | Ordered outcome rules, identity/configuration fail-closed, `test_changed_fresh_configuration_blocks_and_does_not_invent_a_hardware_fault`, `test_contamination_freezes_all_saved_interval_evidence`. |
| Success/failure/incomplete/contradictory/boundaries | Full `TestEvaluatorTest`, `EvaluationTest`, including current-startup capture ambiguity and unsupported states. |

New demonstrated efficiency gap: `Evaluations::inputs` made 40 database queries for four saved sample/component pairs, ten per pair. A new focused query regression failed before correction. The implementation now batches dependencies and validates through existing `documentFromRows` methods, preserves reference order, caches each immutable profile per call and rejects changed hashes. Documentation updated in evaluation.md. This has no grading-policy change. Acceptance of the change requires the final integration head and complete hosted run.

### #28, component evidence

| Acceptance criterion | Current implementation and proof |
|---|---|
| Versioned board/chain/chip/fan/sensor/message schemas | `ComponentEvidence` version/parser constants and fact/group documents. |
| Initial ASIC.rs and approved payload parsers | Typed synthetic/raw-capture shapes and golden replay fixtures; `test_existing_pinned_corpus_has_the_same_component_values`. This does not establish source-backed hardware compatibility. |
| Raw hashes/versions/paths/times/warnings | `Components::extract/documentFromRows`, immutable component rows; ComponentTest source binding and import rejection tests. |
| Separate identify lights | `ComponentEvidence` location section; `test_malformed_unsupported_absent_and_stale_are_distinct_and_lights_are_separate`. |
| false/zero and absent/unsupported/malformed/stale | Unit field-state and alias/collection/topology regressions. |
| Component views and fault/report links | WorkflowIndex component view, source download routes, `test_component_facts_link_to_immutable_raw_and_render_without_policy`; reports consume frozen refs. |
| Golden healthy/deadboard/chain/chip/fan/overheat/paused/malformed | `ComponentEvidenceTest::test_golden_cases_extract_facts_without_deciding_policy` and full version/identity suite. |

Measured current-main CI budget gap: run 41453182823 job 125303334049 executed the 12-case invalid-committed-evidence dataset in 72.104 seconds. Setup consumed 40.798 seconds, test bodies consumed 31.306 seconds. `migrate:fresh` ran for each case. ComponentTest now uses existing `ReusesDatabaseSchema`; all cases/assertions remain and intentional trigger/check changes already restore through finally. EvaluationTest uses the same established helper. Migration tests are unchanged. No protected producer input is modified by this test-only change.

### #29, terminal safety

| Acceptance criterion | Current implementation and proof |
|---|---|
| Tests-first terminal/ack failures | Historical stopped-evidence tests-first 1b613cf failed because implementation was absent; database test-first commit `e2cd3ef`. Later database unavailability was explicitly reported, never relabeled as a failing behavior test. |
| Every terminal path requests pause | `Workflows::transition` afterCommit request plus reconciliation; `TerminalSafetyTest::test_every_terminal_path_dispatches_and_verifies_an_independent_pause` covers PASS/FAIL/BLOCKED/ABORTED/CONTAMINATED/timeout/internal_error. No leave-running bypass exists. |
| Immediate manifest/auth/fence revalidation | `ExactTargets` and `TerminalSafety::guardRead` before/after readback and under completion lock; substitution, revoked authorization, firmware-change and expired-lease tests. |
| Request/response/retries/times/fresh declared evidence | `terminal_safety_requests/events`, three retained source artifacts, StoppedEvidenceArtifactsTest. |
| Ack alone insufficient | `test_acknowledgement_without_stopping_requires_attention_and_never_replays_the_mutation`, nonzero-power and missing-capability evidence tests. |
| Safe retries/idempotency/fencing | Three write attempts/120-second request, known-no-effect retry only, read-only recovery after verified effect; all bounded recovery/stale-token tests. |
| Report/render/print/status failure independence | Separate VerifyTerminalSafety job/request, `test_failed_report_and_printer_actions_do_not_gate_safety_dispatch`, scheduler unknown-print regression. |
| Display/report verified state without altering result | WorkflowIndex and report safety snapshots; frozen outcome/time assertions across TerminalSafetyTest. |
| Replay success/ack/unreachable/identity/expiry/retry/duplicate/restart | TerminalSafetyTest and StoppedEvidenceArtifactsTest cover these. |
| Focused/full/recovery/format/static/redaction verification | Historical exact-head run 39527844938 passed all 48 jobs, including 45 task receipts, matching inventories and cleanup; the complete PR #151 run supplies later same-tree acceptance. |
| State machine/escalation/hardware authorization docs | docs/development/terminal-safety.md, workflows.md and workflow-jobs.md. |

No terminal-safety defect reproduced. Historical PR #112 inline findings were checked against current source: retries after persisted no-effect failures, read-only final-attempt recovery, current firmware completion guard, pre-plan budget restoration, nonempty declared fan measurements and operator lease renewal are all present with regression coverage. Physical stopping remains unverified and outside the issue's authorized scope.

### #36, exact targets

| Acceptance criterion | Current implementation and proof |
|---|---|
| Target match/mismatch tests first | Historical f8ed6d8 missing-class/unsupported-contract failures; PR #98 further cancellation/recovery tests-first commits and retained failing probes. |
| Integrity-protected versioned full manifest | TargetManifest validates exact IDs/identity/location/action/destination/auth/fences/expiry/key; HMAC with purpose separation; payload encrypted and separately hashed. |
| Only persisted reviewed identity and authorized action | `ExactTargets::plan`, currentLinks/current observation and workflow guards, separate replay-mutation capability. |
| Immediate read-only preflight compares required fields | Contract 1.1 targeted reads, `TargetManifest::assertMatches`, guard again before adapter mutation. |
| Reject mismatch/ambiguity/expiry/stale/changed/unsupported/unauthorized/reused | ExactTargetTest covers all, including adapter-boundary and final-commit races. |
| Typed fake pools/settings/resume/pause | TargetManifest action registry and ReplayMutations; false settings and complete pool-list replacement; no arbitrary commands. |
| Persist immutable manifests/readbacks/attempts/actor/job/artifact refs | target_manifests/attempts/evidence/read_artifacts and effect receipts, tested immutable and bound to scheduler token. |
| Match/DHCP/controller/lease/duplicate/ack/postflight replay | ExactTargetTest explicit dedicated methods, concurrent execution test, before-claim cancellation and post-invocation uncertainty. |
| Focused/full/concurrent/format/static/redaction | Historical exact-head run 38511090908 all 23 jobs passed; later full-stack accepted changes and current unit checks apply. |
| Registry/identity/auth/downstream firmware docs | docs/development/exact-targets.md, typed agent and firmware-driver docs. |

No exact-target defect reproduced. Main includes all requested cancellation and current-action binding cases. Do not infer hardware compatibility from synthetic writes.

## Local verification

- Canonical unit filter `TestTimingTest|TestEvaluatorTest|ComponentEvidenceTest|StoppedEvidenceTest|TargetManifestTest|WorkflowStateTest|WorkflowActionTest` passed 127 tests/2929 assertions in 11.154 seconds. Outer duration 65 seconds, exit 0, cleanup 0. Artifact directory `artifacts/testing/test-asic-testben-local-1-unit-1of1-0436212522b8`. Metadata revision `dc9f6cba4bc120e7d67e89ba755cee51978de199`, `source_dirty: true` because the working tree contained concurrent changes. This is working-tree proof, not clean exact-commit acceptance.
- Before the batching fix, combined database command for new saved-input regression and authentication mismatch regression failed the two intended assertions. Inputs used 40 queries instead of 8; recovery omitted its mismatch message. Outer duration 76 seconds, exit 1, cleanup 0. Artifact directory `artifacts/testing/test-asic-testben-local-1-database-1of1-6aa1f266a307`, revision `dc9f6cba4bc120e7d67e89ba755cee51978de199`, `source_dirty: true`.
- The combined passing command selected the saved-input regression, authentication mismatch regression, all 12 Component invalid-committed-evidence datasets and the unchanged 63-sample complete interval. It passed 15 tests/344 assertions in 116.879 seconds, outer duration 187 seconds, exit 0 and cleanup 0. Artifact directory `artifacts/testing/test-asic-testben-local-1-database-1of1-d5c59cfa3b05`, revision `0736865b20882319de9e731be664443acd222657`, `source_dirty: true`. Temporary phase timing statements were removed after measurement; they did not change assertions or application behavior.
- The Component dataset took 31.364 seconds locally. Its earlier hosted 72.104-second result is a different environment, so this is not a controlled speedup claim. The exact hosted setup breakdown establishes 40.798 seconds in repeated migrations and 31.306 seconds in assertions.
- The complete interval still took 77.518 seconds locally. Measured phase times were 69.988 seconds for the 63-sample loop, 1.890 seconds final evaluation, 1.476 seconds rendering, 0.459 seconds saved-input reconstruction and 0.071 seconds deterministic reproduction. Batching fixes the proven query waste but does not remove the dominant cumulative sampling cost. No test duration/sample/assertion coverage was reduced.
- Direct historical gate logs independently report 21 verified task shards and cleanup for #96/#98, 23 for #101/#102 and 45 for #103/#104/#112. Newer helper logs record payload exit 0 and cleanup exit 0. Files are retained under `/tmp/asic-workflow-evidence/gate-<job>.log`.
- `git diff --check` passed. Complete final-head quality/static analysis, hosted acceptance and integration review remain required.
- The workflow investigation did not trigger hosted runs, mutate issues, operate miners or administer hosts.

## Scope and closure recommendation

All eight bounded replay implementations are present. Proposed new batching and schema-reuse changes must pass review and final-head CI before being called merged. #23's original failed run must remain recorded, with later complete integrated evidence cited instead of claiming PR #95 passed. Current-main failures prevent declaring current CI healthy. They do not invalidate the complete historical acceptance of these unchanged feature scopes. The new efficiency corrections still need producer approval, integration acceptance and merge; none supplied closure evidence.

The existing evaluator deliberately blocks nonempty configured profiles or changed firmware until an approved configuration-stage binding exists. Exact-target replay settings and firmware operations alone do not prove the profile was applied. This limit is documented and was not widened into live operations or silent PASS.

## Changed files and exact commands

Workflow and evaluation changes:

- `app/Application/Evaluations.php`, bulk loading for saved evaluation reproduction through existing validators.
- `tests/Database/EvaluationTest.php`, focused query-count/result/hash regression and existing schema-reuse helper.
- `tests/Database/ComponentTest.php`, existing schema-reuse helper only.
- `docs/development/evaluation.md`, reproduction behavior and bulk-loading description.

Exact canonical commands executed:

```sh
./scripts/testing/run.sh unit --filter 'TestTimingTest|TestEvaluatorTest|ComponentEvidenceTest|StoppedEvidenceTest|TargetManifestTest|WorkflowStateTest|WorkflowActionTest'
./scripts/testing/run.sh database --filter 'test_saved_evaluation_inputs_load_dependencies_once_and_preserve_references|test_recovery_explains_password_confirmation_mismatch'
./scripts/testing/run.sh database --filter 'test_saved_evaluation_inputs_load_dependencies_once_and_preserve_references|test_recovery_explains_password_confirmation_mismatch|test_invalid_committed_evidence_does_not_abort_other_workflow_recovery|test_controlled_complete_interval_freezes_pass_with_reproducible_inputs_and_safety_pending'
git diff --check
```

The second command is the intentional failing-before-fix result. The third is the passing-after-fix checkpoint. Both retain real task exit and cleanup metadata, separate JUnit and command logs. No temporary diagnostic code remains in EvaluationTest. These application changes do not alter migrations, producers, deadlines, dependencies, test configuration, visuals or hardware code. The separate producer corrections are recorded in the [CI map](ci-2026-11.md).

The separate producer correction isolates the unchanged complete-interval proof in its own database shard. It preserves the cumulative sampling loop and all 30 database shards. Full final-head acceptance and source review remain pending.
