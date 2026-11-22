# Local database class grouping under NEW5A

This document preserves the original local proof and its limits. Subsequently,
independent review approved exact commit `3ff6be7`, it was published unchanged,
and the operator merged metadata PR #159. The [November 5 admission record](producer-admission-2026-11.md#november-5-integration)
records the current integration and authorization. The failed metadata run and
pending final hosted acceptance remain distinct from this local source proof.

NEW5A in `progress-decisions-20261104T021053Z` authorizes this local protected
selector/verifier correction and focused proof. The approval receipt SHA256 is
`c284f65b449b82fec10ad6214ba69b40f4ddc0f16db62de675b2425a83191106`.
The operator released the local timing window before runtime controls began.
Publication, producer admission, hosted acceptance, merge and issue closure
remain outside this grant. No delegate or host operation was used.

The source parent is `676f982fa335e7e153a1ade50fde0c1eb7691d53`, preserving
the unpushed documentation successor `b85a8ac`. Published PR #158 remains at
`c256ce8d54853b0b9501d9b4c2e988cdd0ba6ef7`, recorded base
`25f70b6b259b79dbdcfaa84c57dcb50be45f12ab`. Its single authorized run
`41612143895`, attempt 1, remains failed. The [ledger](../completion-ledger.md)
still counts 19/28 closed and nine selected issues open.

## Correction and assignment policy

The exact [NEW3A proposal](source-only-2026-11.md) is now applied locally.
Its patch SHA256 is
`bf83babf5ecc2601309300e09a17ac128e1db713ebfaf28cff66c52334372397`.
Only two protected producer files change:

| Path | Candidate SHA256 |
| --- | --- |
| `scripts/testing/database-shard.php` | `95166acd424b8c173e93cf577e450e6645bf0aa6af2fa166d4f797196a9e4bd7` |
| `scripts/ci/gate.py` | `e0868cdec67ab6b630ba1f9de76e7e9ddb9cdc49c69830eb15e232696cdbd0d8` |

Issue #124 originally required descending expanded-count/method-ID sorting and
least-loaded assignment with a shard-index tie-break. NEW5A explicitly permits
extending that criterion in this candidate. The initial assignment remains.
A single pass then visits ordinary method pairs in the same sorted order and
exchanges equal-sized complete methods only when their classes and shards differ
and total distinct class/shard combinations strictly decrease. PHP selects;
Python independently recomputes. The former assignment is rejected wherever it
differs from the new one. This is a policy change, not byte equality with the
previously approved producer or a silent reinterpretation of the issue.

The first two dedicated proofs keep their entire 51-history and 63-sample bodies.
Every shard keeps its original expanded case count. All provider families remain
together. No test body, assertion, fixture, migration, schema reset, fresh read,
commit, fence, deadline or cleanup path changes. The complete plan remains
30 database shards and 50 task shards, with 53 total jobs. Narrow-change selection
does not apply to this producer change. The exchange pass is deterministic but
does not claim an optimal partition or balanced wall-clock durations.

## Current-inventory proof

Locked PHP 8.5.12/PHPUnit 12.5.38 discovered 705 cases and 571 methods without
executing the database suite. The canonical XML SHA256 is
`a2ad4946e31c935803105868a30fb05a2e599df17ede8f446fd74a26f28806e8`.
Its case IDs exactly match all 30 retained final-attempt logs and the former
700-case canonical inventory plus the five later cancellation-authority cases.
The separately derived archival XML keeps its own hash and provenance.

The actual old and candidate PHP programs each selected all 30 shards from
forward and reversed discovery. Every filter was checked against every case.
The real old and candidate Python verifiers accepted their corresponding PHP
selections. Checks established complete/disjoint coverage, whole providers,
unchanged per-shard counts and unchanged dedicated selections. For every shard,
missing or duplicated execution, stale hashes and altered selections failed.
The candidate rejected all changed old assignments even with matching execution.
JUnit in these agreement checks is synthetic and proves verifier behavior; it
does not claim execution of the 705 database cases.

| Current-inventory quantity | Previous assignment | Candidate assignment |
| --- | ---: | ---: |
| Distinct class/shard starts | 502 | 224 |
| Starts using `ReusesDatabaseSchema` | 253 | 120 |
| Cases outside that reuse fixture | 310 | 310 |
| Expanded cases | 705 | 705 |

This removes 133 fresh reusable-class initializations by placing more methods
from the same class together. Later cases still use the existing truncation
fixture. It does not remove the 310 cases outside that fixture or change their
setup. The largest ordinary concentration of those cases increases from 19 to
21, on candidate shards 20 and 21. Setup cannot be inferred from case balance
alone; complete hosted shard duration remains unproved.

The 60 CLI observations per selector include PHP process startup. Median
selection time was 0.080651s before and 0.313487s after; candidate maximum was
0.395880s. The 60 candidate verifier controls had median 0.365703s and maximum
0.450034s, including fixture file writing. The quadratic pair scan adds work.
These local observations are not a hosted upper bound.

## Focused runtime control

