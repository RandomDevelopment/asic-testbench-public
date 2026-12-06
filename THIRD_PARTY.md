# Third-Party Software and Firmware

ASIC Testbench's original source code is released under The Unlicense. That license does not relicense vendor binaries, firmware packages, trademarks, documentation, or other third-party material.

## Vendor tools

HashCore Toolkit and Braiins Toolbox remain separate vendor downloads. No release has admitted a redistributable archive for either tool. `asic-rs` `0.8.11` (Apache-2.0, pinned in [Cargo.toml](miner-agent/asic-rs/Cargo.toml) and [Cargo.lock](miner-agent/asic-rs/Cargo.lock)) is compiled into `/usr/local/bin/asic-rs-agent` inside `observation-agent`, with its upstream license notice at [docs/licenses/asic-rs.txt](docs/licenses/asic-rs.txt). See [component records](docs/licenses/components.md) for distribution status and container notices.

## Artifact Record

Every redistributed vendor-tool or firmware artifact must record:

- Vendor and product name.
- Exact version.
- Supported platform and architecture.
- Original vendor download URL.
- Retrieval date.
- Original filename.
- SHA-256 hash.
- Included vendor notices or documentation.
- ASIC Testbench releases that package it.

Release automation verifies the recorded hash before packaging or execution. Mutable unpinned download URLs are never treated as sufficient release identity.

## Firmware Packages

The firmware catalog may include MegaMiner VNish, other VNish distributions, Braiins OS, LuxOS, stock firmware, and operator-supplied packages.

Every catalog entry records its firmware family, version, supported miner and control-board combinations, artifact origin, SHA-256 hash, installation type, and compatible source-to-target drivers. Credentials and private download tokens are never committed to source control.

## Updates

Updating a third-party tool or firmware package is an explicit reviewed change. It requires new provenance, hashes, compatibility evidence, and replay or hardware-in-the-loop validation before promotion to a stable release.

## Laravel application skeleton

The initial application files come from the MIT-licensed `laravel/laravel` skeleton v13.11.0, revision `06d016a364a37430eec9cbc52209adce3d7667ce`. Its [license notice](docs/licenses/laravel-skeleton-MIT.txt) remains in the repository. Composer dependencies retain their upstream licenses and immutable references in `composer.lock`. The project Unlicense does not replace those licenses.

## Source dependency inventory

PDF reports use pinned Dompdf 3.1.6, its Composer dependencies and bundled DejaVu Sans 2.37. Their upstream licenses remain separate from The Unlicense. See [PDF dependency and font provenance](docs/licenses/report-pdf.md) and the retained [font notices](docs/licenses/dejavu-fonts.txt). Poppler is a test-image tool for offline PDF checks; its upstream notices remain in the installed Alpine packages. It is not required by the production renderer.

The [offline release tool](docs/development/releases.md) renders release notices from `composer.lock`, `package-lock.json`, the [Livewire browser asset records](docs/licenses/livewire-frontend.json), and retained upstream and manual notices. It checks exact pins, notice hashes, and license-policy exceptions. The separate SPDX 2.3 source inventory still reports missing declarations as `NOASSERTION`. See the [component records](docs/licenses/components.md) for container, OS, build tool, and historical artifact evidence. Image and appliance SBOM acceptance remains [#64](https://github.com/RandomDevelopment/asic-testbench/issues/64).
