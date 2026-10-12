# ASIC Testbench Roadmap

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

- [ ] Create the Laravel application.
- [ ] Add MariaDB migrations.
- [ ] Add database-backed queues, cache, and locks.
- [ ] Create Docker development and production environments.
- [ ] Add Livewire application shell.
- [ ] Implement users and authentication.
- [ ] Implement selectable MegaMiner, Random Development, and generic/custom configuration profiles.
- [ ] Integrate the project with ci-fleet.
- [ ] Add formatting, static analysis, and unit-test jobs.

This phase, if approved, is bounded by ADR-0001, ADR-0002, and ADR-0004: Laravel owns orchestration, MariaDB owns persisted workflow state, and internal agents use typed versioned APIs.

## Phase 2: Miner Identity

- [ ] Create the ASIC.rs miner-agent service.
- [ ] Implement discovery.
- [ ] Implement miner identity records.
- [ ] Track MAC, serial, model, board, firmware, and IP history.
- [ ] Add owner and sticker-rating records.
- [ ] Add duplicate and prior-test detection.
- [ ] Add per-MAC and per-slot locks.

This phase, if approved, is bounded by ADR-0003 and ADR-0007: mutations require exact-target identity, and miner, chassis, controller, and location identities remain separate historical records.

## Phase 3: Test Workflow

- [ ] Implement persisted workflow states.
- [ ] Implement bounded, restart-safe workflow jobs.
- [ ] Add stabilization and timed test profiles.
- [ ] Save periodic telemetry samples.
- [ ] Detect startup and runtime failures.
- [ ] Extract board, chain, chip, fan, and temperature evidence.
- [ ] Implement terminal pause verification.

This phase, if approved, is bounded by ADR-0008 and ADR-0010: evaluation is profile-versioned and deterministic, while final pause is an independent persisted safety workflow.

## Phase 4: Firmware Drivers

- [ ] Define the firmware-driver interface.
- [ ] Implement stock Bitmain detection.
- [ ] Detect MegaMiner VNish, other VNish distributions, Braiins OS, LuxOS, and unknown firmware without guessing.
- [ ] Implement a profile-selected firmware catalog with user-supplied firmware support.
- [ ] Implement the HashCore Toolkit Linux adapter.
- [ ] Implement the Braiins Toolbox restore adapter.
- [ ] Add exact target manifests.
- [ ] Add image version and hash verification.
- [ ] Add transition logs and result artifacts.
- [ ] Add post-transition identity and firmware verification.
- [ ] Add captured success and failure fixtures.

This phase, if approved, is bounded by ADR-0003, ADR-0004, and ADR-0011: firmware operations are exact-target, typed, and supported by third-party provenance outside executable code.

## Phase 5: Reports and Printing

- [ ] Define deterministic report schemas.
- [ ] Render text reports.
- [ ] Render PDF reports.
- [ ] Preserve immutable report history.
- [ ] Integrate CUPS or direct IPP.
- [ ] Track printer job completion.
- [ ] Prevent duplicate printing.
- [ ] Add printer recovery procedures.

This phase, if approved, is bounded by ADR-0009: report snapshots and print jobs have independent state, and a printer failure cannot rerun a miner test.

## Phase 6: Appliance Distribution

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

If approved, this phase uses ADR-0011 for release manifests and firmware provenance. Hardware-in-the-loop validation remains separately authorized.

## Phase 7: Public Release

- [ ] Complete security review.
- [ ] Complete threat model.
- [ ] Remove private credentials, firmware, and organization-specific configuration.
- [ ] Add contribution and support documentation.
- [ ] Add third-party notices.
- [ ] Add SBOM and image provenance.
- [x] Add The Unlicense to the repository.
- [ ] Change repository visibility to public.
- [ ] Publish the first development release.
