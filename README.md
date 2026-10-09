# ASIC Testbench

ASIC Testbench is a self-contained Linux appliance for preparing, testing, documenting, and safely stopping ASIC miners.

The primary deployment is MegaMiner's physical test bench, but the same application supports Random Development, customer, and generic/custom configuration profiles.

> Status: Planning. This repository does not yet contain production-safe miner control software.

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
- ASIC.rs miner access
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

## License

ASIC Testbench's original source code is released under [The Unlicense](UNLICENSE). Third-party software and firmware retain their own terms and are not relicensed by this project.

## CI Contract (Planning Stage)

The repository does not yet contain the planned Laravel application, database, or application test suite. Its current ci-fleet contract validates the planning documents, contract files, replay-fixture corpus, and discovered Python unit tests. It does not run an application, contact miners, or execute archived operational scripts.

### Local execution

Contributors can run the Python checks directly without Docker:

```bash
python3 tests/scripts/validate-fixtures.py
python3 -m unittest discover -s tests -v
python3 scripts/ci/check-repository.py
```

The CI launcher uses Docker Compose:

```bash
./scripts/ci/run.sh fast
./scripts/ci/run.sh full
./scripts/ci/run.sh repository-contract --shard 1/4
./scripts/ci/run.sh repository-contract --shard 2/4
./scripts/ci/run.sh repository-contract --shard 3/4
./scripts/ci/run.sh repository-contract --shard 4/4
```

All three launcher commands run the same project-owned validation image. Its `scripts/ci/check-repository.py` entrypoint runs `scripts/ci/test-contract.py`, fixture validation, and unittest discovery, so those checks are part of every workflow shard. The task plan preserves ci-fleet's five-minute job ceiling and currently declares one two-minute shard. In `.github/workflows/ci-fleet-experimental.yml`, the exact pinned `RandomDevelopment/ci-fleet/.github/actions/plan@d0398a831126594bd305a2cce39f1ce99841a84d` action consumes `scripts/ci/plan.json`. The resulting matrix separately invokes `scripts/ci/run.sh` in the test job. The opt-in workflow is `workflow_dispatch` only. The current `main` deployment contract requests `docker-ci` alone in the `trusted-ci` pool; the scale set does not advertise `self-hosted`, `linux`, or `x64`. Dispatch requires reviewed `rd-delivery-config` authorization, live `trusted-private-ci` selected-repository access, and separate operator approval. The workflow filename remains unchanged. Labels and this guidance do not authorize dispatch, activate runners, repair networking, or prove a workload ran.

### Rollback

Before cutover, revert the merge commit for this PR. That restores the previous README and removes every additive contract file together:

```bash
git revert <merge-commit-for-this-pr>
```