Four existing `DuplicateDetectionTest` methods are split among old shards
6, 14, 16 and 18 and grouped on candidate shard 14. A temporary subclass added
setup timing and query observations while inheriting their unchanged bodies,
fixture, teardown and assertions. A temporary parent test ran that subset with
the four original class starts and then with one grouped class start, through
the canonical disposable MariaDB runner.

| Same four cases | Separate class starts | Grouped class start |
| --- | ---: | ---: |
| Passed cases / assertions | 4 / 12 | 4 / 12 |
| Fresh migrations / truncations | 4 / 0 | 1 / 3 |
| Observed CREATE / ALTER statements | 676 / 796 | 169 / 199 |
| Sum of setup time | 12.187193s | 3.448851s |

The sum covers Laravel boot and setup, excluding process startup and test bodies.
The subset uses four PHP processes before and one after; the full plan still
uses 30 database shards. Candidate ran second and its cases followed source
order. A concurrent local website build was authorized, so measurements are not
guaranteed uncontended. No repeat was run to improve the numbers. Exact partition
and reset counts are the primary comparison. Laravel suppresses query events
inside its truncation loop, so the CREATE/ALTER counts do not claim total SQL.
The earlier [reset-invariant control](source-only-2026-11.md#focused-local-control)
retains its own dirty receipt, table/trigger comparisons, committed independent
reads and restored foreign-key checks.

## Expensive bodies and unresolved costs

Regrouping the retained final-attempt body-plus-teardown intervals gives a
largest known ordinary sum of 66.229868s before, on shard 28, and 48.038867s
after, on shard 30. Candidate shard 30 contains the 25.914552s bounded-query
evaluation case and four other smaller leading cases. The next largest sums
are 32.795348s on shard 6 and 32.671330s on shard 5. These intervals retain
their original different runners and setup conditions. They are concentration
diagnostics, not predicted shard times or measured hosted savings.

DB1 is unchanged and has no completed retained body timing. It spent 177.61s
before test execution in the failed run. Containers1 is also unchanged; its
44.64s owned web-image removal contributed to 56.61s cleanup. This correction
addresses neither delay. The [incident record](../ci-budget-investigation.md#authorized-final-attempt-on-november-3)
retains all five failures and their cleanup limits. Exit 137, runner placement
and the separately dated proxy evidence do not establish a common cause or a
changed live condition.

## Verification and admission

The new Python regression failed before applying the pair with `database
selection does not match its deterministic shard`, then passed afterward.
The PHP regression was added before the pair but first executed afterward;
no retroactive failing PHP receipt is claimed.

| Control | Result and provenance |
| --- | --- |
| Canonical unit filter `DatabaseShardTest\|New5aInventoryProbeTest` | 8 tests, 86,048 assertions; the seven permanent cases account for 1,289 assertions. Includes focused Pint checks of both changed PHP files. Exit 0, cleanup 0, 70s; project suffix `8789337d46e8`. |
| Canonical database filter `New5aGroupingProbeTest` | Parent 1 test, 8 assertions; nested controls each passed the same 4 cases and 12 assertions. No-database guard 14 tests/14 assertions. Exit 0, cleanup 0, 65s; suffix `b5d83b0aa4cb`. |
| Python gate regressions | 25 tests passed, including dirty/missing/failed evidence and changed-producer rejection. |
| Python receipt and plan-selection regressions | 16 receipt tests and 10 selection tests passed, including failed/skipped/stale/partial attempts, incomplete publication, cancellation and required plan coverage. |

Both canonical receipts identify parent `676f982` and `source_dirty: true`.
Temporary probes are retained outside the worktree and removed from the final
source. Cleanup verified owned image absence and no project containers,
networks or volumes. These are focused canonical invocations, not CI task or
complete acceptance runs. Historical clean quality/analysis and dirty
seed/safety/browser receipts retain their original identities and limitations.

Evidence and the immutable local handoff are under
`/tmp/asic-completion-evidence/new5a-local-producer/`. The packet records the
final local commit, source diff and hashes. `current-inventory-proof.json`,
`retained-partition-analysis.json`, `nonreusable-case-distribution.json`,
`grouping-runtime-summary.json`, logs, probe sources and copied canonical
receipts preserve reproducible details. No full local duplicate was run.

The pair now differs from approved producer `f8deb392`. All other protected
inputs and `.github/ci-trusted-producers` remain unchanged. The old exact-head
review of `c256ce8` cannot approve this successor. The
[producer process](../ci-gate.md) requires publication
of an immutable proposal for separate independent review and a metadata-only
approval PR that passes review and complete validation before merge. Then the
producer branch must reconcile with main and obtain fresh complete acceptance.
NEW5A permits none of those publication, admission or hosted steps. A later
decision must authorize them explicitly; NEW1A's one-attempt exception is consumed.
PR #157's failed validation remains failed. No source review, metadata edit or
partial attempt may substitute for passing final CI.

Documentation impact includes the assignment rules in `ci-fleet.md` and
`ci-gate.md`, this proof, the CI acceptance map, incident record and completion
ledger. There is no product or visual change and no new screenshot requirement.
