# Firmware replay coverage

The Phase 4 implementation uses the existing [exact-target contract](exact-targets.md), [firmware driver](firmware-drivers.md), and immutable workflow records. The firmware catalog, vendor replay adapters, transition evidence, and fresh readback extend that contract. Detection remains advisory until authorization, compatible artifacts, paired leases, and preflight checks all pass.

The typed replay inventory is `tests/firmware-replay/manifest.json`. It complements the existing 19 Phase 0 fixtures without changing their historical records. Its 24 cases exercise the actual saved-evidence classifier and driver. Each case has a canonical SHA-256 over its complete document without `source_sha256`. Classification cases also pin the original response bytes and parser version. Transition cases retain the exact request, source and destination artifact metadata, driver and synthetic tool versions, failure behavior, expected ordered stages, effect count, and recovery outcome.

Classification covers stock, MegaMiner VNish, another VNish distributor, Braiins, LuxOS, unknown, conflicting, incomplete, malformed, and unsupported evidence. Transition coverage includes direct installation, restoration through stock, verified identity after an IP change, changed authorization and leases, failed invocation, interruption, ambiguous effects, incorrect intermediate or destination readback, cancellation, and timeout. The separate adapter tests exercise typed one-target arguments and normalized fake vendor output. Persisted integration tests verify the same checks through the application executor and immutable audit records.

## Validation

Run these commands in the canonical PHP container and the repository's offline Python environment:

```sh
./scripts/testing/run.sh unit --filter 'FirmwareReplayCorpusTest|FirmwareResultContractTest|FirmwareVendorAdapterTest|FirmwareReadbackTest'
./scripts/testing/run.sh database --filter 'FirmwareTransitionTest|FirmwareCatalogTest|FirmwareCatalogIntegrationTest|FirmwareAuditTest|FirmwareNavigationTest'
PYTHONDONTWRITEBYTECODE=1 python3 -m unittest discover -s tests -p test_firmware_replay.py -v
python3 tests/scripts/validate-fixtures.py
```

The PHP golden tests compare actual classifications, stage order, readback, effects, and recovery with the saved expectations. The Python repository check independently validates case hashes and runs the existing sensitive-content scanner. Both run in their existing complete suites. An independent fixture redaction review remains a separate PR gate.

## Capture and compatibility limits

Every new case is synthetic. Its source class stays `synthetic`, and the inventory records `hardware_validated: false`. Hashes establish reproducibility of the test inputs, not authentic vendor output or compatibility with physical miners.

The current reviewed repository lacks complete source-backed stock and MegaMiner responses, Braiins restore success and failure, HashCore install success and failure, interrupted or ambiguous vendor output, and post-reboot mismatch captures. The inventory records these six capture gaps. The [previous-work inventory](../migration/previous-work-inventory.md#coverage-and-remaining-gaps) describes the archive limitations. Historical scripts provide format context only and are never executed to fill a gap.

Issues #31, #32, and #40 retain their capture-dependent acceptance work until reviewed captures are available. Promotion requires original-source hash provenance, sanitization, an independent redaction review, golden replay through the corresponding contract, and explicit model/tool/version coverage. Physical validation remains governed by the separate [hardware-in-the-loop procedure](../operations/hardware-in-the-loop.md). Synthetic success does not establish a supported firmware release or complete final-pause verification.
