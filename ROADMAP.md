# ASIC Testbench Roadmap

## Phase 0: Planning

- [x] Approve the ASIC Testbench name and `RandomDevelopment/asic-testbench` repository.
- [x] Select The Unlicense for the project's original source code.
- [x] Document HashCore Toolkit packaging, version pinning, hashing, provenance, and third-party status.
- [x] Document Braiins Toolbox packaging, version pinning, hashing, provenance, and third-party status.
- [x] Define one multi-purpose application with MegaMiner, Random Development, and generic/custom configuration profiles.
- [x] Document the current physical test workflow.
- [ ] Inventory existing scripts, reports, database rows, captured responses, logs, and other previous work.
- [ ] Prepare safe replay samples from previous miner logs and reports.
- [ ] Write and approve the initial architecture decision records.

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

## Phase 2: Miner Identity

- [ ] Create the ASIC.rs miner-agent service.
- [ ] Implement discovery.
- [ ] Implement miner identity records.
- [ ] Track MAC, serial, model, board, firmware, and IP history.
- [ ] Add owner and sticker-rating records.
- [ ] Add duplicate and prior-test detection.
- [ ] Add per-MAC and per-slot locks.

## Phase 3: Test Workflow

- [ ] Implement persisted workflow states.
- [ ] Implement bounded, restart-safe workflow jobs.
- [ ] Add stabilization and timed test profiles.
- [ ] Save periodic telemetry samples.
- [ ] Detect startup and runtime failures.
- [ ] Extract board, chain, chip, fan, and temperature evidence.
- [ ] Implement terminal pause verification.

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

## Phase 5: Reports and Printing

- [ ] Define deterministic report schemas.
- [ ] Render text reports.
- [ ] Render PDF reports.
- [ ] Preserve immutable report history.
- [ ] Integrate CUPS or direct IPP.
- [ ] Track printer job completion.
- [ ] Prevent duplicate printing.
- [ ] Add printer recovery procedures.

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
