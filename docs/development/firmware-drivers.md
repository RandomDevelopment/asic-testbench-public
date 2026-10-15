# Firmware-driver contract

Issue #30 adds a working synthetic firmware path behind the existing exact-target executor. It implements accepted ADRs [0001](../adr/ADR-0001-laravel-owned-orchestration.md), [0002](../adr/ADR-0002-mariadb-backed-persisted-workflows.md), [0003](../adr/ADR-0003-exact-target-mutation-contracts.md), [0004](../adr/ADR-0004-typed-versioned-agent-apis.md), [0005](../adr/ADR-0005-replay-fixtures-for-offline-validation.md), [0006](../adr/ADR-0006-raw-evidence-and-normalized-facts.md), and [0011](../adr/ADR-0011-third-party-provenance-outside-executable-code.md). It adds no vendor tool, firmware bytes, transport, HTTP endpoint, migration, catalog, or hardware access.

## Versions and executable schemas

`App\Domain\FirmwarePlan` is the executable schema. It rejects missing and unknown fields, mutable identities, unsupported versions, command text, batch targets, unsupported transitions, missing provenance, and unapproved destinations. `App\Infrastructure\Firmware\Driver` defines `capabilities`, `plan`, `validate`, `dryRun`, `execute`, `reconcile`, and `verify`. `Session` supplies guarded synthetic reads, typed effects, and append-only evidence. Only `ReplaySession` connects those operations to persisted application state.

| Record | Version and required fields |
|---|---|
| Request | `firmware-driver-1.0`. `schema_version`, `model`, `control_board`, `source`, `destination`, `intermediate`, `configuration`. The execution envelope also requires the signed `exact-target-1.0` manifest and bounded deadline. |
| Capability | `firmware-driver-1.0`, driver `fake-firmware-1.0`. Exact source/destination versions, models, boards, credentials and physical preparation requirements, synthetic mode, null vendor-tool version, 10,000 ms maximum execution, read-only reconciliation, and `hardware_validated: false`. |
| Source | Exact `family`, `version`, `confidence: confirmed`, and `evidence`. This is a supplied synthetic detection assertion checked against the fresh source observation. It is not a production firmware classifier. |
| Destination and intermediate | `schema_version`, immutable `ref` and `sha256`, exact `family`, `distributor`, `version`, `source_class`, `model`, `control_board`, and `provenance`. Provenance requires `origin_ref`, `notices_ref`, positive `reviewed_by`, `policy: synthetic-only-1.0`, and `approved: true`. |
| Plan | `schema_version`, `driver_version`, complete `request`, and ordered `stages`. Validation regenerates the expected plan and compares canonical JSON. The signed target's keyed payload hash binds the entire plan, including intermediate, configuration, provenance, and stage order. |
| Stage | `schema_version`, allowlisted `stage`, `state`, `started_at_ms`, `finished_at_ms`, and `evidence`. A mutation is `applied`; readback stages are `verified`. Dry-run stages are `planned`, with zero timestamps and null evidence. An applied stage alone never proves transition success. |
| Result and error | `schema_version`, `driver_version`, `mode`, `state`, nullable allowlisted `code`, `no_effect`, `recovery`, `stages`, and `evidence`. Results are `planned`, `verified`, `blocked`, or `unknown`. Error messages and raw exceptions never enter evidence. |
| Recovery | `action` is `none`, `replan`, `reconcile`, or `manual_recovery`; `retryable` is always false. No automatic firmware retry exists. |
| Evidence | Immutable `ref`, lowercase SHA-256, `source_class: synthetic`, and exact `parser_version`. Stage events, effect markers, complete results, verification, and reconciliation use existing immutable `target_evidence` rows with content hashes. Read artifacts retain the actual canonical read document and upstream agent artifact reference. |

Unknown keys cannot supply a command, environment, arbitrary arguments, credential, URL, broad range, or second target. Pool configuration reuses the existing complete-list replacement schema and secret references. Settings reuse its allowlisted boolean schema and preserve `false`. The complete plan and pool data are encrypted at rest; public stage evidence contains only references and keyed configuration digests, never pool workers or credentials. The separate provenance references are identifiers, not download locations.

The target document's existing destination subset remains unchanged. The firmware-plan schema adds the family, distributor, provenance, intermediate, and configuration requirements inside its encrypted, integrity-bound payload. An older empty firmware payload still plans under the original target schema but execution remains `blocked/unsupported`. Existing non-firmware payloads and read-agent versions remain unchanged.

## Supported synthetic transitions

