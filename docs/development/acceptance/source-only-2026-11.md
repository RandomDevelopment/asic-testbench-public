# Source-only setup investigation under NEW3A

Nick selected NEW3A in `progress-decisions-20261103T164441Z`. The approval
receipt is `/opt/t3code/userdata/artifacts/project-status/progress-decisions-20261103T164441Z-approvals.json`.
This permits local source investigation and correction preparation. It permits
no producer execution, CI task, push, hosted attempt, host access, merge or issue
closure. Initial clean local source was
`b85a8acfa1d1895a3acc72e532e724c3b46cd357`.

Published PR #158 remains at `c256ce8d54853b0b9501d9b4c2e988cdd0ba6ef7`
against `25f70b6b259b79dbdcfaa84c57dcb50be45f12ab`. Its final attempt
`41612143895`, attempt 1, remains failed. The NEW1A grant is consumed. The
[completion ledger](../completion-ledger.md) remains at 19/28 closed, with nine
selected issues open. This investigation supplies no new acceptance.

## Source finding and retained controls

The coordinator checked every file hash in the final-attempt handoff and read
the five failed jobs' timing and cleanup records. The selector spreads methods
across the 28 ordinary database shards after reserving the two long proofs.
The [reusable schema fixture](../../../tests/Support/ReusesDatabaseSchema.php)
deliberately starts a fresh schema at each class boundary. Together, these
choices repeat migration work across many classes in each shard.

Mapping retained preparation events to the unchanged fixture source gives:

| Failed job | Cases / classes | First cases using reusable schema | Cases with explicit fresh setup | Later cases using truncation |
| --- | --- | --- | --- | --- |
| Database 14, `125836795208` | 25 / 20 | 10, 38.19s | 10, 36.17s | 5, 2.15s |
| Database 24, `125836795629` | 25 / 17 | 8, 27.88s | 11, 35.89s | 6, 3.44s |
| Database 28, `125836795469` | 25 / 19 | 10, 37.51s | 10, 34.28s | 5, 2.27s |

These are preparation durations, including Laravel boot and fixture setup, not
SQL-only timings. The reset mode comes from the source, not a hosted SQL trace.
Changing the partition cannot remove mandatory per-case migration tests.

The retained passing comparisons still limit attribution. Database 5 on
fleet-01 passed with 60.02s preparation and 24.57s image removal. Database 10
on fleet-02 passed with 8.70s preparation and 0.68s image removal. They ran
different selections. Neither comparison proves a host cause or controlled
performance difference.

