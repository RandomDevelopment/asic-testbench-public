# Previous Miner-Testing Work

This directory preserves reusable, public-safe parts of the miner-testing work that predates ASIC Testbench.

The export deliberately has two tiers:

1. Tracked material in this directory is safe to review and borrow from.
2. Exact raw exports are under the ignored `previous-work-private/` tree in the working copy. They include every located script and skill version, including files that contain real pool configuration, payout addresses, credentials, internal addresses, MAC addresses, private firmware locations, or customer evidence. Those files must not enter Git history.

The raw archive has a content-addressed manifest at `previous-work-private/manifest.json`. As of 2026-08-22 it contains 268 files: 48 Python, 25 PowerShell, 12 Bash, 1 JavaScript, 71 Markdown, 104 JSON, 6 Python bytecode files, and 1 text file.

## Tracked material

- `scripts/report-pipeline/`: public-safe copies of the deterministic report parameter builder, live snapshot fetcher, and text renderer, plus a synthetic example updated to the renderer's current contract.
- `scripts/full-sanitized/`: path-preserving sanitized copies of all 86 located Python, Bash, PowerShell, and JavaScript source files, including duplicate and historical proposal versions.
- `skills/snapshots/2026-08-22/`: snapshots of the three active skills that governed miner access, testing, and Windows Hashcore operations. One private firmware source link was redacted from the Windows skill.
- `skills/history/skill-workshop-index.tsv`: metadata-only index of all 61 located Skill Workshop proposals.
- `skills/history/full-sanitized/`: full sanitized contents for 6 source skill snapshots, all 61 proposals, and 38 recoverable rollback versions.
- `SANITIZATION-MANIFEST.json`: source and sanitized SHA-256 provenance plus replacement counts for every exported file.
- `../docs/migration/legacy-miner-testing-lessons.md`: purposes, useful routines, known quirks, failure modes, and confirmation requirements.
- `../docs/migration/legacy-script-catalog.md`: file-by-file purpose, quirks, safety status, and migration value.
- `../docs/migration/previous-work-inventory.md`: source-by-source inventory and disposition.

## Rules for borrowing code

- Treat old scripts as evidence and prototypes, not production-safe adapters.
- Replace hardcoded IPs, subnets, pools, usernames, passwords, firmware paths, model names, and timeouts with configuration.
- Verify a single target by stable identity before every mutation.
- Require operation readback, not only a successful process exit.
- Keep public fixtures synthetic. Never promote raw reports or diagnostic bundles without redaction and review.
- Preserve the evidence that proves a test result. Do not copy only the final PASS or FAIL label.

The current project specification and safety model take precedence over every archived routine.
