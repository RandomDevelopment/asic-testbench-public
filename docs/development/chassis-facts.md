# Attributed chassis facts

Issue [#20](https://github.com/RandomDevelopment/asic-testbench/issues/20) records sticker model, sticker rating in TH/s, owner/customer, and visual condition separately from electronic miner observations. All four fields support unknown. Rating zero and owner text `0` remain explicit values. Nothing derives sticker rating from firmware, model defaults, or measured hashrate.

The Inventory page loads facts for the selected miner's current chassis. An operator enters or corrects fields, records the evidence/reason, and confirms the physical unit or owner record. Loading a different miner or a changed chassis invalidates the edit. Empty inputs deliberately record unknown. Fields have type, length, and finite rating bounds. The service rejects extra fields. Blade escapes operator-entered text.

Each publication appends a `chassis-facts-1.0` snapshot with actor, source `operator`, verification method `operator-confirmation`, time, reason, and superseded version. The interface labels current and historical snapshots from the latest database sequence and identifies the confirming operator. Refreshing a stale editor shows the latest correction as current while retaining its loaded version token for stale-write rejection. This is an attributed operator statement, not independent hardware verification.

The service locks the chassis row and compares the expected current fact version. A stale concurrent editor must reload rather than silently replacing newer facts. MariaDB rejects updates/deletes of snapshots. A controller replacement retains the chassis and its facts. Unknown sticker rating does not affect discovery, matching, or the ability to record evidence.

No customer data or credentials are committed. Existing authentication protects Inventory and its reactive actions; only the operator-facts ability permits publication. Later report issues must refer to an exact fact version and create a new report version for corrections. This issue does not alter any report or test outcome.

The tests were committed before implementation. The standalone fact validation tests failed with exit 2 for the missing class, then passed with two tests and six assertions. Canonical validation includes attribution, stale edits, zero/unknown values, controller replacement, immutability, browser confirmation, and escaped text:

```sh
./scripts/testing/run.sh database --filter ChassisFactsTest
./scripts/testing/run.sh test
./scripts/testing/run.sh browser
./scripts/testing/run.sh format
./scripts/testing/run.sh analyse
```

The browser seed creates only approved in-process replay candidates inside its disposable database. It contacts no miner or external network. Physical label reading, actual customer records, and report integration remain outside this synthetic validation.
