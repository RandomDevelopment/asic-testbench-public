# Persisted test workflows

Issue #23 adds `workflow-1.0` runs and append-only, database-ordered events. Laravel owns the state machine. Losing queue rows does not erase the current stage, version, target snapshot, profile reference, result, or timeline.

`Workflows::create` requires workflow approval, reviewed identity, an assigned slot, a valid immutable profile version, and an idempotency UUID. It freezes the current identity, chassis, controller, assignment event, observation, location, and source firmware references. The optional `assignment_event_id` in the immutable target snapshot binds new attempts to their exact placement. Older snapshots without that field can match only legacy slots with no association events. It atomically acquires both existing fencing leases. An incomplete workflow occupying the miner or slot blocks another start, including after its leases expire. Reusing a creation key with a changed actor or target fails.

`Workflows::advance` is a trusted application-job API, never a Livewire action. It accepts an expected run version, destination stage, allowlisted reason, idempotency UUID, bounded content-hashed evidence references, outcome when finalizing, and job UUID. A duplicate accepted request does nothing. Changed requests, stale versions, incompatible workflow versions, invalid transitions, and invalid fencing are rejected with retained events. Database effects use the existing paired lease guard and roll back if either lease expires. Lease renewal and restart reconciliation belong to issue #24.

Advancing to `verifying_stopped` or `complete` also requires the active independent safety attempt token and its matching immutable verified event. Generic scheduler results and arbitrary evidence hashes cannot mark a run stopped or leave its safety request pending after completion. Completion fixtures use the safety service rather than manufacture stage evidence.

The states cover intake, identity review, readiness, firmware planning/transition, configuration, resume, stabilization, testing, evaluation, finalization, reporting, printing, final pause, stopped verification, safety attention, and completion. Missing implementations block execution rather than imply success. Timing, telemetry, and evaluation have their own versioned evidence contracts. [Independent terminal safety](terminal-safety.md) now requests and verifies a typed replay pause for every frozen outcome. Report rendering, printing, live agents, and physical hardware operations remain separate work.

Finalization freezes PASS, FAIL, BLOCKED, ABORTED, or CONTAMINATED. PASS can finalize only after evaluation. Non-abort finalization requires evidence. Timeout and internal-error reasons can finalize BLOCKED with evidence. The frozen result is independent of safety state. Completion requires fresh hashed stop evidence and `verified_stopped`; unresolved stopping is `attention_required`. Reporting and printing cannot gate the independent safety job. Known ownership failure can record safety attention directly from finalization, reporting, or printing without pretending a pause occurred. Leave-running completion is unavailable.

Database triggers retain runs, freeze their context and any result, preserve a bound target manifest, prevent changes after completion, and reject updates/deletes of events. The target snapshot is a historical reference, separate from the signed exact-target authorization manifest. The authenticated Workflows page shows state, timeline, scheduled actions, and independent safety evidence. Operators can abort with a loaded version token, cancel a selected workflow action, or request a reviewed safety retry with a reason. The bench links to each workflow and displays its safety state separately. An unknown mutation outcome blocks a new write; a stale workflow view must reload.

Tests were committed before implementation in `7bb12a8`. The supplemental PHP 8.4 unit command failed with exit 2 because the state class was absent. Canonical PHP 8.5/MariaDB/browser evidence is recorded on the PR. Run:

```sh
./scripts/testing/run.sh unit --filter WorkflowStateTest
./scripts/testing/run.sh database --filter WorkflowTest
./scripts/testing/run.sh test
./scripts/testing/run.sh browser
./scripts/testing/run.sh format
./scripts/testing/run.sh analyse
./scripts/ci/run.sh full
```

All tests use synthetic identity and newly provisioned disposable databases. No miner, LAN, printer, firmware tool, or infrastructure service is contacted. Application rollback must preserve workflow history and fencing counters; do not run down migrations against an active installation.

Issue #107 adds the missing browser setup and assignment path. An administrator creates sites and named slots in Administration. An operator reviews identity and explicitly assigns a miner in Inventory before selecting the assigned slot and a valid immutable profile version. See [bench setup and assignment](bench-setup.md). Discovery alone cannot assign a target. The assignment service shares the identity-registry lock with workflow creation and paired lease operations. An occupied slot, a conflicting or stale identity, a live lease, or an incomplete workflow blocks reassignment. Abort freezes a result but does not release ownership or claim stopped-state completion. A retest becomes available only when the previous workflow completes and current identity and ownership checks pass. Earlier attempts and association history remain intact.

The browser tests create and abort an independent retest against explicitly synthetic completed history. They verify refresh persistence, separate result and safety text, and rejected removal while the new workflow's safety is pending. These tests do not run a real timed test or physical final pause. Issue #29 supplies independent terminal safety dispatch; this bench slice reads persisted safety state and adds no safety-completion control.

Unfinished ownership follows the saved controller and retained workflow lease-claim MACs as well as the miner, chassis and slot. A controller transfer to a different chassis does not free that target when the earlier run's lease expires. The existing lease service supplies the same retained-run query to intake and bench changes, and every direct workflow creation acquires leases through that guard. Reacquiring the unchanged target for the same run remains available for restart recovery. Reusing that run ID with another miner, slot or MAC fails. Historical ownership warnings do not copy the source chassis's results into the destination miner's test history.
