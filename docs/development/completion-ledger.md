# Selected issue completion ledger

Initial state: 55 open issues, excluding PRs. Selected target: 28 issues, unchanged
from the request. Refreshed main was
`dc9f6cba4bc120e7d67e89ba755cee51978de199`. Initial open PR #110 remains separately
owned. No issue is counted closed before its bounded scope is on main and its
required evidence and approvals exist.

## Current reconciliation, November 21

PR #161 merged as `e6b507171fcfdbaae8adc5b8182e65c9a91a13e2` after
[run 44926945632](https://github.com/RandomDevelopment/asic-testbench/actions/runs/44926945632)
passed all 54 task shards and 57 Full CI jobs. Its verifier accepted every
current-head shard and cleanup result. PR #158 now incorporates that accepted
base, including the lifecycle runner, three dedicated database proofs, five
browser shards, dependency fixes and schema-reuse corrections.

PR #169 subsequently merged as `c288f318cdacacacac0b3f19d7af127cbdb7407a`
after all 54 shards and cleanup verification passed in
[run 44930712588](https://github.com/RandomDevelopment/asic-testbench/actions/runs/44930712588).
PR #158 preserves its DHCP defaults, manual IPv4 ranges, tests and documentation.
It also incorporates accepted main `69e91693bb12c7a954bf072c65c0e9c40d833216`,
including PR #171's policy additions, PR #168's skip-link fix and PR #184's
205-second shared payload allowance. PR #184's
[run 44958867406](https://github.com/RandomDevelopment/asic-testbench/actions/runs/44958867406)
passed all 54 shards and cleanup verification. All 51 protected inputs match
this actual base; no new producer approval is needed for this reconciliation.

The remaining application fixes retain the reviewed PR #158 source. They still
need complete current-head validation and normal merge before closing #12, #13,
#14, #15, #21, #22, #107, #124 or #129. The selected count remains 19 of 28.
PR #161's acceptance does not accept those additional fixes. Historical failures,
source reviews and per-candidate metadata exceptions below retain their original
scope. The [current admission record](acceptance/producer-admission-2026-11.md#november-21-accepted-base-reconciliation)
describes the inherited producer and remaining gate.

## Historical integration checkpoint, November 5

The refreshed repository has 36 open issues. The selected count remains 19 of
28 closed; #12, #13, #14, #15, #21, #22, #107, #124 and #129 remain open.
Main is `9e040e1f6caf39354574d86d4fe4bf0c2b0ee8d4`, the normal merge of
[metadata PR #160](https://github.com/RandomDevelopment/asic-testbench/pull/160).
It admits immutable producer `bdf5064ea12dff0044302e9772fe433069484c0b` after
independent source and metadata review. Nick explicitly exempted this exact
metadata PR from complete base validation because the inherited lockfile has
six advisories. Its native CI skip supplies no passing validation. Both existing
app checks passed; neither is counted as the independent metadata approval.

Earlier main `fadfd5a245f70d0c9eb7172821cc59e365941890` was the operator merge of
[metadata PR #159](https://github.com/RandomDevelopment/asic-testbench/pull/159)
at 2026-11-05 01:21:36 UTC. Its run `41774024527`, attempt 1, failed browser
2/2, containers 2/3 and both final gates. The merge supplies trusted-producer
metadata; it does not turn that run into passing evidence.

Published integration `44b4d4d` inherits that base and the unchanged independently reviewed
producer `3ff6be7d350be41472bbda9e347d642ac7f5b5fd`. Application and test bytes
at that published head also match the reviewed commit. Its class grouping removes repeated schema
initializations while preserving every method, dataset and per-shard case count.
The current [admission record](acceptance/producer-admission-2026-11.md#november-5-integration)
distinguishes the accepted source reviews from the outstanding complete final
acceptance. No new repository cause for the container delays has been established.

Nick's November 5 full-send instruction authorizes this changed final integration,
required verification and normal merge after current checks and reviews pass.
It supersedes the earlier leave-open and preparation-only instructions, while
preserving the failed runs, consumed claims, deadlines and cleanup requirements.
The final integration still selects 50 tasks and 53 total jobs. It has no new
passing hosted acceptance yet; no additional issue is counted closed.

Run `42001555133`, attempt 1, completed with 41 passed and 12 failed jobs.
Database 3, 8, 15, 19, 21, 27 and 30, Repository-contract 7, Containers 3,
Security and both final gates failed. The earlier six-task snapshot remains
retained as a partial record; this final result is not passing acceptance.
The [November 5 investigation](ci-budget-investigation.md#november-5-changed-head-failures)
records each failure and its cleanup limits. The local Database 30 control
passed at clean `44b4d4d` and does not replace its failed hosted result.

Local commit `b5f22d22909e06c5a1226ad1a449dbf65a34839f` uses the existing schema-reuse fixture for data-only
stopped-evidence tests. Its test bodies, providers and assertions are unchanged;
the protected producer remains identical to `3ff6be7`. The focused candidate
and existing fixture-isolation regression passed 17 tests and 83 assertions,
cleanup 0, with dirty-source metadata at parent `44b4d4d`. The baseline command's
duplicate `--debug` warning remains a failed invocation, not a behavioral
regression proof. Independent MASTER source review approved that exact commit
without findings, receipt SHA256
`2c6aecc2a48d5705d9cc5159c726a19f2c63c94ce77889e7f0e440de44a25d13`.
It is preserved in the published immutable producer's history and has no
complete current-head/base acceptance.

The next local correction updates only three locked Symfony packages from
8.1.8 to 8.1.11 for the six advisories found by Security. The canonical audit
passed with no advisories, and the application suite passed 691 tests and
7,665 assertions. Both receipts record cleanup 0 and dirty source at `b5f22d2`.
The lockfile is a protected producer input. Independent MASTER review approved
exact successor `bdf5064ea12dff0044302e9772fe433069484c0b`, receipt SHA256
`342dc2d94714eb5493ead15c11ecb3372dc084effeb875c3a90b1bcb49fa0701`.
Separate producer admission is complete through PR #160. The
[admission record](acceptance/producer-admission-2026-11.md#november-5-security-patch-admission)
records the exact operator exception, metadata review and normal merge.
The reconciled candidate inherits main's trust file and preserves all application,
test, dependency, workflow and protected producer bytes from reviewed `afb41e4`.
The base-first producer comparison now selects admitted `bdf5064`.
All nine selected issues remain open, and the count remains 19/28.

A subsequent local fixture-validator correction replaces a Python character
loop with an equivalent Unicode-surrogate regex scan. The [focused profile](ci-budget-investigation.md#repository-contract-unicode-scan)
identified 890,849 `ord()` calls in two existing fixture tests. The same two
tests make 571 such calls after the change. The existing surrogate regression
now covers every surrogate code point, nested/member-name error paths and valid
Unicode boundaries. All original test IDs and assertions remain. This change
preserves the exact `bdf5064` protected producer. Independent MASTER review
approved exact successor `afb41e4e005554614284e2c853c17783dc707d39`, receipt SHA256
`2fbf5c97b7dfb5e712691b419c44a3b8ea917913abb30bea3b073b4242fb5d53`.
Only inherited trust metadata and acceptance documents change in the current
reconciliation. Complete current-head/base acceptance remains outstanding.

## Historical preparation and acceptance attempts

At the preceding checkpoint, 19 of the 28 selected issues were closed, with
36 open issues. The nine remaining targets are #12, #13, #14, #15, #21, #22,
#107, #124 and #129. Their fixes or documentation corrections remain on the
integration branch. Nick Foster merged metadata-only
[approval PR #157](https://github.com/RandomDevelopment/asic-testbench/pull/157)
at 2026-11-03 07:33:11 UTC as `25f70b6b259b79dbdcfaa84c57dcb50be45f12ab`.
This adds immutable producer `f8deb392f922e77f2942c7b19a3c63ee9999b677` to main.
Its acceptance run `41588749524`, attempt 1, still failed. The operator merge
does not supply passing acceptance or close any selected issue. Integration
PR #158 is ready at `c256ce8d54853b0b9501d9b4c2e988cdd0ba6ef7`, against
main `25f70b6b259b79dbdcfaa84c57dcb50be45f12ab`. Independent review approved
that exact source/base. Nick's NEW decision 1A permitted one automatic complete
attempt despite the earlier approval-validation failure. Run `41612143895`,
attempt 1, completed with 46 successful jobs and seven failures: five task
budget failures, verification and the final gate. It is not accepted and PR #158
remains unmerged. Both browser shards passed with helper cleanup 0, including
the intake/retest/abort journey; this does not permit partial acceptance or
issue closure. The repository still has 36 open issues after this attempt.

The [final incident record](ci-budget-investigation.md#authorized-final-attempt-on-november-3)
preserves exact job links, stage timings, successful comparisons and cleanup
limits. No new source defect or corrected fleet condition was demonstrated.
The remaining dependency is complete final-head/base acceptance after a concrete
correction or evidenced changed condition under the admission/review rules.
No unchanged retry, deadline change or host action is scheduled. The final
failure documentation is prepared locally without another source push.

NEW3A subsequently authorized source-only investigation. The
[focused setup control and protected-input proposal](acceptance/source-only-2026-11.md)
record repeated per-class migration work, a passing disposable comparison with
cleanup 0 and explicit dirty-source metadata, and an unapplied selector/verifier
proposal. No application correction or admitted producer resulted. The original
five failed tasks, final acceptance failure and 19/28 count remain unchanged.
The new proposal requires a separate source decision and the documented
independent review/admission process; NEW3A grants no hosted attempt.

NEW5A authorized local implementation and proof of that exact protected pair.
The [class-grouping record](acceptance/class-grouping-2026-11.md) reconciles
#124's assignment criterion and records PHP/Python agreement on all 705 cases.
Reusable-class starts fall from 253 to 120 with identical per-shard counts.
A focused four-case control preserved all 12 assertions and reduced fresh
migrations from four to one. Its receipt and the inventory receipt both retain
source_dirty true and cleanup 0. The successor changes producer bytes; it is
unpublished and requires new independent immutable review, separate metadata-only
admission and a later hosted-attempt decision. DB1 startup and Containers1
cleanup remain unresolved. No issue closure or acceptance count changes.

The 19 closures use already merged bounded implementations. Independent review
confirmed that reviewed main `dc9f6cb` and accepted PR #151 head
`141ab9a74b87642a3762179722b238f70efe74d6` have the identical Git tree
`ba5372f6b7cb62d01c1ab97ddbf2f5d414cd3be5`. Run
[41001405242](https://github.com/RandomDevelopment/asic-testbench/actions/runs/41001405242),
attempt 1, passed all 53 jobs against base
`cbc7012f6649a4c07e8e1639d7de6eaf3446f6db`. Its verifier independently accepted
all 50 task shards and cleanup. This historical complete attempt supports those
unchanged feature scopes. The later main and approval failures remain failed;
no partial attempts or unmerged corrections supplied closure evidence.

Detailed criterion mappings and historical evidence are recorded in the
[foundation map](acceptance/foundation-2026-11.md),
[workflow and safety map](acceptance/workflows-2026-11.md),
[bench map](acceptance/bench-2026-11.md), and
[CI map](acceptance/ci-2026-11.md).
The [budget investigation](ci-budget-investigation.md) preserves both failed
main attempts and historical PR #151 success without combining evidence.

| Issue | Existing implementation PRs | Bounded acceptance scope | Correction or verification | Status |
| --- | --- | --- | --- | --- |
| [#7](https://github.com/RandomDevelopment/asic-testbench/issues/7) | [78](https://github.com/RandomDevelopment/asic-testbench/pull/78), [86](https://github.com/RandomDevelopment/asic-testbench/pull/86) | Canonical Laravel and isolated MariaDB foundation | Reconciled old proof hold; rejected evidence stays rejected. | [Closed with evidence](https://github.com/RandomDevelopment/asic-testbench/issues/7#issuecomment-6597364759) |
| [#8](https://github.com/RandomDevelopment/asic-testbench/issues/8) | [81](https://github.com/RandomDevelopment/asic-testbench/pull/81) | Core schema and migration lifecycle | Existing implementation; no migration change. | [Closed with evidence](https://github.com/RandomDevelopment/asic-testbench/issues/8#issuecomment-6597365648) |
| [#9](https://github.com/RandomDevelopment/asic-testbench/issues/9) | [81](https://github.com/RandomDevelopment/asic-testbench/pull/81) | Database queues, cache, sessions and locks | Existing coordination contracts accepted; ownership correction remains in this integration. | [Closed with evidence](https://github.com/RandomDevelopment/asic-testbench/issues/9#issuecomment-6597366468) |
| [#10](https://github.com/RandomDevelopment/asic-testbench/issues/10) | [79](https://github.com/RandomDevelopment/asic-testbench/pull/79) | Reproducible isolated containers | Retain current container-budget failure and historical acceptance. | [Closed with evidence](https://github.com/RandomDevelopment/asic-testbench/issues/10#issuecomment-6597367318) |
| [#11](https://github.com/RandomDevelopment/asic-testbench/issues/11) | [83](https://github.com/RandomDevelopment/asic-testbench/pull/83) | Livewire bench shell and navigation | Existing shell and 375px journey; no layout change. | [Closed with evidence](https://github.com/RandomDevelopment/asic-testbench/issues/11#issuecomment-6597368272) |
| [#12](https://github.com/RandomDevelopment/asic-testbench/issues/12) | [84](https://github.com/RandomDevelopment/asic-testbench/pull/84) | Authentication, recovery, authorization and audit | Fixed silent recovery confirmation mismatch. | Open; integration and required acceptance pending. |
| [#13](https://github.com/RandomDevelopment/asic-testbench/issues/13) | [85](https://github.com/RandomDevelopment/asic-testbench/pull/85) | Versioned selectable profiles | Added strict replay settings schema 3; preserved schemas 1 and 2 and false. | Open; integration and required acceptance pending. |
| [#14](https://github.com/RandomDevelopment/asic-testbench/issues/14) | [86](https://github.com/RandomDevelopment/asic-testbench/pull/86) | ci-fleet consuming contract | Measured failures; operator merged producer metadata, failed acceptance retained. | Open; integration and required acceptance pending. |
| [#15](https://github.com/RandomDevelopment/asic-testbench/issues/15) | [82](https://github.com/RandomDevelopment/asic-testbench/pull/82) | Repository quality gates | Batched linting with complete diagnostics and preserved failure. | Open; integration and required acceptance pending. |
| [#16](https://github.com/RandomDevelopment/asic-testbench/issues/16) | [87](https://github.com/RandomDevelopment/asic-testbench/pull/87) | Read-only typed replay agent | Existing shared client/handler coverage; no live compatibility claim. | [Closed with evidence](https://github.com/RandomDevelopment/asic-testbench/issues/16#issuecomment-6597369177) |
| [#17](https://github.com/RandomDevelopment/asic-testbench/issues/17) | [88](https://github.com/RandomDevelopment/asic-testbench/pull/88) | Bounded read-only discovery | Existing restart/partial/cancelled evidence; no assignment authority. | [Closed with evidence](https://github.com/RandomDevelopment/asic-testbench/issues/17#issuecomment-6597370042) |
| [#18](https://github.com/RandomDevelopment/asic-testbench/issues/18) | [89](https://github.com/RandomDevelopment/asic-testbench/pull/89) | Durable reviewed identity | Existing controller/chassis separation and conflict history. | [Closed with evidence](https://github.com/RandomDevelopment/asic-testbench/issues/18#issuecomment-6597371232) |
| [#19](https://github.com/RandomDevelopment/asic-testbench/issues/19) | [90](https://github.com/RandomDevelopment/asic-testbench/pull/90) | Timestamped identity and location history | Existing append-only observations and parser provenance. | [Closed with evidence](https://github.com/RandomDevelopment/asic-testbench/issues/19#issuecomment-6597372331) |
| [#20](https://github.com/RandomDevelopment/asic-testbench/issues/20) | [91](https://github.com/RandomDevelopment/asic-testbench/pull/91) | Attributed chassis facts | Existing unknown rating and attributed corrections. | [Closed with evidence](https://github.com/RandomDevelopment/asic-testbench/issues/20#issuecomment-6597373103) |
| [#21](https://github.com/RandomDevelopment/asic-testbench/issues/21) | [97](https://github.com/RandomDevelopment/asic-testbench/pull/97) | Duplicate detection and independent retests | Fixed transferred former controller blocking a replacement. | Open; integration and required acceptance pending. |
| [#22](https://github.com/RandomDevelopment/asic-testbench/issues/22) | [92](https://github.com/RandomDevelopment/asic-testbench/pull/92) | Paired leases and fencing | Fixed current ownership queries; retained unfinished-run protection. | Open; integration and required acceptance pending. |
| [#23](https://github.com/RandomDevelopment/asic-testbench/issues/23) | [95](https://github.com/RandomDevelopment/asic-testbench/pull/95) | Persisted workflow state | Existing frozen attempts and independent terminal states. | [Closed with evidence](https://github.com/RandomDevelopment/asic-testbench/issues/23#issuecomment-6597373919) |
| [#24](https://github.com/RandomDevelopment/asic-testbench/issues/24) | [96](https://github.com/RandomDevelopment/asic-testbench/pull/96) | Bounded restart-safe scheduler | Existing reconciliation, duplicate delivery and stale-worker rejection. | [Closed with evidence](https://github.com/RandomDevelopment/asic-testbench/issues/24#issuecomment-6597374679) |
| [#25](https://github.com/RandomDevelopment/asic-testbench/issues/25) | [101](https://github.com/RandomDevelopment/asic-testbench/pull/101) | Continuous healthy timing | Unchanged 63-sample default interval proof; controlled clocks. | [Closed with evidence](https://github.com/RandomDevelopment/asic-testbench/issues/25#issuecomment-6597375467) |
| [#26](https://github.com/RandomDevelopment/asic-testbench/issues/26) | [102](https://github.com/RandomDevelopment/asic-testbench/pull/102) | Traceable telemetry | Existing immutable raw/normalized sources and continuity checks. | [Closed with evidence](https://github.com/RandomDevelopment/asic-testbench/issues/26#issuecomment-6597376300) |
| [#27](https://github.com/RandomDevelopment/asic-testbench/issues/27) | [104](https://github.com/RandomDevelopment/asic-testbench/pull/104) | Deterministic evaluator | Batched saved-input reads; preserved hashes, order and frozen outcomes. | [Closed with evidence](https://github.com/RandomDevelopment/asic-testbench/issues/27#issuecomment-6597377126) |
| [#28](https://github.com/RandomDevelopment/asic-testbench/issues/28) | [103](https://github.com/RandomDevelopment/asic-testbench/pull/103) | Component evidence parser | Existing false/zero/missing/conflict behavior; reused schema setup. | [Closed with evidence](https://github.com/RandomDevelopment/asic-testbench/issues/28#issuecomment-6597378041) |
| [#29](https://github.com/RandomDevelopment/asic-testbench/issues/29) | [112](https://github.com/RandomDevelopment/asic-testbench/pull/112) | Independent final pause safety | Existing replay pause/readback independent of report/print failures. | [Closed with evidence](https://github.com/RandomDevelopment/asic-testbench/issues/29#issuecomment-6597378774) |
| [#36](https://github.com/RandomDevelopment/asic-testbench/issues/36) | [98](https://github.com/RandomDevelopment/asic-testbench/pull/98) | Exact-target operations | Existing authorization, expiry, action binding, preflight and replay readback. | [Closed with evidence](https://github.com/RandomDevelopment/asic-testbench/issues/36#issuecomment-6597379663) |
| [#107](https://github.com/RandomDevelopment/asic-testbench/issues/107) | [109](https://github.com/RandomDevelopment/asic-testbench/pull/109) | Bench setup, assignment and intake | Fixed replacement movement and preserved schema 2 and 3 profile choices. | Open; integration and required acceptance pending. |
| [#118](https://github.com/RandomDevelopment/asic-testbench/issues/118) | [119](https://github.com/RandomDevelopment/asic-testbench/pull/119) | Self-hosted helpers and temporary receipts | Reconciled actual accepted final-head run; current failures retained. | [Closed with evidence](https://github.com/RandomDevelopment/asic-testbench/issues/118#issuecomment-6597380697) |
| [#124](https://github.com/RandomDevelopment/asic-testbench/issues/124) | [125](https://github.com/RandomDevelopment/asic-testbench/pull/125) | Bounded database workloads | Retained 30 shards and dedicated proofs; NEW5A class grouping preserves counts and removes 133 repeated reusable-class initializations. Producer review and admission are complete. | Open; integration and complete acceptance pending. |
| [#129](https://github.com/RandomDevelopment/asic-testbench/issues/129) | [130](https://github.com/RandomDevelopment/asic-testbench/pull/130) | CI reductions and cancellation | Reconciled cancelled final head with later accepted implementation. | Open; integration and required acceptance pending. |

## Retained preparation history

The following records describe preparation before NEW decision 1A and the final
attempt above. Their original failures and source-cleanliness claims remain intact.

The new focused regressions have real failing and passing canonical results.
Their dirty-tree metadata is explicit in the maps. The 55-case database attempt
failed its existing 60-second browser-seed child limit, with cleanup 0; a diagnostic
attempt reproduced it. All 51 real safety histories completed by 56.38 seconds,
then export rendering exhausted the remaining time. Neither failed attempt is
accepted. A later SQL diagnostic reproduced the timeout and isolated repeated
fresh cancellation reads. The local application correction combines the token
and workflow-version read, preserving every checkpoint and strict comparison,
and rejects a deadline crossed during that read. Its five authority/deadline
cases and the unchanged 51-history seed passed, 6 tests and 243 assertions,
with cleanup 0. Exact provenance and retained failures are in the
[bench continuation](acceptance/bench-2026-11.md#local-browser-seed-continuation).
This correction is local and does not count as issue completion.
Local source commit `1282eabbb380cc858a5053c6d6fa6e5425133527` also passed the
46-case terminal-safety suite and focused 375-pixel browser journey, with cleanup
0. Their receipts retain source_dirty true because of an ignored Python cache
present at startup. Quality and static analysis passed after cache removal with
clean source metadata and cleanup 0. The browser command took 225 seconds locally;
it does not prove hosted budget headroom. The published integration head remains
`54e4d87`; the correction has not been pushed or independently accepted.
The corrected 3-case focused intake/profile run and 72-case application
run passed with cleanup 0. They do not replace complete hosted acceptance.

No visual layout or styling changed. No screenshot approval is needed for these
corrections. The supported profile choice query is covered through Livewire;
new UI design remains separately gated if requested later.

Issue #108 was assessed but is not substituted or counted. Its policy and adapter
link corrections are included, while the owner of PR #110 still needs to add the
policy/test links from the threat model and merge that document. No unrelated
live adapter is required to close that policy scope. Issue #6 remains reserved for
operator closure; capture and release/appliance gates remain separate.

Documentation changes accompany their implementation. Historical ADRs and
release records are preserved. Each closed row links its criterion-by-criterion issue comment. The remaining
rows require the integration to reach main with its own current-head/base
acceptance and producer approval.

The retained fleet assessment found no demonstrated Nov3 host cause or corrected
live condition and released no retry. The proposed bounded worker01 journal read
is unapproved. Native attempt 2 and the separately authorized worker02 read keep
their existing custody and ordering. No host action, new delegate, hosted CI run
or unchanged retry was started by this continuation. The next source step is to
review the local correction and inherit main's operator-merged metadata when
acceptance can proceed, then publish one consolidated final source/base for its
required complete acceptance. No issue closes before that source reaches main.

The subsequent local source checkpoint inherits main `25f70b6` without changing
the protected producer or application/test bytes. The [producer admission
record](acceptance/producer-admission-2026-11.md) distinguishes executable trust
selection from the documented requirement for complete approval-PR validation.
It quotes the exact unmet rule and prepares the final independent-review scope
and operator decision. No new acceptance is claimed and the 19/28 count is
unchanged.
