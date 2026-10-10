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
