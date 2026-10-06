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
- [Configuration Profiles](docs/architecture/configuration-profiles.md)
- [Migration Architecture Decisions](docs/architecture/migration-decisions.md)
- [ADR Index](docs/adr/index.md)
- [Previous Work Inventory](docs/migration/previous-work-inventory.md)
- [Replay Fixture Plan](docs/migration/replay-fixture-plan.md)
- [Legacy Script Catalog](docs/migration/legacy-script-catalog.md)
- [Legacy Miner-Testing Lessons](docs/migration/legacy-miner-testing-lessons.md)
- [Previous Work Archive](previous-work/README.md)
- [Third-Party Software](THIRD_PARTY.md)

## License

ASIC Testbench's original source code is released under [The Unlicense](UNLICENSE). Third-party software and firmware retain their own terms and are not relicensed by this project.

## CI Contract (Planning Stage)

The repository does not yet contain the planned Laravel application, database, or application test suite. Its initial ci-fleet contract therefore validates only the planning documents and the contract files themselves. It does not contact miners or execute archived operational scripts.

### Local execution

```bash
./scripts/ci/run.sh fast
./scripts/ci/run.sh full
./scripts/ci/run.sh repository-contract --shard 1/2
./scripts/ci/run.sh repository-contract --shard 2/2
```

The `fast` and `full` commands run both shards sequentially; direct commands run only the selected shard. All commands run the same project-owned validation image. The image entrypoint runs both `scripts/ci/test-contract.py` and `scripts/ci/check-repository.py`, so the regression and repository checks are part of every workflow shard. The task plan preserves ci-fleet's five-minute job ceiling and declares two shards with a two-minute payload estimate per shard. The opt-in workflow is `workflow_dispatch` only; the plan expands on a GitHub-hosted runner and the project validation targets `docker-ci` in the existing `trusted-ci` pool. The scale set advertises only `docker-ci`; adding `self-hosted`, `linux`, or `x64` would require labels it does not advertise and leave jobs queued. The workflow filename remains unchanged. Dispatch requires reviewed `rd-delivery-config` authorization, live `trusted-private-ci` selected-repository access, and separate operator approval. This routing change does not activate runners or repair host networking.

Tests are discovered with the standard-library unittest loader, sorted by full
ID, and assigned alternately to shards 1/2 and 2/2. New discovered tests join the
partition automatically; missing imports and duplicate IDs fail discovery.
Each shard logs its selected inventory and every test start for exact-once
verification. Contract and fixture preflight checks run in both shards.
For source-only parity without Docker:

```bash
python3 scripts/ci/check-repository.py --shard 1/2
python3 scripts/ci/check-repository.py --shard 2/2
python3 scripts/ci/run-tests.py --list  # complete unsharded inventory
```

### Rollback

Before cutover, revert the merge commit for this PR. That restores the previous README and removes every additive contract file together:

```bash
git revert <merge-commit-for-this-pr>
```
