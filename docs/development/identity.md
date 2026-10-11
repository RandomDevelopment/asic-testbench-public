# Durable miner identity

Issue [#18](https://github.com/RandomDevelopment/asic-testbench/issues/18) implements `identity-1.1` matching and operator resolution under [ADR-0007](../adr/ADR-0007-separate-miner-chassis-controller-location-identity.md).

Miner, chassis, and controller identifiers are separate application-generated ULIDs. Discovery addresses never participate in matching. Valid hexadecimal MAC forms normalize to lowercase colon-separated values; synthetic fixture identifiers remain explicitly synthetic. Serial and controller values remain case-sensitive. Last-known component links preserve previous values when a new observation lacks them. The original nullable observation remains unchanged, so unknown current evidence is distinguishable from a last-known fact.

Matching requires at least two agreeing identifiers among MAC, serial, and controller to select a known miner automatically. A changed known identifier or model produces `conflicting`. Identifiers pointing to multiple miners also conflict. A new record requires two identifiers with no current or historical match. Retired identifier hits require review and remain candidates even when a newer record matches those reused identifiers. Weaker or absent evidence is `ambiguous`, even if one identifier suggests a miner. Every outcome retains versioned rules, reasoning, candidate IDs, original discovery observation, actor, and time.

An authorized operator resolves ambiguity using physical evidence and a recorded reason. The operator must select a structured correction, controller replacement or transfer, or separate physical miner, alongside the reason. The selection is retained on the immutable decision. A correction retains the current canonical controller, even when its reported identifier changes. A serial-only replacement creates a new controller relationship. Resolution either attributes the observation to an existing miner or creates a separate miner. It appends a decision that supersedes the unresolved decision. It never merges or deletes equipment records. A controller replacement on an existing miner creates a new controller relationship while retaining its chassis. Learning a previously unknown controller identifier enriches the existing canonical controller; it does not imply replacement. Reinstalling or transferring a previously observed controller reuses its canonical identity across miners when its identifier matches exactly one retained controller. Multiple retained controller matches require corrected evidence rather than an arbitrary choice. A separate physical miner receives separate component identities even when identifiers are reused. Accepted last-known model facts also update the inventory summary. An unknown first observation preserves a legacy miner summary model. A stale resolution or changed browser selection fails validation. Reviewing a candidate clears the prior miner selection and physical-evidence reason. No identity decision grants permission to mutate a miner.

The single registry row serializes identity matching, record creation, and resolution in a MariaDB transaction. Concurrent review of the same candidate returns its committed decision. A failed transaction leaves neither partial components nor a partial decision. Decision and component-link tables reject updates/deletes. Database insertion sequences determine current decisions and links independently of ULID timestamps. The backdated-approval regression failed with exit 1 before this correction. Timestamps and original links remain available for issue #19's history view.

The Inventory page shows discovery candidates, matching outcomes, review controls, and recorded miners. Discovery candidates show the most recent 50 records. Miner selection and inventory include all retained miners, so older records remain available for resolution and history. Matching considers current links and retained historical identifiers.

The test-first commit contains `IdentityMatcherTest` and `MinerIdentityTest`. Before implementation, the standalone matcher tests exited 2 because `IdentityMatcher` was absent. After implementation they passed with two tests and seven assertions. This host PHP 8.4 check is separate from canonical PHP 8.5/MariaDB validation. Fake identity observations exist only in database tests, with synthetic evidence hashes and parser versions; they claim no hardware compatibility.

```sh
./scripts/testing/run.sh unit --filter IdentityMatcherTest
./scripts/testing/run.sh database --filter MinerIdentityTest
./scripts/testing/run.sh test
./scripts/testing/run.sh browser
./scripts/testing/run.sh format
./scripts/testing/run.sh analyse
```

This completes identity intake, not prior-test detection. Issue #21 depends on test-run persistence from issue #23. Historical identifier presentation is issue #19; attributable chassis facts are issue #20. Hardware matching still requires separately authorized captured fixtures and physical validation.
