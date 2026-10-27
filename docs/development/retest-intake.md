# Duplicate and retest intake

Issue #21 adds intake warnings derived from retained identity decisions, current component links, historical chassis workflows, and active target ownership. IP addresses never establish a match. Reused locations can be new equipment; repeated MAC observations can be the same known device. An unresolved one-candidate identity is a probable match, not verified identity.

The Inventory identity review shows new equipment, seen-before equipment, same-device retest, duplicate active observation, probable match, or conflicting identity. It shows the number of prior attempts, number of frozen results, latest outcome/date, and firmware from that historical run's immutable snapshot. Pending or aborted attempts remain distinguishable from a completed hardware test. Prior attempts on the same chassis remain visible after controller replacement. An old controller observation cannot start a new workflow after replacement or transfer. Live lease warnings include the current canonical MAC and assigned slots. An unfinished run on a reassigned slot blocks intake without becoming the new miner's test history. History links load the named retained workflow directly, even outside the latest fifty runs.

An authorized operator selects the assigned slot and an immutable configuration-profile version. Starting an attempt allocates a new workflow through issue #23, never reopens an old run, and acquires the paired leases from issue #22. The identity registry serializes the warning recheck and creation. Ambiguity, stale component evidence, and incomplete ownership block a new start. A legitimate retest with known identity and free ownership proceeds. Unknown sticker rating is not an additional intake block.

The browser retains a locked request UUID until it acknowledges a successful start, so an unacknowledged duplicate submission returns the same new workflow. A successful response rotates the UUID for a later independent retest. A changed request cannot reuse that UUID for another target. Reviewing or resolving another candidate replaces the UUID. The UI records a replay workflow and links to its persisted progress; it does not authorize a physical miner operation.

Tests were committed before implementation as `e533929`. Supplemental PHP 8.4 tests failed with exit 2 because the detection class was absent. Canonical tests cover duplicate MACs, reused IPs, prior firmware/result preservation, same-chassis controller replacements, active ownership, repeated submission, and reactive intake:

```sh
./scripts/testing/run.sh unit --filter DuplicateDetectionTest
./scripts/testing/run.sh database --filter DuplicateDetectionTest
./scripts/testing/run.sh test
./scripts/testing/run.sh browser
./scripts/testing/run.sh format
./scripts/testing/run.sh analyse
./scripts/ci/run.sh full
```

All evidence is synthetic. Hardware identity and compatibility remain outside this replay-only validation. This issue adds no mutation, firmware operation, printer access, or infrastructure administration.

Intake shows the canonical reviewed identity used by the workflow, including retained MAC, serial, controller, and model facts, alongside the unmodified raw observation. Selecting an immutable profile version previews its validated firmware catalog, pool and worker configuration, duration, report/print policy, and final state before Start is available. Unsupported or unverifiable profiles cannot enable Start. Firmware transition selection remains part of firmware planning; the catalog preview does not claim a transition has already been planned or executed.

The reviewed target also displays the current verified sticker rating and owner/customer from its matched chassis. These values are independent of the miner selected in the history editor. Missing facts appear as Unknown, and zero values remain visible. Unknown sticker rating does not block an otherwise valid retest.

The assigned slot is now configurable through [bench setup and assignment](bench-setup.md). Administrators create the site and slot in Administration. Operators load an empty slot in Inventory and explicitly assign the current reviewed miner with a placement reason before starting an attempt. Bench intake links include the discovery candidate so a refresh can restore its review. Historical identity that has since been superseded remains blocked. Loading a slot does not authorize overwriting another miner or bypassing incomplete workflow ownership.

Intake retains an incomplete run's ownership warning after controller transfer and lease expiry by checking saved controller identity and historical claim MACs. That warning blocks a new attempt without making the source chassis's tests part of the destination miner's test count. The same check protects direct workflow and lease callers, so bypassing the Inventory page cannot start a conflicting retest.