The fake capability set contains only model `S21`, board `synthetic-board`, distributor `synthetic`, source version `synthetic-1.0` for `stock`, `braiins`, or `vnish`, and destination `vnish/synthetic-2.0`. Braiins requires an explicitly approved `stock/synthetic-stock-1.0` intermediate manifest. Other combinations block. These labels declare software test cases, not supported miner or vendor releases.

The direct path has these stages:

```text
detect_source
validate_compatibility
install_destination
rediscover_destination
verify_destination
pool_replace
settings_apply
verify_configuration
```

The Braiins path inserts `restore_stock`, `rediscover_stock`, and `verify_stock` before destination installation. Each required intermediate readback must pass before the next mutation. Rediscovery is one immediate synthetic read under the original deadline. Real disappearance/reappearance polling, delayed boots, and captured detection evidence belong to #31, #32, and #39.

`FirmwareTransitions::plan($actor, $runId, $request, $uuidV4Key)` generates a plan without executing it, then uses `ExactTargets::plan` to authorize and freeze it. This requires reviewed persisted identity, workflow approval, replay-mutation capability, valid paired leases, exact destination identity, and the existing thirty-second manifest expiry. Synthetic source setup is explicit and never overwrites existing firmware evidence.

`ExactTargets::execute($manifestId)` or an existing scheduled `firmware` action dispatches `ReplayFirmware`. The executor keeps the original signature, actor capability, immediate issue #16 identity preflight, fencing, cancellation, original job deadline, exclusive attempt, and duplicate behavior. `ReplaySession` authenticates the same signed target and plan, rechecks authorization and leases before every synthetic mutation, compares fresh identity and prior state under the paired lease guard, and atomically saves the synthetic effect with an immutable effect marker. No discovery scope becomes a mutation target.

After a firmware stage, the driver compares fresh MAC, model, serial and controller evidence, destination family/version, distributor, board, and synthetic artifact identity. A new single IPv4 location may match after rediscovery only when the retained identity matches. The immutable source expectations remain in the original signed target. Pool and settings stages run only after destination verification and require final keyed-digest readback. The outer executor independently re-reads the destination and validates the `replay-firmware-1.0` receipt, `fake-firmware-1.0` result, and complete ordered stage list. A receipt alone is insufficient.

The existing scheduler records a verified fake effect without advancing the workflow, declaring a test PASS, resuming mining, or completing final pause. Those decisions remain with their owning issues.

Subsequent resume, pause, and configuration plans must use the proven destination firmware rather than the original source observation. `ReplayFirmware::currentExpected(\stdClass $run, array $canonical): array` supplies this narrow bridge to both `ExactTargets::plan` and `ExactTargets::guard`. It changes only `firmware_family` and `firmware_version`. Canonical reviewed MAC, model, serial/controller identity, IP, site/slot ownership, and the frozen workflow target remain unchanged. The original `miner_observations`, target snapshot, signed firmware source, and earlier results remain historical records.

The helper considers only the latest committed `verified` firmware attempt in the same run. It checks the manifest signature and row identity, encrypted-plan digest, approved destination, run/miner/chassis/controller/site/slot ownership, pinned receipt/result versions and complete stage sequence, and the matching hash-protected mutation and firmware-verification events. The retained destination read and its upstream typed observation must belong to that workflow, have the expected operations/parser versions and content hashes, fall within the recorded attempt's SQL timestamp precision, match the canonical target, and prove destination firmware and configuration readback. Missing or damaged proof blocks planning or guarding instead of silently reverting to the source version. If no qualified verified attempt exists, the canonical source expectation stays unchanged. Historical timestamp comparisons use enclosing seconds because legacy SQL bindings can discard milliseconds. This tolerance applies only to retained proof; it does not relax any new action's deadline or freshness bound.

A new control action still requires fresh authorization, current workflow version, valid paired fences, expiry/deadline checks, and its own immediate typed preflight and post-operation readback. A source-version plan frozen before firmware verification remains stale and cannot authorize a later write. A swapped live target remains mismatched; the proof never overwrites live identity. Read-only reconciliation of an unknown attempt cannot supply this bridge or clear any unknown blocker. Evaluation still blocks without the separately approved profile/configuration binding required by issue #104; this bridge does not decide PASS.

## Dry run and recovery

`FirmwareTransitions::dryRun($request)` validates the same request and returns every planned stage with `mode: dry-run`, `state: planned`, `no_effect: true`, and no observed evidence. It does not read, write, create a target attempt, or claim target verification. Tests can use `FakeDriver` with an in-memory session. Ordinary application replay uses persisted `ReplaySession` state and the same driver logic.

