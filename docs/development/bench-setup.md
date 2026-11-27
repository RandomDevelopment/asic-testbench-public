# Replay bench setup and assignment

Use the [operator setup and Bench guide](operator-setup.md) for a development appliance. The workflow intake and assignment below describe the replay exercise in the developer test suite.

Issue [#107](https://github.com/RandomDevelopment/asic-testbench/issues/107) connects authenticated inventory intake to named bench positions. Administrators open **Administration**, enter a site name and IANA timezone, then add named slots to that site. Slot names are unique within a site. New slots are empty. This is a narrow setup page, not the appliance onboarding flow from issue #54. It does not configure networks, printers, secrets, firmware tools or updates.

Operators open **Inventory**, select a discovery candidate and choose **Review identity**. A discovered address alone cannot authorize assignment. A current reviewed identity with a usable normalized MAC and no unresolved conflict is required. The raw observation and canonical reviewed identity remain distinct. IP addresses describe recorded locations.

To assign a miner, select **Slot to assign or remove**, choose **Load slot assignment**, and record a physical placement reason. **Assign reviewed miner** associates the current reviewed miner with the loaded empty slot. To remove a miner, load its occupied slot, record a removal reason and choose **Unassign miner**. Removing an idle association does not require re-establishing a controller that has since transferred away. It still checks the loaded miner, association history, historical MAC leases and unfinished workflows. Removing an association never authorizes a physical miner operation.

The application service `Benches` authorizes setup with `administrative-configuration` and association changes with `operator-facts`. Assignment and unassignment lock `identity_registry` before workflow rows, ordered MAC/slot lease rows and the slot. They reject occupied slots, a miner assigned elsewhere, stale review decisions, conflicting identities, active leases and incomplete workflows. Incomplete workflows retain ownership through their saved controller and every retained lease-claim MAC, even after lease expiry or a controller transfer to another chassis. The existing lease service applies the same retained-run query to bench changes, intake warnings and direct lease acquisition. Direct workflow creation reaches that guard through lease acquisition. Recovery can reacquire the same run's unchanged target, but another target cannot reuse that run ID to bypass ownership. The loaded association event is an optimistic concurrency token, including after removal and reassignment of the same miner. A stale form must reload. A legacy assignment with no event uses a null token; its first removal retains the existing miner in the new event.

`bench_assignment_events` retains the slot, miner, reviewed decision when available, action, reason, actor and timestamp. Its database insertion sequence orders events. MariaDB triggers reject updates and deletes. Changing the current slot pointer does not rewrite observations, component associations, historical runs or results. The Inventory page shows the selected slot's association history. Existing assignments are not backfilled with invented actors or placement reasons.

A reviewed replacement controller has independent ownership. Assignment and removal check that current controller's historical MACs, so a former controller running on another chassis does not block the replacement. If no current controller has been reviewed, removal keeps the miner's historical MAC lease guards. Unfinished runs still retain their own targets, slots and claimed MACs after transfer or expiry.

The Bench page renders every configured slot, its assigned miner and reviewed identity, recorded IP, and a workflow matching the current miner, chassis, reviewed controller association and bench assignment event. Unresolved identity remains visible. Workflow result and safety state have separate links. A missing matching run shows that the current miner's stopped state is unknown. Any previous occupant, assignment or controller run is explicitly attributed as historical. Removing and reassigning even the same miner does not inherit earlier stopped proof. Returning a previously transferred controller also requires new proof for the current review. A terminal result such as ABORTED does not imply `verified_stopped`. The page refreshes from persisted rows. The [workflow contract](workflows.md) and [retest intake](retest-intake.md) own attempt creation and safety completion.

The browser fixture includes synthetic historical aborted runs completed through the independent terminal-safety replay service. The browser moves that reviewed miner to a newly configured slot, creates an independent retest, aborts it and verifies that pending safety still blocks removal. The fixture's verified stops are replay history, not hardware proof. The browser records authorized aborts; independent workers perform final-pause verification.

```sh
./scripts/testing/run.sh test --filter 'BenchRenderingTest|BenchShellTest|BenchAssignmentTest'
./scripts/testing/run.sh database --filter BenchAssignmentTest
./scripts/testing/run.sh browser
./scripts/testing/run.sh format
./scripts/testing/run.sh analyse
./scripts/testing/run.sh policy
./scripts/ci/run.sh full
```

Regressions cover reused slots, later assignments, controller replacement or return, and expired transferred-controller ownership across intake, assignment, leases and workflow creation. Existing tests cover stale forms, occupied slots, authorization, immutable history, concurrent placement, and complete browser-fixture history with the synchronous test queue. Browser checks cover setup, empty and populated slots, assignment, retest creation, abort, refresh and 375-pixel rendering. Canonical PHP 8.5/MariaDB/browser results must come from the disposable lifecycle. Direct Blade rendering alone does not verify Livewire rendering or browser behavior.

Rollback must preserve association and workflow history. Revert application code while retaining the additive table. Down migrations are for disposable databases only. Never move a miner by clearing leases or unfinished workflow rows.
