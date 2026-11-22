# ASIC Testbench Roadmap

## Current status

Reconciled on 2026-11-03 against `main` at `dc9f6cba4bc120e7d67e89ba755cee51978de199`, merged implementation PRs, and the 55 open GitHub issues. The [selected completion ledger](docs/development/completion-ledger.md) records the 28-issue target, current corrections, acceptance evidence and remaining gates. A checked item means its bounded implementation is merged. It does not mean hardware compatibility or release acceptance. Many implementation issues remain open after their PRs merged, so issue state alone does not determine completion.

Phases 1 and 2 are merged. Their miner-agent, discovery, identity, and mutation paths use synthetic replay. Phase 3 is merged, including workflow, scheduling, timing, telemetry, component evidence, evaluation, and independent terminal pause in [PR #112](https://github.com/RandomDevelopment/asic-testbench/pull/112). These remain replay implementations; physical stopped-state verification is unproven.

The firmware interface, profile-selected artifact catalog, synthetic HashCore/Braiins adapters, immutable transition evidence, and bounded post-transition readback are merged together in [PR #111](https://github.com/RandomDevelopment/asic-testbench/pull/111). Frozen report schemas, text exports and PDF exports are merged in [PR #113](https://github.com/RandomDevelopment/asic-testbench/pull/113), [#115](https://github.com/RandomDevelopment/asic-testbench/pull/115) and [#116](https://github.com/RandomDevelopment/asic-testbench/pull/116). Attributed corrections and report history are implemented in [PR #117](https://github.com/RandomDevelopment/asic-testbench/pull/117). Direct IPP/replay printer setup, exact-PDF submission, completion tracking, authorized reprints and recovery are merged in PR #151. Physical compatibility and candidate-wide acceptance remain separate work.

The stock Bitmain [read-only evidence parser](docs/development/stock-firmware-detection.md) and synthetic golden tests are merged in [PR #134](https://github.com/RandomDevelopment/asic-testbench/pull/134). Issue #31 remains open for reviewed captures and compatibility evidence. Saved-evidence family/distributor classification and advisory intake/profile-plan review from [issue #32](https://github.com/RandomDevelopment/asic-testbench/issues/32) are merged in [PR #137](https://github.com/RandomDevelopment/asic-testbench/pull/137). The merged implementation extends the replay-only firmware pipeline in #30, #33, #34, #35, #37, #38, and #39. Its [24-case replay inventory](docs/development/firmware-replay.md) also covers the remaining evidence contracts in #31, #32, and #40, whose capture-dependent acceptance work remains open. Live adapters, source-backed compatibility, firmware operations, printing, and appliance publication still require their own work and authorization.

Replay bench setup and intake are merged through [issue #107](https://github.com/RandomDevelopment/asic-testbench/issues/107) and [PR #109](https://github.com/RandomDevelopment/asic-testbench/pull/109). The standalone destination-admission policy is implemented for [issue #108](https://github.com/RandomDevelopment/asic-testbench/issues/108). Live transport enforcement and threat-model linkage remain open.

The PHP 8.5.12 runtime security update is merged in [PR #136](https://github.com/RandomDevelopment/asic-testbench/pull/136). The CI migration, database workload bounds, and duplicate-run reduction are merged through [PR #119](https://github.com/RandomDevelopment/asic-testbench/pull/119), [#125](https://github.com/RandomDevelopment/asic-testbench/pull/125), and [#130](https://github.com/RandomDevelopment/asic-testbench/pull/130). Bounded CI evidence refresh and cleanup failure reporting are merged in [PR #138](https://github.com/RandomDevelopment/asic-testbench/pull/138), with separate producer approval in [PR #139](https://github.com/RandomDevelopment/asic-testbench/pull/139). Their issues remain open. The threat-model draft is under review in [PR #110](https://github.com/RandomDevelopment/asic-testbench/pull/110); the Phase 7 review and appliance gates remain pending.

## Phase 0: Planning

- [x] Approve the ASIC Testbench name and `RandomDevelopment/asic-testbench` repository.
- [x] Select The Unlicense for the project's original source code.
- [x] Document HashCore Toolkit packaging, version pinning, hashing, provenance, and third-party status.
- [x] Document Braiins Toolbox packaging, version pinning, hashing, provenance, and third-party status.
- [x] Define one multi-purpose application with MegaMiner, Random Development, and generic/custom configuration profiles.
- [x] Document the current physical test workflow.
- [x] Inventory existing scripts, reports, database rows, captured responses, logs, and other previous work — Issue #4 was explicitly waived/not planned; no sanitizer or security verification is claimed.
- [x] Prepare safe replay samples from previous miner logs and reports — Issue #5 replay work is complete.
- [x] Write the initial architecture decision records, accepted by Nick Foster on 2026-10-03 and merged via PR #73. Issue #6 remains open for operator closure.

## Architecture decision status

The [ADR index](docs/adr/index.md) contains eleven separate ADRs. Every record is `Accepted` by Nick Foster on 2026-10-03, with [recorded provenance](docs/adr/acceptance-2026-10-03.json). [PR #73](https://github.com/RandomDevelopment/asic-testbench/pull/73) was merged by Nickfost on `2026-10-04T01:18:06Z` as commit `819ef06974ff0e11998f99d09c735fc76b32b8dc`. Issue #6 remains open for operator closure. Issue #4 is explicitly waived/not planned after operator review, with no sanitizer or security verification claimed; PR #71 was closed without merging. Issue #5 is closed and its replay-fixture work is complete.

## Phase 1: Application Foundation

- [x] Create the Laravel application. Issue #7, [PR #78](https://github.com/RandomDevelopment/asic-testbench/pull/78).
- [x] Add MariaDB migrations. Issue #8, [PR #81](https://github.com/RandomDevelopment/asic-testbench/pull/81).
- [x] Add database-backed queues, cache, and locks. Issue #9, [PR #81](https://github.com/RandomDevelopment/asic-testbench/pull/81).
- [x] Create Docker development and production environments. Issue #10, [PR #79](https://github.com/RandomDevelopment/asic-testbench/pull/79).
- [x] Add Livewire application shell. Issue #11, [PR #83](https://github.com/RandomDevelopment/asic-testbench/pull/83).
- [x] Implement users and authentication. Issue #12, [PR #84](https://github.com/RandomDevelopment/asic-testbench/pull/84).
- [x] Implement selectable MegaMiner, Random Development, and generic/custom configuration profiles. Issue #13, [PR #85](https://github.com/RandomDevelopment/asic-testbench/pull/85).
- [x] Integrate the project with ci-fleet. Issue #14, [PR #86](https://github.com/RandomDevelopment/asic-testbench/pull/86).
- [x] Add formatting, static analysis, and unit-test jobs. Issue #15, [PR #82](https://github.com/RandomDevelopment/asic-testbench/pull/82).

This phase is bounded by ADR-0001, ADR-0002, and ADR-0004: Laravel owns orchestration, MariaDB owns persisted workflow state, and internal agents use typed versioned APIs.

## Phase 2: Miner Identity

- [x] Create the read-only miner-agent contract and replay service for the future ASIC.rs adapter. Issue #16, [PR #87](https://github.com/RandomDevelopment/asic-testbench/pull/87).
- [x] Implement discovery. Issue #17, [PR #88](https://github.com/RandomDevelopment/asic-testbench/pull/88).
- [x] Implement miner identity records. Issue #18, [PR #89](https://github.com/RandomDevelopment/asic-testbench/pull/89).
- [x] Track MAC, serial, model, board, firmware, and IP history. Issue #19, [PR #90](https://github.com/RandomDevelopment/asic-testbench/pull/90).
- [x] Add owner and sticker-rating records. Issue #20, [PR #91](https://github.com/RandomDevelopment/asic-testbench/pull/91).
- [x] Add duplicate and prior-test detection. Issue #21, [PR #97](https://github.com/RandomDevelopment/asic-testbench/pull/97).
- [x] Add per-MAC and per-slot locks. Issue #22, [PR #92](https://github.com/RandomDevelopment/asic-testbench/pull/92).

This phase is bounded by ADR-0003 and ADR-0007: mutations require exact-target identity, and miner, chassis, controller, and location identities remain separate historical records.

## Phase 3: Test Workflow

- [x] Implement persisted workflow states. Issue #23, [PR #95](https://github.com/RandomDevelopment/asic-testbench/pull/95).
- [x] Implement bounded, restart-safe workflow jobs. Issue #24, [PR #96](https://github.com/RandomDevelopment/asic-testbench/pull/96).
- [x] Add stabilization and timed test profiles. Issue #25, [PR #101](https://github.com/RandomDevelopment/asic-testbench/pull/101).
- [x] Save periodic telemetry samples. Issue #26, [PR #102](https://github.com/RandomDevelopment/asic-testbench/pull/102).
- [x] Detect startup and runtime failures. Issue #27, [PR #104](https://github.com/RandomDevelopment/asic-testbench/pull/104).
- [x] Extract board, chain, chip, fan, and temperature evidence. Issue #28, [PR #103](https://github.com/RandomDevelopment/asic-testbench/pull/103).
- [x] Implement terminal pause verification. Issue #29, [PR #112](https://github.com/RandomDevelopment/asic-testbench/pull/112).

This phase is bounded by ADR-0008 and ADR-0010: evaluation is profile-versioned and deterministic, while final pause is an independent persisted safety workflow.

## Phase 4: Firmware Drivers

- [x] Define the firmware-driver interface. Issue #30, merged in PR #111.
- [ ] Implement stock Bitmain detection. Issue #31's read-only parser and synthetic tests are merged in [PR #134](https://github.com/RandomDevelopment/asic-testbench/pull/134); reviewed captures and production compatibility remain unverified.
- [ ] Detect MegaMiner VNish, other VNish distributions, Braiins OS, LuxOS, and unknown firmware without guessing. Issue #32's [saved-evidence classification](docs/development/firmware-classification.md) and intake/profile-plan review are merged in PR #137; reviewed captures and production compatibility remain unverified.
- [x] Implement a profile-selected firmware catalog with user-supplied firmware support. Issue #33, merged in PR #111.
- [x] Implement the HashCore Toolkit Linux adapter. Issue #34, synthetic adapter merged in PR #111.
- [x] Implement the Braiins Toolbox restore adapter. Issue #35, synthetic adapter merged in PR #111.
- [x] Add exact target manifests. Issue #36, [PR #98](https://github.com/RandomDevelopment/asic-testbench/pull/98).
- [x] Add image version and hash verification. Issue #37, merged in PR #111.
- [x] Add transition logs and result artifacts. Issue #38, merged in PR #111.
- [x] Add post-transition identity and firmware verification. Issue #39, replay readback merged in PR #111.
- [ ] Add captured success and failure fixtures. Issue #40, typed synthetic replay coverage in PR #111; reviewed vendor captures remain unavailable.

This phase is bounded by ADR-0003, ADR-0004, and ADR-0011: firmware operations are exact-target, typed, and supported by third-party provenance outside executable code.

## Phase 5: Reports and Printing

- [x] Define deterministic report schemas. Issue #41, [PR #113](https://github.com/RandomDevelopment/asic-testbench/pull/113). Frozen replay data and independent safety versions do not establish hardware compatibility.
- [x] Render text reports. Issue #42, [PR #115](https://github.com/RandomDevelopment/asic-testbench/pull/115). Immutable customer/internal text artifacts use saved report data.
- [x] Render PDF reports. Issue #43, [PR #116](https://github.com/RandomDevelopment/asic-testbench/pull/116). Immutable PDF artifacts have semantic and rendered-page regression checks.
- [x] Preserve immutable report history. Issue #44, [PR #117](https://github.com/RandomDevelopment/asic-testbench/pull/117). Attributed corrections create new versions and preserve issued snapshots and text/PDF bytes.
- [x] Integrate CUPS or direct IPP. Issue #45 has a merged [direct IPP/replay implementation](docs/development/printing.md). Physical validation remains outstanding.
- [ ] Track printer job completion.
- [ ] Prevent duplicate printing.
- [ ] Add printer recovery procedures.

This phase is bounded by ADR-0009: report snapshots and print jobs have independent state, and a printer failure cannot rerun a miner test.

## Phase 6: Appliance Distribution

Merged PR #151 adds pinned local image/build inputs, detached image verification,
versioned bundle resource/backup integration, persisted release/maintenance/backup/
replay-update contracts and a Debian root-filesystem build definition. Unchecked
items below still require exact-candidate acceptance evidence. No
publication, deployed activation, VM boot or hardware compatibility is claimed.

- [ ] Publish signed OCI images.
- [ ] Publish a versioned Compose bundle.
- [ ] Build the Debian bootstrap appliance.
- [ ] Produce a VirtualBox OVA.
- [ ] Add bridged-network detection.
- [ ] Add first-boot browser onboarding.
- [ ] Add signed stable and beta release manifests.
- [ ] Add idle-only updates.
- [ ] Add database backup and rollback.
- [ ] Test fresh installation, upgrade, rollback, and recovery.

This phase uses ADR-0011 for release manifests and firmware provenance. Hardware-in-the-loop validation remains separately authorized.

## Phase 7: Public Release

- [ ] Complete security review.
- [ ] Complete threat model.
- [ ] Remove private credentials, firmware, and organization-specific configuration.
- [ ] Add contribution and support documentation. Initial CONTRIBUTING, SUPPORT, SECURITY, and templates are merged; release-candidate command/link verification in issue #62 remains pending.
- [ ] Add third-party notices.
- [ ] Add SBOM and image provenance.
- [x] Add The Unlicense to the repository.
- [ ] Change repository visibility to public.
- [ ] Publish the first development release.
