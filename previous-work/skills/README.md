# Skill Archive

The exact current skills and all located historical versions were exported from the OpenClaw controller on 2026-08-22.

## Current snapshots

| Snapshot | Historical responsibility | Notes |
|---|---|---|
| `asic-rs` | MCP-first miner discovery, identity, telemetry, pool reads and writes, and supported controls | Intentionally thin. MegaMiner test policy belongs to `miner-testing`. |
| `miner-testing` | Target verification, pool policy, firmware gates, timed testing, deterministic reports, SQLite history, printing, and final pause verification | The literal private pool template is not included. |
| `windows11games-game-control` | Windows VM and Hashcore CLI routing, model-exact firmware selection, and post-install verification | A private firmware-source link was redacted. The bundled VM helper was not copied because its historical version embedded an infrastructure password. |

These are historical snapshots, not automatically loaded project skills. They capture the operating policy that the new application must either preserve or explicitly supersede.

## Historical versions

The ignored raw archive contains 61 complete Skill Workshop proposal directories:

| Skill | Applied | Quarantined | Rejected | Stale | Total |
|---|---:|---:|---:|---:|---:|
| `asic-rs` | 9 | 1 | 0 | 2 | 12 |
| `miner-testing` | 21 | 3 | 8 | 3 | 35 |
| `windows11games-game-control` | 10 | 0 | 4 | 0 | 14 |
| Total | 40 | 4 | 12 | 5 | 61 |

Each raw proposal preserves its proposed `SKILL.md`, metadata, scan state, disposition, and, when available, rollback content with the prior version. The tracked TSV index exposes public-safe metadata and goals. The tracked `history/full-sanitized/` tree now also includes all 61 full proposals and 38 recoverable prior versions from rollback records.

Important design changes visible in the history include:

- separating generic ASIC.rs access from business-specific test policy;
- moving literal pool configuration out of reusable skill bodies;
- changing report generation into a strict builder and renderer pipeline;
- making report printing, SQLite readback, and pause verification part of completion;
- preventing stopped-state telemetry from being reported as live hardware failure;
- adding serial, owner, sticker rating, identity, and pre-print acceptance gates;
- moving Hashcore work from fragile GUI automation to a script-first, model-exact CLI path;
- requiring MegaMiner branding, control-board compatibility, version, and post-install readback.

Rejected, stale, and quarantined proposals are useful counterexamples. Their status must be retained when another agent evaluates them.
