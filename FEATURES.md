# ASIC Testbench Feature Plan

## First Usable Release

### Miner Identity and Inventory

- LAN discovery through ASIC.rs.
- Identity by MAC address, serial number, model, and control board.
- Current IP tracked as location data, not identity.
- Duplicate and previous-test detection.
- Verified sticker-rating registry.
- Owner and customer assignment.
- Hardware and serial history after board or controller changes.

### Physical Test Bench

- Configurable physical test slots.
- Per-slot and per-MAC workflow locks.
- Newly connected miner detection.
- Operator review before firmware actions.
- Live test progress and terminal status.

### Firmware Transitions

- Stock Bitmain detection.
- MegaMiner VNish detection and verification.
- HashCore Toolkit Linux adapter.
- Braiins OS detection.
- Braiins Toolbox restore-to-stock adapter.
- Exact single-miner targeting.
- Firmware image version and hash verification.
- Persistent transition logs and artifacts.
- Post-transition identity, firmware, and configuration readback.

### Configuration

- Complete pool-list replacement.
- MAC-derived worker templates.
- Firmware-specific settings.
- Resume verification before configuration and testing.
- Saved configuration readback.
- Runtime pool and share verification.

### Testing

- Database-backed workflow state.
- Stabilization period.
- Timed test profiles.
- Periodic hashrate, board, chip, fan, temperature, power, and error samples.
- Startup-failure detection.
- Chain-specific fault extraction.
- Restart-safe test continuation.
- Explicit pass, fail, blocked, aborted, and contaminated outcomes.
- Final pause and zero-power verification.

### Reports

- Deterministic report templates.
- Immutable report history.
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
- Browser-based first-boot setup.
- Stable and beta release channels.
- Safe idle-only updates.
- Database backup and application rollback.

## Later Releases

- S19-family support.
- LuxOS restoration adapter.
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
