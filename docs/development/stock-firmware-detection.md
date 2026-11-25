# Stock Bitmain detection

[Issue #31](https://github.com/RandomDevelopment/asic-testbench/issues/31) adds `App\Domain\StockFirmwareDetection`, a deterministic parser of saved observations. It returns firmware family, version, hardware model, and control board as separate facts. Every result retains the original artifact reference, exact byte hash, source class, upstream parser version, source paths, raw field values, and the detector's own versions.

The parser implements [ADR-0004](../adr/ADR-0004-typed-versioned-agent-apis.md), [ADR-0005](../adr/ADR-0005-replay-fixtures-for-offline-validation.md), and [ADR-0006](../adr/ADR-0006-raw-evidence-and-normalized-facts.md). It performs no reads from a network or filesystem and changes no workflow or miner state.

## Input and versions

Call `StockFirmwareDetection::parse($json, $artifact, $format)` with the original saved JSON bytes and an artifact containing exactly `ref`, `sha256`, `source_class`, and `parser_version`. The parser checks the SHA-256 against those bytes. Source class must be `synthetic`, `sanitized-capture` or `live-read`. Firmware planning uses `live-read` for the authenticated observation agent's bounded identity response. The caller owns artifact storage, access control, provenance review, and capture sanitization. A matching hash proves byte integrity, not the authenticity of the firmware's claims.

The schema is `stock-detection-1.0`, and the signatures/parser version is `stock-signatures-1.2`. Unsupported formats or invalid artifact metadata throw `InvalidArgumentException`. Malformed JSON, duplicate object members, wrong field types, and payloads over 65,536 bytes produce an `unknown` result with warnings. False values remain in the raw fields and count as malformed strings. Missing or null fields remain unknown.

| Format | Family | Version | Model | Control board | Manufacturer |
| --- | --- | --- | --- | --- | --- |
| `asicrs` | `firmware` | `firmware_version` | `model` | `control_board`, either a string or an object's `name` | `make` |
| `bitmain-system-info` | `fw_name`, when present | `system_filesystem_version` | `minertype` | `platform`, when present | `manufacturer`, when present |

Both formats also inspect `fw_name`, `firmware_family`, and `build_name` for contradictory labels. They retain these labels and paths in `fields`. The ASIC.rs shape follows the archived read wrapper in [asic_rs_single_miner_json.py](../../previous-work/scripts/full-sanitized/openclaw-vm111/workspace-scripts/asic_rs_single_miner_json.py). The product-version field follows the archived [Get-StockFirmwareVersion implementation](../../previous-work/scripts/full-sanitized/windows11games-vm108/current/Enforce-MegaMiner-VNish.ps1). These files are read-only historical references. The parser does not run them or copy their fallback/version guesses.

The discovery and ASIC.rs contracts still require saved evidence for these fields. The `asicrs` format expects the archived wrapper's output, without the upstream `device_info` and `control_board_version` nesting. The dedicated observation endpoint supplies bounded live Bitmain system information for [firmware planning](../firmware-transitions.md). Parser `stock-signatures-1.1` corrected the archived ASIC.rs field mapping. Parser `stock-signatures-1.2` adds `live-read` provenance and matches the S19j Pro and S21 Pro display names to their product-version model suffixes. Older interpretations retain their original parser version. The parser does not search arbitrary API envelopes or substitute a `fw_version` build date for the product version.

## Confidence rules

The rules use explicit family labels and product-version syntax. The version grammar accepts `FR-<major>.<minor>[.<patch>](<six-digit build date>-<model>)`, such as `FR-1.12(251009-S21)`. This checks syntax, not a release catalog or calendar validity. A new version shape requires a parser revision and regression tests.

| Confidence | Evidence |
| --- | --- |
| `confirmed` | An exact family label `stock`, `bitmain`, or `bitmain stock` and a product version match the grammar, with no contradictory or malformed evidence. Comparison ignores case in family labels. |
| `probable` | An explicit stock label without a version, or a product version with manufacturer `Bitmain` and no family label. |
| `conflicting` | A stock claim disagrees with another family/aftermarket label or a supplied manufacturer. A model encoded in the product version also conflicts if the supplied model differs. |
| `unsupported` | An aftermarket or unrecognized family, or a version outside the supported grammar, without a conflicting stock claim. |
| `unknown` | Missing evidence or malformed payload/fields prevent classification. |

Contradictions take precedence over malformed-data warnings. Warnings otherwise prevent confirmation. VNish, Braiins, LuxOS, and MegaMiner text in family, build, or version evidence contradicts a stock claim. Bitmain hardware names and manufacturer values alone never establish stock firmware. Aftermarket firmware on an Antminer is `unsupported`, unless a separate stock claim makes the evidence conflicting. Model comparison accepts the encoded model alone or prefixed with `Antminer`, ignoring case. Other names require reviewed mapping rather than a guess.

`family` is `stock` only for confirmed or probable results, matching the source-family vocabulary proposed in [PR #111](https://github.com/RandomDevelopment/asic-testbench/pull/111). Other outcomes return null. `version`, `model`, and `control_board` preserve the observed strings even when they cannot establish stock firmware. `compatibility` is always `unverified`. A confirmed result means the saved signatures agree. It does not authorize a transition, verify a chassis identity, or establish control-board compatibility.

## Support and remaining evidence

The synthetic golden tests cover an S21-shaped stock response, aftermarket lookalikes, unknown firmware, missing fields, malformed versions and JSON, contradictory labels and models, integrity failures, and raw-value retention. Sanitized read-only observations from the Antminer S21 188T running MegaMiner VNish 1.3.6 add fixture-backed aftermarket coverage. The shared stock guard returns `unsupported` when it sees the explicit VNish and MegaMiner labels in the saved `vnish-info` response. The saved diagnostics sample also returns `unsupported` for its version. The fixtures have no hardware-in-the-loop validation record. Stock Bitmain captures, stock version grammar, and other model and firmware combinations still need reviewed evidence. [Replay inventory](firmware-replay.md) · [Archive coverage gaps](../migration/previous-work-inventory.md#coverage-and-remaining-gaps)

The firmware interface in #30 remains a separate implementation under review. This parser does not replace its synthetic source assertions or widen its accepted versions. Integrating classification into planning/intake belongs to the downstream classifier in #32. Source-backed captures and separately authorized hardware validation must precede production compatibility claims.

Run the focused tests and existing quality checks in the repository's PHP 8.5 containers:

```sh
./scripts/testing/run.sh unit --filter StockFirmwareDetectionTest
./scripts/testing/run.sh format
./scripts/testing/run.sh analyse
```

The [firmware replay inventory](firmware-replay.md) adds hash-pinned golden classification inputs and documents the remaining reviewed-capture gaps. The Phase 4 pipeline retains this parser's existing confidence and evidence rules; catalog selection never turns a classifier result into hardware compatibility or execution authorization.
