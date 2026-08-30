# ASIC Testbench Repository - Development Status Report

## Overview

ASIC Testbench is a planned Linux appliance for preparing, testing,
documenting, and safely stopping ASIC miners.

## Current Status: PLANNING

This repository currently contains planning documents, a sanitized legacy
archive, and the Phase 0 replay-fixture corpus under `tests/fixtures/`. It does
not yet contain the planned Laravel/Livewire application, MariaDB-backed
workflow engine, or internal typed adapter APIs.

### What Exists Today

- Project specification, feature plan, roadmap, manifesto, and safety model
  (`PROJECT_SPEC.md`, `FEATURES.md`, `ROADMAP.md`, `MANIFESTO.md`, `README.md`).
- Migration documentation derived from previous work
  (`docs/migration/`, `docs/architecture/`, `docs/operations/`).
- A sanitized archive of legacy scripts and skill snapshots
  (`previous-work/`). These are reference material for future ports, not
  running code.
- The Phase 0 replay-fixture corpus: 19 synthetic fixture files describing
  expected event orders, data types, normalized results, redaction checklists,
  provenance, and concrete replayable input events for future parser and
  workflow tests (`tests/fixtures/`).
- A validator for that corpus:
  `python3 tests/scripts/validate-fixtures.py`

### Replay Fixture Corpus

Every fixture is fully synthetic (`sourceClass: "synthetic"`), uses
documentation-range addresses (192.0.2.0/24) and `.invalid` hostnames only,
and declares its provenance and complete redaction checklist. Fixture hashes
are canonical SHA-256 digests over each file's JSON content excluding the
self-referential `sourceHash` field, verified by the validator.

### Next Development Priorities

1. **Application implementation** - The planned Laravel/Livewire orchestration
   application, MariaDB-backed state machine, and authenticated typed adapter
   APIs have not yet been implemented.
2. **Firmware transition adapters** - VNish, Braiins OS, LuxOS, stock firmware.
3. **LAN miner discovery** - Subnet scanning with ASIC.rs integration.
4. **Report persistence** - Database-backed report storage.
5. **Authentication/Authorization** - API key protection.
6. **OVA appliance packaging** - Docker Compose + VirtualBox OVA.
7. **CLI tool** - Command-line interface for common operations.

## Verification

```bash
# Validate the replay-fixture corpus (offline)
python3 tests/scripts/validate-fixtures.py

# Run the fixture regression tests (offline)
python3 -m unittest tests.test_validate_fixtures -v
```
