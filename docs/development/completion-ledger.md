# Selected issue completion ledger

Initial state: 55 open issues, excluding PRs. Selected target: 28 issues, unchanged
from the request. Refreshed main was
`dc9f6cba4bc120e7d67e89ba755cee51978de199`. Initial open PR #110 remains separately
owned. No issue is counted closed before its bounded scope is on main and its
required evidence and approvals exist.

Current status: 0 selected issues closed by this run. Application corrections and
the separately reviewed producer are awaiting integration acceptance. Metadata-only
[approval PR #157](https://github.com/RandomDevelopment/asic-testbench/pull/157)
adds immutable producer `f8deb392f922e77f2942c7b19a3c63ee9999b677`; it does not
close an issue or validate the integration by itself.

Detailed criterion mappings and historical evidence are recorded in the
[foundation map](acceptance/foundation-2026-11.md),
[workflow and safety map](acceptance/workflows-2026-11.md),
[bench map](acceptance/bench-2026-11.md), and
[CI map](acceptance/ci-2026-11.md).
The [budget investigation](ci-budget-investigation.md) preserves both failed
main attempts and historical PR #151 success without combining evidence.

| Issue | Existing implementation PRs | Bounded acceptance scope | Correction or verification; closure pending |
| --- | --- | --- | --- |
| [#7](https://github.com/RandomDevelopment/asic-testbench/issues/7) | [78](https://github.com/RandomDevelopment/asic-testbench/pull/78), [86](https://github.com/RandomDevelopment/asic-testbench/pull/86) | Canonical Laravel and isolated MariaDB foundation | Reconciled old proof hold; rejected evidence stays rejected. |
| [#8](https://github.com/RandomDevelopment/asic-testbench/issues/8) | [81](https://github.com/RandomDevelopment/asic-testbench/pull/81) | Core schema and migration lifecycle | Existing implementation; no migration change. |
| [#9](https://github.com/RandomDevelopment/asic-testbench/issues/9) | [81](https://github.com/RandomDevelopment/asic-testbench/pull/81) | Database queues, cache, sessions and locks | Existing coordination contracts; ownership correction integrated. |
| [#10](https://github.com/RandomDevelopment/asic-testbench/issues/10) | [79](https://github.com/RandomDevelopment/asic-testbench/pull/79) | Reproducible isolated containers | Retain current container-budget failure and historical acceptance. |
| [#11](https://github.com/RandomDevelopment/asic-testbench/issues/11) | [83](https://github.com/RandomDevelopment/asic-testbench/pull/83) | Livewire bench shell and navigation | Existing shell and 375px journey; no layout change. |
| [#12](https://github.com/RandomDevelopment/asic-testbench/issues/12) | [84](https://github.com/RandomDevelopment/asic-testbench/pull/84) | Authentication, recovery, authorization and audit | Fixed silent recovery confirmation mismatch. |
| [#13](https://github.com/RandomDevelopment/asic-testbench/issues/13) | [85](https://github.com/RandomDevelopment/asic-testbench/pull/85) | Versioned selectable profiles | Added strict replay settings schema 3; preserved schemas 1 and 2 and false. |
| [#14](https://github.com/RandomDevelopment/asic-testbench/issues/14) | [86](https://github.com/RandomDevelopment/asic-testbench/pull/86) | ci-fleet consuming contract | Measured failures; producer approval and final acceptance pending. |
| [#15](https://github.com/RandomDevelopment/asic-testbench/issues/15) | [82](https://github.com/RandomDevelopment/asic-testbench/pull/82) | Repository quality gates | Batched linting with complete diagnostics and preserved failure. |
| [#16](https://github.com/RandomDevelopment/asic-testbench/issues/16) | [87](https://github.com/RandomDevelopment/asic-testbench/pull/87) | Read-only typed replay agent | Existing shared client/handler coverage; no live compatibility claim. |
| [#17](https://github.com/RandomDevelopment/asic-testbench/issues/17) | [88](https://github.com/RandomDevelopment/asic-testbench/pull/88) | Bounded read-only discovery | Existing restart/partial/cancelled evidence; no assignment authority. |
| [#18](https://github.com/RandomDevelopment/asic-testbench/issues/18) | [89](https://github.com/RandomDevelopment/asic-testbench/pull/89) | Durable reviewed identity | Existing controller/chassis separation and conflict history. |
| [#19](https://github.com/RandomDevelopment/asic-testbench/issues/19) | [90](https://github.com/RandomDevelopment/asic-testbench/pull/90) | Timestamped identity and location history | Existing append-only observations and parser provenance. |
| [#20](https://github.com/RandomDevelopment/asic-testbench/issues/20) | [91](https://github.com/RandomDevelopment/asic-testbench/pull/91) | Attributed chassis facts | Existing unknown rating and attributed corrections. |
| [#21](https://github.com/RandomDevelopment/asic-testbench/issues/21) | [97](https://github.com/RandomDevelopment/asic-testbench/pull/97) | Duplicate detection and independent retests | Fixed transferred former controller blocking a replacement. |
| [#22](https://github.com/RandomDevelopment/asic-testbench/issues/22) | [92](https://github.com/RandomDevelopment/asic-testbench/pull/92) | Paired leases and fencing | Fixed current ownership queries; retained unfinished-run protection. |
| [#23](https://github.com/RandomDevelopment/asic-testbench/issues/23) | [95](https://github.com/RandomDevelopment/asic-testbench/pull/95) | Persisted workflow state | Existing frozen attempts and independent terminal states. |
| [#24](https://github.com/RandomDevelopment/asic-testbench/issues/24) | [96](https://github.com/RandomDevelopment/asic-testbench/pull/96) | Bounded restart-safe scheduler | Existing reconciliation, duplicate delivery and stale-worker rejection. |
| [#25](https://github.com/RandomDevelopment/asic-testbench/issues/25) | [101](https://github.com/RandomDevelopment/asic-testbench/pull/101) | Continuous healthy timing | Unchanged 63-sample default interval proof; controlled clocks. |
| [#26](https://github.com/RandomDevelopment/asic-testbench/issues/26) | [102](https://github.com/RandomDevelopment/asic-testbench/pull/102) | Traceable telemetry | Existing immutable raw/normalized sources and continuity checks. |
| [#27](https://github.com/RandomDevelopment/asic-testbench/issues/27) | [104](https://github.com/RandomDevelopment/asic-testbench/pull/104) | Deterministic evaluator | Batched saved-input reads; preserved hashes, order and frozen outcomes. |
| [#28](https://github.com/RandomDevelopment/asic-testbench/issues/28) | [103](https://github.com/RandomDevelopment/asic-testbench/pull/103) | Component evidence parser | Existing false/zero/missing/conflict behavior; reused schema setup. |
| [#29](https://github.com/RandomDevelopment/asic-testbench/issues/29) | [112](https://github.com/RandomDevelopment/asic-testbench/pull/112) | Independent final pause safety | Existing replay pause/readback independent of report/print failures. |
| [#36](https://github.com/RandomDevelopment/asic-testbench/issues/36) | [98](https://github.com/RandomDevelopment/asic-testbench/pull/98) | Exact-target operations | Existing authorization, expiry, action binding, preflight and replay readback. |
| [#107](https://github.com/RandomDevelopment/asic-testbench/issues/107) | [109](https://github.com/RandomDevelopment/asic-testbench/pull/109) | Bench setup, assignment and intake | Fixed replacement movement and preserved schema 2 and 3 profile choices. |
| [#118](https://github.com/RandomDevelopment/asic-testbench/issues/118) | [119](https://github.com/RandomDevelopment/asic-testbench/pull/119) | Self-hosted helpers and temporary receipts | Reconciled actual accepted final-head run; current failures retained. |
| [#124](https://github.com/RandomDevelopment/asic-testbench/issues/124) | [125](https://github.com/RandomDevelopment/asic-testbench/pull/125) | Bounded database workloads | Retained 30 shards; dedicated unchanged interval proof after measurement. |
| [#129](https://github.com/RandomDevelopment/asic-testbench/issues/129) | [130](https://github.com/RandomDevelopment/asic-testbench/pull/130) | CI reductions and cancellation | Reconciled cancelled final head with later accepted implementation. |

The new focused regressions have real failing and passing canonical results.
Their dirty-tree metadata is explicit in the maps. The 55-case database attempt
failed its existing 60-second browser-seed child limit, with cleanup 0; a diagnostic
attempt reproduced it. All 51 real safety histories completed by 56.38 seconds,
then export rendering exhausted the remaining time. Neither failed attempt is
accepted. The corrected 3-case focused intake/profile run and 72-case application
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
release records are preserved. The final completion entry must name the actual
accepted source/base, run/attempt, cleanup, review and merge evidence before
changing any row to closed.