A failure before an effect is `blocked` with no-effect proof and a fresh-plan requirement. Interruption, cancellation, timeout, wrong destination, missing readback, or an ambiguous failure after an effect is `unknown` and requires reconciliation. The driver checks cancellation and the deadline again after recording the final stage, before returning `verified`. A timeout or cancellation during that record retains the completed stages and evidence with `no_effect: false`. Effects survive later cancellation, readback failure, or lease loss. Duplicate execution returns the immutable attempt result without another effect. An expired running attempt uses existing `interrupted/unknown` recovery.

`FirmwareTransitions::reconcile($actor, $manifestId)` requires fresh workflow/replay authorization and an existing unknown attempt. It verifies the original signed plan, performs bounded read-only observations even after the old target expires, and appends the observed result with its actor and historical attempt. Repeated reconciliation adds observations and never repeats a mutation. A matching destination and configuration produces an observed `verified` result. Partial stock state, wrong identity/destination/configuration, unreachable state, timeout, or cancellation produces `unknown` with `manual_recovery`.

Reconciliation does not rewrite the immutable original attempt, extend old authorization, clear unresolved blockers, or grant another write. The original target and scheduler recovery semantics remain authoritative. An operator must review the retained unknown outcome through the later recovery workflow. Do not delete evidence, force-clear attempts, or blindly retry firmware. Reverting this implementation restores firmware execution rejection; retain all existing exact-target tables and evidence.

## Downstream ownership and evidence gaps

| Issue | Owns |
|---|---|
| #31 and #32 | Source-backed stock/family/branding signatures, confidence, and classifier versions. |
| #33 | Profile catalog selection, reviewed admission, revocation, and user-supplied artifact intake. |
| #34 and #35 | HashCore and Braiins adapter metadata, fixed argument generation, replay parsers, pinned tool versions, and separately authorized future tool acquisition. |
| #37 | Verification of actual artifact bytes at intake, storage, staging, and use, including required signatures. This fake uses synthetic digest identities and never claims to verify a firmware file. |
| #38 | Full transition-log storage, retention/access policy, raw stdout/stderr, diagnostic bundles, and operator timeline. This issue reuses exact-target evidence without creating that subsystem. |
| #39 | Real bounded reboot/reachability/rediscovery, captured post-transition capabilities, and operator recovery decisions. |
| #40 | Reviewed captured transition fixtures and compatibility evidence. |

All 19 existing corpus fixtures remain synthetic. The new in-memory contract scenarios are synthetic too. No source-backed firmware compatibility, vendor-tool compatibility, real artifact admission, physical recovery, or hardware behavior is proved. There are no downloaded or executed vendor binaries and no live fallback. A future hardware run requires the separate [hardware-in-the-loop authorization](../operations/hardware-in-the-loop.md), approved exact tool/artifact versions and hashes, reviewed captures, a dedicated exact target, valid fences, a bounded window, an on-site recovery owner, and separately verified final safety state.

## Validation

The test-first commit is `716ded9`. Before implementation, the new versioned plan failed at the existing typed payload boundary with `WorkflowFailure: invalid_payload`, exit 2. A stale supplemental launcher failure and missing-class test-loading failure are runtime/setup evidence, not behavior proof.

Canonical commands:

```sh
./scripts/testing/run.sh unit --filter 'FirmwareDriverTest|FirmwarePayloadTest|TargetManifestTest|MinerAgentContractTest'
./scripts/testing/run.sh database --filter 'FirmwareTransitionTest|ExactTargetTest'
./scripts/testing/run.sh test
./scripts/testing/run.sh format
./scripts/testing/run.sh analyse
./scripts/testing/run.sh policy
./scripts/testing/run.sh security
python3 tests/scripts/validate-fixtures.py
python3 scripts/validate-adrs.py
```

The database suite includes signed source/destination retention, hashes, stock intermediates, scheduled fake execution, duplicate delivery, old empty-plan rejection, stale authorization/fences, identity mismatch, receipt version/result rejection, destination mismatch, timeout, interruption, cancellation, unknown outcomes, and repeated read-only reconciliation without clearing blockers. Additional database regressions cover verified firmware followed by new resume/pause, unchanged source history, stale source-version plans, foreign/unexecuted/damaged proof, and swapped live targets. The conditional independent-safety regression skips explicitly only when `App\Application\TerminalSafety` is absent on this main-based branch. After integration it must execute: abort freezes ABORTED, independent safety proves `verified_stopped` from three fresh owned/hash-checked sources, and neither duplicate safety nor final pause repeats firmware. This branch does not include the root-owned safety implementation or its read-guard changes. Run these checks on PHP 8.5 with disposable MariaDB before accepting persistence/concurrency claims. Supplemental PHP 8.4 pure tests do not prove MariaDB, browser, container lifecycle, or hardware behavior.
