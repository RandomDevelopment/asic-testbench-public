# Third-Party Software and Firmware

ASIC Testbench's original source code is released under The Unlicense. That license does not relicense vendor binaries, firmware packages, trademarks, documentation, or other third-party material.

## Planned Redistributed Tools

ASIC Testbench releases may redistribute the following tools as pinned third-party artifacts:

- HashCore Toolkit.
- Braiins Toolbox.

Braiins Toolbox is free to use but closed source. HashCore Toolkit is distributed by HashCore as a free product. Neither tool is represented as original ASIC Testbench source code.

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

The [offline release tool](docs/development/releases.md) can produce a deterministic SPDX 2.3 inventory from `composer.lock` and `package-lock.json`. It includes development dependencies and preserves declared license information. It does not supply complete upstream notice text, resolve redistribution rights, inventory installed OS packages or establish an image/appliance SBOM. `NOASSERTION` fields require review before release. OpenSSL is a tool dependency of the offline verifier and repository test image; it retains its upstream license. No vendor tool or firmware binary is added by these release tools.
