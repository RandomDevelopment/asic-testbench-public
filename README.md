# ASIC Testbench

ASIC Testbench is a self-contained Linux appliance for preparing, testing, documenting, and safely stopping ASIC miners.

The primary deployment is MegaMiner's physical test bench, but the same application supports Random Development, customer, and generic/custom configuration profiles.

> Status: Development MVP. Fresh appliances open directly into the application, with optional password protection in Administration. Live discovery, authenticated identify, telemetry, and pool operations run inside `observation-agent` through bundled `asic-rs` `0.8.11`. See the [MVP guide](docs/development/mvp.md) for appliance setup and acceptance status.

## Download the OVA

Open [the public GitHub releases page](https://github.com/RandomDevelopment/asic-testbench-public/releases) and select **Development downloads**. Choose the highest sequence number that has both an AMD64 `.ova` and a matching `.ova.sha256` file. Download both into the same directory. The filename includes the application version, sequence number and source commit.

Replace the example filename with the one you downloaded. Import the appliance after the checksum passes.

```sh
ova='asic-testbench-VERSION-SEQUENCE-COMMIT-amd64.ova'
sha256sum -c "$ova.sha256" && VBoxManage import "$ova"
```

Review the VirtualBox network settings before first boot. See the [appliance import guide](docs/development/mvp.md#import-the-appliance).

## Goals

- Discover miners across a configured subnet or operator-defined range.
- Identify miners without treating an IP address as permanent identity.
- Preserve miner history across repairs, board swaps, and repeated tests.
- Allow sticker rating and other physical facts to remain unknown and be amended later.
- Perform explicit, verified firmware transitions through vendor-specific adapters.
- Support MegaMiner VNish, other VNish distributions, Braiins OS, LuxOS, stock firmware, and additional user-supplied firmware as compatible drivers are implemented.
- Apply and verify profile-selected pools and settings before testing.
- Fail quickly on dead fans, dead hashboards, failed ASIC chains, and other terminal startup faults.
- Require 30 continuous minutes of healthy operation for a PASS.
- Produce deterministic reports backed by saved evidence.
- Print reports and verify print completion.
- Pause miners and verify their stopped state after testing.
- Support OCI/Compose deployment and a ready-to-import OVA appliance.

## Planned Stack

- Laravel
- Livewire
- MariaDB
- Docker and OCI images
- ASIC.rs (`asic-rs` 0.8.11) miner access inside `observation-agent`
- HashCore Toolkit adapter
- Braiins Toolbox adapter
- CUPS or direct IPP printing
- Debian-based virtual appliance

## Configuration Profiles

ASIC Testbench is one application with selectable profiles rather than separate product forks. The initial profiles are MegaMiner, Random Development, and generic/custom. Profiles may select firmware catalogs, pool templates, worker naming, settings, reports, and test policies without embedding customer secrets in source control.

MegaMiner customer links may preselect the MegaMiner profile and supported firmware catalog for simple bulk deployment.

## Distribution

Advanced users will run ASIC Testbench through Docker Compose or Podman.

The consumer distribution will be an OVA appliance containing a minimal Linux system, container runtime, bootstrap service, and persistent storage. On first boot, the appliance will pull the current signed stable ASIC Testbench release and display its browser interface address.

Third-party vendor binaries and firmware packages are tracked separately from ASIC Testbench source code. Releases record their versions, original sources, hashes, and included vendor notices.

## Safety Model

ASIC Testbench must verify the exact target before performing a configuration or firmware operation. A missing chassis sticker rating alone does not block operation, but unresolved target identity does. Firmware actions preserve evidence and require post-operation readback.

No production-safe release exists until these safeguards are implemented and tested.

## Project Documents

- [Manifesto](MANIFESTO.md)
- [Feature Plan](FEATURES.md)
- [Roadmap](ROADMAP.md)
- [Replay bench setup and assignment](docs/development/bench-setup.md)
- [Frozen report data, history and text/PDF exports](docs/architecture/reporting.md)
- [Stock firmware detection](docs/development/stock-firmware-detection.md)
- [Firmware-family classification](docs/development/firmware-classification.md)
- [Target firmware and model-specific transitions](docs/firmware-transitions.md)
- [Firmware catalogs and artifact verification](docs/development/firmware-catalog.md)
- [Firmware replay coverage](docs/development/firmware-replay.md)
- [Vendor replay adapters](docs/development/firmware-vendor-adapters.md)
- [Transition evidence and readback](docs/development/firmware-transition-evidence.md)
- [Offline release candidate verification](docs/development/releases.md)
- [Local OCI builds and pinned release bundles](docs/development/release-builds.md)
- [Release, backup and replay update operations](docs/development/appliance-operations.md)
- [Debian bootstrap appliance definition](docs/development/bootstrap-appliance.md)
- [First-run setup and operator bench](docs/development/operator-setup.md)
- [Development appliance release status](docs/development/release-program.md)
- [Synthetic network-readiness snapshots](docs/development/network-readiness.md)
- [Project Specification](PROJECT_SPEC.md)
- [Current Physical Workflow](docs/operations/current-workflow.md)
- [Hardware-in-the-Loop Procedure](docs/operations/hardware-in-the-loop.md)
- [Configuration Profiles](docs/architecture/configuration-profiles.md)
- [Migration Architecture Decisions](docs/architecture/migration-decisions.md)
- [ADR Index](docs/adr/index.md)
- [Previous Work Inventory](docs/migration/previous-work-inventory.md)
- [Replay Fixture Plan](docs/migration/replay-fixture-plan.md)
- [Legacy Script Catalog](docs/migration/legacy-script-catalog.md)
- [Legacy Miner-Testing Lessons](docs/migration/legacy-miner-testing-lessons.md)
- [Previous Work Archive](previous-work/README.md)
- [Third-Party Software](THIRD_PARTY.md)
- [Contributing](CONTRIBUTING.md)
- [Support](SUPPORT.md)
- [Security Policy](SECURITY.md)
- [Compose and appliance threat model](docs/architecture/threat-model.md)

## License

ASIC Testbench's original source code is released under [The Unlicense](UNLICENSE). Third-party software and firmware retain their own terms and are not relicensed by this project.

## CI contract

The Laravel application, MariaDB migrations, Livewire shell, local authentication, and versioned profiles use repository-owned container tests. ci-fleet consumes the same commands and images used locally. Ordinary checks use disposable databases, fixtures, and fakes.

### Local execution

Run the complete task plan or its fast subset:

```bash
./scripts/ci/run.sh fast
./scripts/ci/run.sh full
```

Reproduce a single task or repository shard:

```bash
./scripts/ci/run.sh database --shard 1/30
for shard in {1..5}; do
  ./scripts/ci/run.sh browser --shard "$shard/5"
done
for shard in {1..8}; do
  ./scripts/ci/run.sh repository-contract --shard "$shard/8"
done
```

The full plan has 54 task shards, including thirty case-balanced database shards, covering repository and fixture contracts, application tests, MariaDB migrations and coordination, formatting, static analysis, syntax, source policy, dependency advisories, browser behavior, container persistence, and lifecycle cleanup. Each shard uses a unique Compose project and disposable database where required. Results under `artifacts/` include the tested revision, duration, task, shard, exit code, and failure diagnostics. Application services and tests run inside project-owned containers.

The automatic PR and manually dispatched `.github/workflows/ci-fleet-experimental.yml` workflow uses the reviewed plan action at `02b7f53cf2197c6162aa29cc2eed13677d12b459`. Individual jobs have a five-minute limit. Workflow payloads, including canonical cleanup, stop at second 205 of the clock started before checkout; successful task verification must fit the shared 225-second window. Standalone payloads retain 225 seconds. The current `main` deployment contract requests `docker-ci` alone in the `trusted-ci` pool through existing `rd-delivery-config` authorization and `trusted-private-ci` selected-repository access. Manual dispatch requires separate operator approval. Fleet policy owns capacity; this repository does not administer runners or infrastructure.

The stable `Full CI gate` checks every required shard at the current PR head and run attempt, including cleanup. The canonical full plan has 54 task jobs and three orchestration jobs. The trusted selector reduces eligible test-only and documentation-only changes to 47 task jobs by omitting seven infrastructure scenarios. Manual and weekly scheduled default-branch validation include those scenarios and their intentional failure/cancellation evidence. See [merge enforcement and evidence](docs/development/ci-gate.md).

See [ci-fleet commands and reviewed source revisions](docs/development/ci-fleet.md) and [application test isolation](docs/development/application.md).

The [miner-agent contract](docs/development/miner-agent.md) covers both the authenticated replay service used by synthetic fixtures and the `observation-agent` service bundling `asic-rs` `0.8.11` for live discovery, authenticated identify, telemetry, and pool configuration within configured networks.

The [firmware-driver contract](docs/development/firmware-drivers.md) adds signed exact-target synthetic transitions, optional stock intermediates, configuration readback, dry-run planning, and read-only reconciliation. Administrators manage reviewed immutable manifests and private local artifacts at `/firmware-catalog`. Profile selection pins exact catalog IDs; planning and each mutation stage recheck artifact bytes and revocation. Workflows expose transition history and safe diagnostic downloads. The [replay coverage document](docs/development/firmware-replay.md) lists the remaining capture gaps. It does not establish vendor or hardware compatibility.

### Rollback

Before cutover, identify this integration's merge commit and revert it against its first parent, the previous main revision. Preserve catalog tables, private storage, manifests, attempts and evidence. Do not use a destructive migration rollback to remove retained history.

```bash
git revert -m 1 <integration-merge-commit>
```

Printer setup, replay checks and explicit submission of saved PDF report versions
are described in [the printing guide](docs/development/printing.md). Submission
acceptance does not verify physical completion. Live IPP is disabled by default.
