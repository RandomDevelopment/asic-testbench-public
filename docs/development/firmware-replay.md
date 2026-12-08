# Firmware replay coverage

The Phase 4 implementation uses the existing [exact-target contract](exact-targets.md), [firmware driver](firmware-drivers.md), and immutable workflow records. The firmware catalog, vendor replay adapters, transition evidence, and fresh readback extend that contract. Detection remains advisory until authorization, compatible artifacts, paired leases, and preflight checks all pass.

The typed replay inventory is `tests/firmware-replay/manifest.json`. It complements the existing 19 Phase 0 fixtures. Its aggregate source class is `mixed`, with 24 synthetic cases and two sanitized bench observations. Each case has a canonical SHA-256 over its complete document without `source_sha256`. Classification cases pin the saved payload bytes and parser version. Captured cases also record the original-source hash, tool versions, and ordered capture events. Transition cases retain the exact request, source and destination artifact metadata, driver and synthetic tool versions, failure behavior, expected ordered stages, effect count, and recovery outcome.

Classification covers stock, MegaMiner VNish, another VNish distributor, Braiins, LuxOS, unknown, conflicting, incomplete, malformed, and unsupported evidence. Transition coverage includes direct installation, restoration through stock, verified identity after an IP change, changed authorization and leases, failed invocation, interruption, ambiguous effects, incorrect intermediate or destination readback, cancellation, and timeout. The separate adapter tests exercise typed one-target arguments and normalized fake vendor output. Persisted integration tests verify the same checks through the application executor and immutable audit records.

## Validation

Run these commands in the canonical PHP container and the repository's offline Python environment:

```sh
./scripts/testing/run.sh unit --filter 'FirmwareReplayCorpusTest|FirmwareResultContractTest|FirmwareVendorAdapterTest|FirmwareReadbackTest'
./scripts/testing/run.sh database --filter 'FirmwareTransitionTest|FirmwareCatalogTest|FirmwareCatalogIntegrationTest|FirmwareAuditTest|FirmwareNavigationTest'
PYTHONDONTWRITEBYTECODE=1 python3 -m unittest discover -s tests -p test_firmware_replay.py -v
python3 tests/scripts/validate-fixtures.py
```

The PHP golden tests compare actual classifications, stage order, readback, effects, and recovery with the saved expectations. The Python repository check independently validates case hashes and scans the manifest and captured payloads for sensitive content. Both run in their existing complete suites. The PHP runner records elapsed time and exit codes in `artifacts/testing/`, alongside its JUnit reports. Captures normally require a second-party redaction review. The operator waived it for these two cases.

The offline repository suite also checks for direct `class_exists('App\…')` guards that skip PHPUnit tests after the corresponding class file exists. Remove those guards so PHPUnit runs the tests.

## Capture and compatibility limits

The Antminer S21 188T bench unit running MegaMiner VNish 1.3.6 has fixture-backed read-only observation coverage.

- `megaminer-s21-vnish-info` retains the exact family, version, build name, model, and platform values from one authorized `GET /api/v1/info`. The classifier confirms VNish 1.3.6 and the MegaMiner distributor claim. The firmware reports platform `aml`. The stock detector returns `unsupported` with the `aftermarket_label` signature.
- `megaminer-s21-saved-observation` retains the model, firmware version, and build timestamp from the first saved diagnostics sample. Family, distributor, and control board remain unknown in that sample. The stock detector returns `unsupported` for the saved version.

Both cases record `hardware_validated: false`. The direct read was authorized outside the [hardware-in-the-loop procedure](../operations/hardware-in-the-loop.md), and the diagnostics export does not establish a hardware-in-the-loop run. The workflow leaves detection advisory. The replay driver refuses these observations as transition inputs. The post-transition verifier refuses them as proof and logs the failure with its source reference.

Issues #31, #32, and #40 retain their remaining capture-dependent acceptance work. Source-backed stock Bitmain responses, archived ASIC.rs wrapper output, and captures for other models, versions, and firmware families remain gaps. All transition outcomes remain synthetic, including Braiins restore, HashCore install, tool failure, interruption, ambiguous output, and post-reboot mismatch. Production compatibility requires separate hardware validation. [Archive coverage gaps](../migration/previous-work-inventory.md#coverage-and-remaining-gaps)
