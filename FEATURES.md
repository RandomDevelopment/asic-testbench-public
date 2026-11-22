# ASIC Testbench Feature Plan

## First Usable Release

### Miner Identity and Inventory

- LAN discovery through ASIC.rs.
- Identity by MAC address, serial number, model, and control board.
- Current IP tracked as location data, not identity.
- Duplicate and previous-test detection.
- Sticker-rating registry that allows unknown values and later operator amendments.
- Owner and customer assignment.
- Hardware and serial history after board or controller changes.

### Physical Test Bench

- Configurable physical test slots.
- Per-slot and per-MAC workflow locks.
- Newly connected miner detection.
- Operator review before firmware actions, with exact-target identity required but sticker rating optional.
- Live test progress and terminal status.

### Firmware Transitions

- Stock Bitmain detection.
- MegaMiner VNish, other VNish, Braiins OS, LuxOS, and unknown-firmware detection.
- Profile-selected target firmware with a user-supplied firmware option.
- MegaMiner VNish detection and verification.
- HashCore Toolkit Linux adapter.
- Braiins OS detection.
- Braiins Toolbox restore-to-stock adapter.
- Exact single-miner targeting.
- Firmware image version and hash verification.
- Persistent transition logs and artifacts.
- Post-transition identity, firmware, and configuration readback.

### Configuration

- Selectable MegaMiner, Random Development, and generic/custom profiles.
- Profile-defined firmware catalogs, pool templates, worker naming, settings, reports, and test policies.
- Customer-specific credentials stored outside source control.
- Complete pool-list replacement.
- MAC-derived worker templates.
- Firmware-specific settings.
- Resume verification before configuration and testing.
- Saved configuration readback.
- Runtime pool and share verification.

### Testing

- Database-backed workflow state.
- Stabilization period.
- A default 30-minute continuous test profile whose timer starts only after startup succeeds.
- Additional timed test profiles.
- Periodic hashrate, board, chip, fan, temperature, power, and error samples.
- Startup-failure detection.
- Chain-specific fault extraction.
- Restart-safe test continuation.
- Immediate terminal-fault handling for dead fans, dead hashboards, failed ASIC chains, and unsafe temperatures.
- Explicit pass, fail, blocked, aborted, and contaminated outcomes.
- Final pause and zero-power verification.

### Reports

- Deterministic report templates.
- Immutable report history with versioned corrections when physical facts are amended later.
- Saved raw evidence and test samples.
- Separate customer-facing and internal detail.
- PDF and text exports.
- CUPS or direct IPP submission.
- Print-job completion tracking.
- Duplicate-print prevention.

### Appliance

- Docker Compose distribution.
- Signed OCI images.
- VirtualBox OVA.
- Bridged-network validation.
- Immediate fresh-appliance access, with optional browser-based password protection and configuration.
- Stable and beta release channels.
- Safe idle-only updates.
- Database backup and application rollback.

## Later Releases

- S19-family support.
- Additional LuxOS transition and restoration support.
- Additional ASIC manufacturers.
- Multi-site test benches.
- QR or barcode intake.
- External smart-plug power evidence.
- External temperature and environmental sensors.
- Label-printer support.
- Public API.
- Webhooks.
- Role-based access.
- Central coordination of multiple appliances.
- Import of historical reports and test records.

## Non-Goals

- General mining-farm profitability management.
- Stratum proxy operation.
- Custody of cryptocurrency.
- Automatic flashing of arbitrary discovered miners.
- Treating IP addresses as permanent miner identities.
- Replacing ASIC.rs, HashCore Toolkit, or Braiins Toolbox.
