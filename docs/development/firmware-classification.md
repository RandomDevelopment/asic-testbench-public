# Firmware-family classification

[Issue #32](https://github.com/RandomDevelopment/asic-testbench/issues/32) adds `App\Domain\FirmwareClassifier`. It interprets saved JSON and exposes the result in Inventory intake and selected-profile review. Classification never authorizes a write or changes the workflow's frozen firmware expectations. All existing exact-target, lease, artifact, and compatibility checks remain required.

The classifier follows accepted ADRs [0004](../adr/ADR-0004-typed-versioned-agent-apis.md), [0005](../adr/ADR-0005-replay-fixtures-for-offline-validation.md), and [0006](../adr/ADR-0006-raw-evidence-and-normalized-facts.md). It makes no network requests and runs no vendor commands. Schema `firmware-detection-1.0` and parser `firmware-classifier-1.2` identify each interpretation. Results also pin the stock parser version and retain the upstream source parser, artifact reference, source class, exact byte hash, field paths, and raw recognized values.

## Saved response formats

Call `FirmwareClassifier::parse($json, $artifact, $format)`. The artifact has exactly `ref`, `sha256`, `source_class`, and `parser_version`, following the [stock detector](stock-firmware-detection.md). The parser accepts `synthetic`, `sanitized-capture` and `live-read`. Firmware planning uses `live-read` for bounded identity responses returned by the authenticated observation agent. Saved discovery and replay retain their existing provenance. A hash mismatch or unsupported format throws `InvalidArgumentException`. Malformed JSON, duplicate members, arrays in place of objects, and payloads over 65,536 bytes produce unknown classification. False and zero values are not coerced to missing strings.

| Format | Family | Version | Model | Board |
| --- | --- | --- | --- | --- |
| `asicrs` | Root `firmware` | `firmware_version` | `model` | `control_board` |
| `bitmain-system-info` | `fw_name` | `system_filesystem_version` | `minertype` | `platform` |
| `vnish-info` | `fw_name` | `fw_version` | `model` | `platform` |
| `observation` | `firmware_family` | `firmware_version` | `model` | `control_board` |

`asicrs` means the archived wrapper's saved output, not the upstream nested response. `observation` means the application's saved discovery projection. An application controller identifier is not a hardware board model; absent `control_board` remains unknown. `vnish-info` follows the historical [Get-VnishInfo and Test-TargetMegaMiner checks](../../previous-work/scripts/full-sanitized/windows11games-vm108/current/Enforce-MegaMiner-VNish.ps1). The classifier reads that structure, never executes the archived script, and does not adopt its live-operation behavior.

## Signatures and precedence

Recognized family labels match whole strings, ignoring case. `stock`, `bitmain`, and `bitmain stock` identify stock; `vnish` identifies VNish; `braiins`, `braiins os`, and `braiinsos` identify Braiins; `luxos` identifies LuxOS. The classifier compares all supplied `firmware`, `fw_name`, and `firmware_family` labels with the format's primary family field. Generic product names, filenames, hashrate, preferred profiles, and attempted transitions are not signatures.

Different families, a known family mixed with an unknown family label, or different `build_name` and `distributor` claims produce conflicting classification. A MegaMiner build claim also conflicts with an explicitly different family. Conflicts clear the resulting family and distributor. Malformed recognized fields otherwise produce unknown classification. Required evidence cannot disappear through string coercion or fallback.

Stock classification delegates to the existing stock detector, preserving its product-version grammar and model contradictions. Other families require a numeric three-component version such as `1.2.3` or `2026.10.1`, with an optional alphanumeric prerelease suffix. A family without a version is probable. An explicit family with a matching version is confirmed. A supplied version outside the grammar is unsupported; the observed family and version remain visible. These rules recognize response syntax, not a supported release catalog.

Without a family label, `asicrs` and `bitmain-system-info` retain the stock detector's probable manufacturer/product-version evidence and conflicting model result. Manufacturer and model alone remain unknown. Existing ambiguity and malformed-field checks still apply. `vnish-info` keeps `fw_version` as its authoritative version field and does not borrow an unrelated `firmware_version` to infer stock firmware. Explicit stock labels in `vnish-info` remain unsupported, with the observed family and authoritative version visible. Use `asicrs`, `bitmain-system-info`, or a normalized `observation` for stock evidence.

MegaMiner branding requires a `vnish-info` response with explicit `fw_name: vnish`, an accepted `fw_version`, and an exact `build_name: MegaMiner`, ignoring case. `NotMegaMiner`, a profile named MegaMiner, or an ASIC.rs firmware label cannot establish that distributor. Other explicit VNish build names remain their observed distributor strings. Missing, malformed, conflicting, or unsupported-version evidence leaves branding unknown. Confirmed branding means the saved response claims the expected pair; it does not authenticate a vendor signature or establish production compatibility.

## Intake and profile review

`App\Application\FirmwareEvidence::candidate` reads one immutable discovery candidate. Generic saved observations must have an artifact hash matching their saved JSON bytes and valid provenance metadata. The pinned legacy replay uses an existing hash-protected corpus reference for a normalized identity projection; its strict observation contract contains no firmware fields. It therefore remains unknown, even though the corpus includes other firmware-related data. Classification does not import those unrelated fields or invent a read.

Results identify the exact discovery candidate and hash its normalized saved bytes. They retain the original source artifact separately, so the normalized projection does not masquerade as the raw corpus response. Different metadata, malformed projection fields, and mismatched generic hashes fail closed. No evidence rows, history records, target manifests, leases, or run outcomes are changed. There is no parser backfill or migration.

Inventory shows family, distributor, version, confidence, model and board during candidate intake and again beside the selected profile's plan. Unknown, unsupported and conflicting results require review. Every result states that compatibility remains unverified and detection cannot approve a firmware change. Unreadable evidence produces an unavailable warning. The profile's desired catalog is never used as detection input.

This change supplies source context for the existing profile-plan review. The firmware-driver implementation in #111 remains separate work. It must retain its own typed source/destination validation and exact-target checks; this display does not widen its synthetic transition versions or issue a driver execution plan.

## Validation and support limits

Synthetic golden tests cover the named families, distributors, partial responses, false fields, spoofed brands, contradictory labels, malformed and unsupported versions, hash failures, and duplicate JSON members. The Antminer S21 188T running MegaMiner VNish 1.3.6 is fixture-backed for read-only classification. Its saved `vnish-info` response confirms the VNish family and MegaMiner brand claim, and preserves the reported platform `aml`. The separate diagnostics sample preserves its reported model and version, with family, distributor, and board unknown. Neither fixture has a hardware-in-the-loop validation record. Other model and firmware combinations and all transition outcomes still need source-backed evidence. [Replay inventory](firmware-replay.md)

Integration tests cover immutable candidate provenance, the legacy replay projection, missing firmware, profile-plan display, and damaged hashes. Production compatibility requires separately authorized hardware validation.

```sh
./scripts/testing/run.sh unit --filter 'FirmwareClassifierTest|StockFirmwareDetectionTest'
./scripts/testing/run.sh database --filter 'FirmwareEvidenceTest|DuplicateDetectionTest'
./scripts/testing/run.sh format
./scripts/testing/run.sh analyse
```

The [firmware replay inventory](firmware-replay.md) adds hash-pinned golden classification inputs and documents the remaining reviewed-capture gaps. The Phase 4 pipeline retains this parser's existing confidence and evidence rules; catalog selection never turns a classifier result into hardware compatibility or execution authorization.
