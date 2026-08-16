# ASIC Testbench

ASIC Testbench is a self-contained Linux appliance for preparing, testing, documenting, and safely stopping ASIC miners.

> Status: Planning. This repository does not yet contain production-safe miner control software.

## Goals

- Discover and identify miners without relying on remembered IP addresses.
- Preserve miner history across repairs, board swaps, and repeated tests.
- Perform explicit, verified firmware transitions through vendor-specific adapters.
- Apply and verify test configuration before mining begins.
- Run repeatable, restart-safe hardware tests.
- Produce deterministic reports backed by saved evidence.
- Print reports and verify print completion.
- Pause miners and verify their stopped state after testing.
- Support both OCI/Compose deployment and a ready-to-import OVA appliance.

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

## Distribution

Advanced users will run ASIC Testbench through Docker Compose or Podman.

The consumer distribution will be an OVA appliance containing a minimal Linux system, container runtime, bootstrap service, and persistent storage. On first boot, the appliance will pull the current signed stable ASIC Testbench release and display its browser interface address.

## Safety Model

ASIC Testbench must verify miner identity before performing a configuration or firmware operation. Firmware actions must target an exact miner, preserve evidence, and require post-operation readback.

No production-safe release exists until these safeguards are implemented and tested.

## Project Documents

- [Manifesto](MANIFESTO.md)
- [Feature Plan](FEATURES.md)
- [Roadmap](ROADMAP.md)
- [Project Bible](PROJECT_BIBLE.md)
