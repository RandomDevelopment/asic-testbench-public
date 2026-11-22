# Final source preparation and producer admission

## November 21 accepted-base reconciliation

PR #158 incorporates accepted PR #161 main
`e6b507171fcfdbaae8adc5b8182e65c9a91a13e2` and the subsequent accepted PR #169
main `c288f318cdacacacac0b3f19d7af127cbdb7407a`. It now also incorporates
accepted PR #184 main `69e91693bb12c7a954bf072c65c0e9c40d833216`.
All 51 protected inputs match this actual base, including its DHCP inputs,
dependencies, selection, 205-second shared payload allowance and 54-task plan.
The base itself is therefore the first matching trusted producer; it also
retains admitted timing producer `44111a8fa27181ce4c44090d1cbf26754ee618a3`.
PR #158 adds no allowlist entry or skip directive.

[Run 44926945632](https://github.com/RandomDevelopment/asic-testbench/actions/runs/44926945632)
passed all 57 Full CI jobs for PR #161. PR #169's
[run 44930712588](https://github.com/RandomDevelopment/asic-testbench/actions/runs/44930712588)
then passed all 54 shards, verification and the gate for the combined network
source. PR #184's
[run 44958867406](https://github.com/RandomDevelopment/asic-testbench/actions/runs/44958867406)
passed the same complete plan and cleanup verification for the timing fix.
PR #158's additional application changes still need complete validation
at their reconciled head and actual base before normal merge. The reviews and
focused evidence below remain reusable only for unchanged source and their
original scope. Earlier metadata exceptions do not authorize later candidates.

## November 5 integration

Current main is `9e040e1f6caf39354574d86d4fe4bf0c2b0ee8d4`, the normal merge
of [PR #160](https://github.com/RandomDevelopment/asic-testbench/pull/160).
The [security admission record](#november-5-security-patch-admission) below
records its exact exception and independent review. The current reconciliation
preserves reviewed application successor `afb41e4` and inherits main's exact
trust file. All executable and protected producer bytes are unchanged from
that successor. The actual base-first comparison selects admitted `bdf5064`,
and the changed paths still select 50 tasks and 53 total jobs. Final integration
acceptance is outstanding.

Earlier main was `fadfd5a245f70d0c9eb7172821cc59e365941890`. The operator merged
metadata-only [PR #159](https://github.com/RandomDevelopment/asic-testbench/pull/159)
at 01:21:36 UTC, adding independently reviewed immutable producer
`3ff6be7d350be41472bbda9e347d642ac7f5b5fd`. The approval run
[41774024527](https://github.com/RandomDevelopment/asic-testbench/actions/runs/41774024527),
attempt 1, remains failed. Its browser and container failures are retained in the
[incident record](../ci-budget-investigation.md#metadata-approval-attempt-and-november-5-reconciliation).

Published integration `44b4d4d` inherits main's exact trust file. Its protected producer,
application, test, dependency and workflow bytes equal `3ff6be7`; only inherited
trust metadata and updated documentation differ. The actual base-first producer
comparison selects that immutable revision. It does not use the proposed head's
metadata as authorization. The exact changed paths select all 50 tasks, with
planning, verification and the final reporter bringing the total to 53 jobs.

Independent review approved `c256ce8` against `25f70b6` for the application
integration. A later independent review approved the exact ten-file `3ff6be7`
commit against `676f982`, including its selector/verifier pair and regressions.
The source-review receipt SHA256 is
`042d19da94360388f85d6743fb7a3cfe560d6c4d7e4be2166a76f663f46fd648`.
These reviews and the original dirty/clean focused receipts retain their exact
scope. Neither review supplies hosted acceptance.

Nick's explicit November 5 full-send instruction directs reconciliation with the
merged metadata, justified required CI and normal merge after successful current
checks/reviews. Its immutable authority receipt has SHA256
`51fc46ed5993c6505f6b39a81a456e9fe2afa54698a3b75ece59d5a315c5edba`.
This supplies the current instruction to proceed despite the failed earlier
metadata validation. It does not waive final integration acceptance or change
the repository's general producer-approval process. No unchanged failed run is
retried, and no host recovery is inferred. Historical preparation-only and
leave-open instructions below describe earlier checkpoints.

## November 5 security patch admission

Run `42001555133`, attempt 1, tested `44b4d4d` against `fadfd5a` and failed
ten tasks plus both final gates. Its Security job found six advisories in three
locked Symfony 8.1.8 packages. The [local patch and focused evidence](../ci-budget-investigation.md#november-5-security-correction)
update those packages to 8.1.11. All other package records and toolchain versions
remain unchanged. The separately reviewed stopped-evidence setup correction
`b5f22d2` is preserved as the parent; its review does not cover this dependency
change.

`composer.lock` is in all three protected-path comparisons in the workflow.
The patched producer therefore does not equal `3ff6be7` or the vulnerable base.
At the original source checkpoint, the trust file, workflow, selector, verifier,
plan, budgets and cleanup scripts were unchanged and admission was pending.

The [current producer-approval rule](https://github.com/RandomDevelopment/asic-testbench/blob/fadfd5a245f70d0c9eb7172821cc59e365941890/docs/development/ci-gate.md#L215-L225)
requires separate immutable review and a metadata-only approval PR, then says:

> After that approval PR passes review and complete validation and merges,
> reconcile the producer PR with main.

An approval PR against base `fadfd5a` executes the existing producer and audits
the old lockfile. That exact lock has the six retained advisories. Adding the
patched producer's SHA only changes metadata and cannot fix its executing
security task. This is a concrete admission dependency, not a VM or fleet
prerequisite. A full metadata run cannot establish passing validation while
that inherited lock remains affected.

Independent MASTER review approved the exact immutable `bdf5064` lockfile/docs
diff without findings, receipt SHA256
`342dc2d94714eb5493ead15c11ecb3372dc084effeb875c3a90b1bcb49fa0701`.
Nick subsequently approved the exact one-time metadata-bootstrap exception,
authority SHA256 `d2b2aa42a08236b72fcb3eff8099b95c219444465633b3b43a7959def0037956`.
It binds only `bdf5064`, base `fadfd5a` and the one-line metadata patch with SHA256
`3bcd41490eca02f5f4f87fb9617675304b01eca2b656aa2e6e2eaa43ca6b8044`.
The immutable producer is published on `producer/symfony-bdf5064`.
Separate PR #160 added only that SHA at head
`2cece456604ad867c3ebb6013baa3b33532ee853`. Its explicit `[skip ci]` suppressed
the known-failing metadata validation. There were zero Actions runs at that head;
no passing full validation is claimed. Both existing app check runs completed
success, but the approval router's COMMENTED "Not approved" review is retained
and is not counted as approval.

[Independent MASTER metadata review](https://github.com/RandomDevelopment/asic-testbench/pull/160#issuecomment-6660951549)
approved the exact head/base and published producer availability without findings,
receipt SHA256 `9ceb1aba1a40437ebfea96bb300171e3e3e9d2ac220a8576e704fe07c35a3b35`.
Normal guarded merge produced `9e040e1f6caf39354574d86d4fe4bf0c2b0ee8d4`.
No protection, trust semantics, advisory handling or integration setting changed.
The independent technical review is not a submitted GitHub-account human approval.

The reconciled integration preserves the approved `afb41e4` descendant and
matches admitted `bdf5064` on every actual protected-path list. Earlier source
reviews and dirty/clean receipts retain their exact scope. This one-time exception
does not extend to final PR #158 acceptance: all 50 task shards, all 53 jobs,
current head/base, inventories, deadlines and cleanup must pass normally before
merge. The nine budget failures remain unresolved by the security patch; no
partial result or local audit replaces that final acceptance.

## November 3 checkpoint

This record first described the preparation hold before NEW decision 1A. The
operator later expressly permitted independent final review and one automatic
complete acceptance despite PR #157's unmet earlier validation condition.
[Independent review](https://github.com/RandomDevelopment/asic-testbench/pull/158#issuecomment-6600113288)
approved exact head `c256ce8d54853b0b9501d9b4c2e988cdd0ba6ef7` against base
`25f70b6b259b79dbdcfaa84c57dcb50be45f12ab`. The source was pushed once.
Run `41612143895`, attempt 1, then failed five tasks and verification/final gate.
See the [complete incident](../ci-budget-investigation.md#authorized-final-attempt-on-november-3).
The exception is consumed; it did not waive final acceptance. PR #158 remains
unmerged and the count remains 19/28. Earlier hold language below is historical.

## Original preparation record

The source preparation base is main
`25f70b6b259b79dbdcfaa84c57dcb50be45f12ab`. The local merge preserves application
correction `1282eabbb380cc858a5053c6d6fa6e5425133527` and documentation commit
`d697ee520981fba241d9e4a3b0de0868973f4122` as ancestors. It inherits the exact
trust metadata that Nick Foster merged through PR #157. It introduces no new
producer entry or protected producer change.

## Executable selection

At the immutable base, [the planning selection](https://github.com/RandomDevelopment/asic-testbench/blob/25f70b6b259b79dbdcfaa84c57dcb50be45f12ab/.github/workflows/ci-fleet-experimental.yml#L119-L156)
uses the base and its approved commit list, then finds the first exact match
over the protected paths. The matching producer is
`f8deb392f922e77f2942c7b19a3c63ee9999b677`. Every trust entry resolves to a full
commit. The candidate's trust file equals main's file; candidate metadata is
not used to authorize itself. Workers repeat the comparison. The
[final verifier setup](https://github.com/RandomDevelopment/asic-testbench/blob/25f70b6b259b79dbdcfaa84c57dcb50be45f12ab/.github/workflows/ci-fleet-experimental.yml#L291-L336)
extracts the selector, plan and verifier from the same matching producer.

Application and protected-input differences from main select the complete plan:
50 task shards, plus planning, verification and reporting. The verifier still
requires all selected jobs and receipts from one exact source/run/attempt with
successful cleanup, and checks current head/base and live refs before accepting.
It does not query the earlier approval PR's run. Thus an automatic workflow
could execute this changed candidate at this base; execution permission in the
selector is separate from the documented approval process and acceptance.

## Unmet documented condition

Main's [producer-approval process](https://github.com/RandomDevelopment/asic-testbench/blob/25f70b6b259b79dbdcfaa84c57dcb50be45f12ab/docs/development/ci-gate.md#L207-L222)
says:

> After that approval PR passes review and complete validation and merges,
> reconcile the producer PR with main. Its producer contents can then match
> the preapproved revision. Obtain fresh complete validation on that head.

Independent producer and metadata reviews exist, and the operator merged the
metadata. Complete approval validation does not exist:
[run 41588749524, attempt 1](https://github.com/RandomDevelopment/asic-testbench/actions/runs/41588749524)
remains failed at head `8ed83b8cdd39bbe97009dec4ef3e56a9632815a7`, base
`dc9f6cba4bc120e7d67e89ba755cee51978de199`. Ten task jobs, verification and the
final gate failed. The merge is metadata authorization, not passing evidence.

The local merge is source preparation only. No push or matrix has been started
from it. To proceed under the quoted process, retain complete approval
validation under a justified changed condition, or obtain an explicit operator
decision permitting one changed final application-head/current-base acceptance
despite this unmet earlier validation condition. Such a decision must name the
candidate/base and preserve the historical failure, final review, full
integration gate, cleanup and no-merge-before-acceptance requirements. The
coordinator has not inferred that exception from file presence or the merge.

No repository rule makes the unapproved worker01 journal proposal a source-code
prerequisite. Fleet diagnosis and native attempt 2/worker02 custody remain with
their existing owner. No host recovery, routing, capacity or deadline action is
part of this preparation.

## Review and retained evidence

The coordinator re-read the cancellation correction, its actual callers in
ExactTargets, ReplayMutations and Client, completion handling, and its five-case
regression. The callback still queries on every checkpoint, rejects a missing
joined row, compares token/version strictly in PHP, and checks the same deadline
before and after the query. It leaves authorization, target checks, leases,
independent commits and stopped evidence intact. The assertions execute outside
the service's exception handler, so a swallowed assertion cannot make the new
regression pass. No actionable source finding was identified in this self-review.
This is not the required final independent review.

Previous independent application review covered `90f25a9`; its ownership finding
was corrected in `362ea38`. The final independent review still needs to cover
the completed source/base diff, especially the later ownership regression and
`1282eab` cancellation correction. No new reviewer/delegate was started under
the current instruction. The exact checkpoint, diff and retained review reports
are prepared for an existing authorized reviewer; no reviewer verdict is claimed.

The [bench continuation](bench-2026-11.md#local-browser-seed-continuation) retains
the actual failing/passing tests and cleanup results. Focused seed, safety and
browser receipts remain `source_dirty: true`. The later quality and analysis
receipts remain clean at `1282eab`. Application/test bytes are unchanged by this
base reconciliation. No unchanged test rerun was used to replace dirty evidence.
No acceptance result exists for the new source/base checkpoint.

The [completion ledger](../completion-ledger.md) remains at 19 of 28 closed,
with nine selected issues open. No local merge, review packet or admission
decision closes an issue before its complete scope reaches main with required
acceptance.