Database 1 already owns its report-history shard. It spent 177.61s before test
execution and did not complete the unchanged 51-history proof. Its TERM and
five-second escalation explain exit 137 without proving OOM. Containers 1 spent
44.64s removing its owned web image. The reviewed build/startup, exact-tag
removal, absence checks, parent reaper and trusted verification paths supplied
no demonstrated removable operation that would preserve the required proof.
The grouping proposal below does not fix either job. See the
[final incident](../ci-budget-investigation.md#authorized-final-attempt-on-november-3)
for all five jobs and their unaccepted cleanup limits.

## Focused local control

The sole local invocation was:

```sh
./scripts/testing/run.sh database --filter DatabaseSetupCostProbeTest
```

A temporary test compared the existing fresh migration and truncation paths
with identical committed synthetic site, slot and registry rows. The order was
fresh, truncate, truncate, fresh. After every reset it compared all table data
with the fresh baseline, checked trigger names and definitions, checked an
independent connection saw removal, and checked foreign-key enforcement was
enabled. No application operation, history, deadline or assertion was removed.

| Cycle | Existing reset path | Seconds |
| --- | --- | ---: |
| 1 | Fresh migration | 2.699535 |
| 2 | Truncation | 0.127486 |
| 3 | Truncation | 0.108246 |
| 4 | Fresh migration | 2.567154 |

The fresh resets each emitted 169 CREATE and 199 ALTER statements. Laravel's
locked `DatabaseTruncation` deliberately disables query events inside its table
loop. The probe's listener therefore does not count all truncation SQL; its
five visible queries are not a total-query claim. Wall-clock measurements cover
the complete reset call.

The probe passed 1 test and 27 assertions. Its canonical result records exit 0,
cleanup 0, 83s total, and `source_dirty: true`. The no-database guards passed 14
tests and 14 assertions. Cleanup removed the owned test image and verified no
owned containers, networks or volumes remained. This was a canonical focused
invocation, not a bounded CI task or hosted-budget proof. The dirty source is
the temporary diagnostic. It was retained outside the repository and then
removed, without an unchanged rerun. No application correction or new behavior
was applied, so this is a controlled comparison of existing behavior, not a
manufactured failing/passing history.

Evidence is under `/tmp/asic-completion-evidence/new3a-source-only/`:
`setup-probe.log`, `setup-probe.patch`, `DatabaseSetupCostProbeTest.php`,
`setup-probe-receipt/`, and `retained-setup-analysis.json`. The copied canonical
receipt identifies project `test-asic-testben-local-1-database-1of1-ab8164b39d55`.
Probe source SHA256 is
`f7aba12dbe2eb16846efc65e7718b42c575ab7da28365dcba5aa427e3d11b4ed`.

## Separate protected-input proposal

No safe application-code correction for the five failures was established.
The concrete source proposal changes only
`scripts/testing/database-shard.php` and `scripts/ci/gate.py`. It is retained as
`/tmp/asic-completion-evidence/new3a-source-only/protected-class-affinity-NOT-APPLIED.patch`,
SHA256 `bf83babf5ecc2601309300e09a17ac128e1db713ebfaf28cff66c52334372397`.
It is unapplied, unexecuted and independently unreviewed. It is not an admitted
producer or a claim that any failed shard would pass.

The proposed allocation starts with the current deterministic assignment, then
makes one pass over method pairs in the existing sorted order. It exchanges
whole methods between different ordinary shards only when their expanded case
counts match and the exchange strictly reduces the total number of distinct
class/shard combinations. The verifier independently repeats the same rule.
This preserves every shard's original case count, all provider families, both
dedicated proofs, all 30 database shards and the full 50-task/53-job plan.
It leaves tests, migrations, class-boundary resets, fresh authority reads,
commits, fences, guards and cleanup unchanged.

Reducing class boundaries can save setup for classes using the existing reuse
fixture. It does not reduce fresh-per-case tests. Equal case counts do not
guarantee equal body duration; grouping expensive methods can worsen a shard.
The proposal also adds selection work. No current-inventory assignment,
selector overhead, resulting shard duration or hosted margin has been measured
for this patch. A single pass does not claim an optimal partition.

The exact remaining source decision is whether to implement and locally test
this paired protected-input proposal. It changes #124's required assignment
policy, which currently ends with least-loaded assignment and shard-index tie
breaking. Its scope must be explicitly reconciled with that criterion. Before
publication, focused regressions in `tests/test_ci_gate.py` and the selector
tests must establish matching PHP/Python selection, order independence,
unchanged per-shard expanded counts, intact provider groups and dedicated
proofs, complete/disjoint coverage, and rejection of old or altered selections,
missing execution and incomplete attempts. The actual current inventory must
show fewer reusable-class initializations and no unacceptable concentration of
expensive bodies. Otherwise discard the proposal.

Planning, workers and verification compare both proposed paths as protected
inputs. The [producer process](../ci-gate.md) requires an immutable separately
reviewed producer revision and a separate metadata-only approval PR. It says:

> After that approval PR passes review and complete validation and merges,
> reconcile the producer PR with main. Its producer contents can then match
> the preapproved revision. Obtain fresh complete validation on that head.

NEW3A authorizes no publication or new acceptance attempt. Any later decision
must specify the permitted source/review/admission steps and preserve PR #157's
failed validation and NEW1A's consumed exception. The old exact-head review of
`c256ce8` cannot approve a successor. A changed producer needs new independent
review and admission; final integration still needs complete current-head/base
acceptance before merge or closure.

All protected inputs still equal approved producer
`f8deb392f922e77f2942c7b19a3c63ee9999b677`, and trust metadata is unchanged.
No push, CI task, full local duplicate, hosted run, watch, host/worker/journal
action, delegate, issue mutation or merge occurred. Optional fleet work remains
separately owned and supplies no changed live condition here.
