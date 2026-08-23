# Full Sanitized Legacy Script Archive

This directory contains a path-preserving sanitized copy of every located legacy source file with one of these extensions:

- `.py`
- `.sh`
- `.ps1`
- `.mjs`

The archive contains 86 source files from the OpenClaw controller, Windows11Games VM, current skill bundles, Skill Workshop proposal bundles, ASIC.rs cleanup work, one-off report state work, and L3 experiments.

Duplicate and superseded copies are intentionally retained. Their relative paths show which system or historical proposal supplied each version.

`VERSION-GROUPS.tsv` groups all copies by exact source SHA-256 so agents can identify identical deployments and concentrate their comparisons on actual content drift.

## Safety

These files are historical reference material. Sanitization replaces live values with tokens or deterministic test values, so many scripts will not execute without configuration and review.

Replaced data classes include:

- private IPv4 addresses and MAC identities;
- passwords, tokens, credential arrays, and credential-bearing arguments;
- pool URLs, pool accounts, workers, and usernames;
- private source links;
- email addresses, phone numbers, session UUIDs, and printer identifiers.

The exact source hash and sanitized output hash for every file are recorded in `../../SANITIZATION-MANIFEST.json`. Exact unsanitized originals remain in the ignored local archive and can be correlated by source SHA-256.

Do not restore a redacted value from another legacy file. Convert the routine to use the application's configuration, secret store, target manifest, and typed adapter contracts.
