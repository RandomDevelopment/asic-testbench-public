---
name: "miner-testing"
description: "Nick ASIC test workflow: pools, live checks, reports, printing, and per-MAC records."
status: proposal
version: "v1"
date: "2026-07-13T00:01:49.987Z"
---

# Miner Testing

Use this skill for Nick/MegaMiner miner workflows: applying Nick's default pools, test bench checks, customer-ready miner reports, report generation, report printing, tape-to-miner reports, packing/shipping notes attached to ASIC hardware, per-MAC report logs, and report lookup by MAC.

Use `asic-rs` through MCP for live miner access whenever possible. `asic-rs` owns generic miner access and control; this skill owns Nick's business workflow, pool templates, report policy, and persistence/printing behavior.

## Boundaries

`miner-testing` owns:

- Nick default SHA256 pool template;
- test-bench flow and acceptance checks;
- report generation and report wording;
- customer-facing vs internal report content rules;
- printing and tape-to-miner paperwork;
- per-MAC report history and lookup;
- packaging or shipping notes attached to ASIC hardware.

`asic-rs` owns:

- discovery and identity checks;
- live miner polling;
- current pool reads;
- supported pool writes and controls;
- exact MCP limitation reporting.

Do not duplicate this workflow in separate miner report or miner printing skills.

## Nick Default SHA256 Pool Template

When Nick says to set `my pools`, `MegaMiner pools`, `RD pools`, or equivalent on a SHA256 miner, replace the full pool list with this template. Do not merely change workers on third-party/customer pools currently configured on the miner.

Use `<mac_suffix>` as the miner MAC lowercased with separators removed. Example: `02:00:00:00:0A:EB` becomes `020000009a5b`.

Primary:

- URL: `stratum+tcp://pool1.example.invalid:3333`
- Worker: `REDACTED_POOL_ACCOUNT.BuyMinersFromMegaMiner.Market.<mac_suffix>`
- Password: `X`

Backup 1:

- URL: `stratum+tcp://pool2.example.invalid:3333`
- Worker: `REDACTED_POOL_ACCOUNT.BuyMinersFromMegaMiner.Market.<mac_suffix>`
- Password: `x`

Backup 2:

- URL: `stratum+tcp://pool3.example.invalid:3333`
- Worker: `REDACTED_POOL_ACCOUNT.BuyMinersFromMegaMiner.Market.<mac_suffix>`
- Password: `x`

Before writing pools:

1. Read miner identity and MAC with `asic-rs` MCP where available.
2. Read existing pools.
3. Confirm the target is the intended miner.
4. Use `set_pools` only when the miner capabilities indicate pool writing is supported.
5. If MCP cannot write pools, report the exact limitation and use a narrow firmware/API fallback only for the targeted miner.
6. After writing, reread saved pools and runtime pool/share state when available.
7. Report whether the primary is active/alive and accepting shares, or whether a backup is active.

## Script Pipeline

Prefer reusable scripts for deterministic test reports:

1. `scripts/fetch_miner_snapshot.py --ip <ip>` gathers source data from `asic-rs` first and firmware APIs as fallback.
2. `scripts/build_miner_report_params.py --snapshot <snapshot.json> --output <params.json>` converts the snapshot into strict report params.
3. `python3 scripts/render_miner_report.py --input <params.json>` renders the deterministic one-page customer report.

Do not hand-format the printable report body unless the scripts are unavailable. If unavailable, say the exact blocker.

## Authentication Rule For VNish

For VNish/Hashcore miners, if direct firmware API access needs web authentication after a fresh install, try the known fresh-install default password `admin` when appropriate. Do not expose stored passwords or browser/session storage in customer reports. If authentication fails, report that the VNish API fallback is blocked by auth and continue with `asic-rs` evidence only.

## Customer-Facing Report Rule

Default customer-facing reports must not include:

- assistant attribution such as `Tech: OpenClaw`;
- internal tool notes such as `asic-rs restart returned success:false`;
- operational audit lines such as `Actions done:`;
- repair-context phrases such as `after PSU swap` or `after 20 min burn-in` in the status line;
- pool identity, pool hostnames, worker strings, accepted shares, rejected shares, or backup-pool status.

Pool checks are still part of testing, but they are internal verification only unless Nick explicitly asks for a technical/internal report.

## Board And Temperature Source Rule

Prefer `asic-rs` for board, chip, and temperature data. If `asic-rs` high-level fields are empty or null but the miner web panel shows the data, do not write `not exposed by readback` until checking the firmware API directly.

For VNish/Hashcore miners, use `/api/v1/summary` as the fallback source for:

- chain state;
- per-chain hashrate;
- PCB temperature min/max;
- chip temperature min/max;
- chip status counts;
- fan RPM and duty;
- miner state and restart count.

Only print unavailable wording after both `asic-rs` and the relevant firmware API fail to provide the field.

## Board Detail Rule

If board/chip details are exposed by `asic-rs` or a firmware API, print a compact board line that is accurate to the available data. Examples:

```text
Boards: 3/3 mining, chip map 377/378 non-red
```

or, when exact chips are cleanly available:

```text
Boards: 3/3 active, chips 378/378
```

If board/chip details are truly unavailable after fallback checks, print:

```text
Boards: not available from API
```

For board hash detail:

- if available: `Board hash: B1 32.10, B2 32.83, B3 30.23 TH/s`
- if unavailable after fallback checks: `Board hash: not available from API`

For temperatures:

- if available: `Temps: PCB 40-54 C, chip 55-69 C`
- if unavailable after fallback checks: `Temps: not available from API`

## Runtime Rule

Runtime is controlled by rigid params, not hand judgment:

- `runtime_minutes` is required and must be numeric.
- `runtime_mode` is required and must be `auto`, `show`, or `hide`.
- `runtime_display` is required and is the exact printed value, for example `20 min`, `1 hr 12 min`, or `N/A`.
- If `runtime_mode` is `auto`, print runtime only when `runtime_minutes >= 10`.
- If `runtime_mode` is `show`, print runtime regardless of duration.
- If `runtime_mode` is `hide`, omit runtime regardless of duration.
- Human override means setting `runtime_mode` to `show` or `hide` before rendering.

## Required Flow

1. Gather live miner data with `scripts/fetch_miner_snapshot.py --ip <ip>` or direct `asic-rs` MCP if this is not a report task.
2. Verify pools internally when testing, but do not include pool identities or shares in customer-facing reports.
3. Build strict params with `scripts/build_miner_report_params.py --snapshot <snapshot.json> --output <params.json>`.
4. Render with `python3 scripts/render_miner_report.py --input <params.json>`.
5. Paste the rendered report body in chat for Nick to review.
6. Save/index/print the exact rendered body when requested.
7. After any write/control action, verify by rereading miner state when possible before saying complete.

## Strict Report Param Contract

The report params JSON must contain exactly these top-level keys:

```text
date
unit
ip
mac
firmware
control
worker_suffix
runtime_minutes
runtime_display
runtime_mode
status
hashrate_current_ths
hashrate_target_ths
power_w
efficiency_j_th
boards_summary
board_hashes
temps
fans_rpm
errors
fault_light
result
```

No extra keys are allowed. Missing fields fail the render.

## Printing And Per-MAC Records

When Nick asks to print, attach, tape, pack, ship, or look up miner reports:

- use this skill, not separate printing/reporting skills;
- print only the exact reviewed/rendered body unless Nick asks for changes;
- verify the print job or destination when a verification path exists;
- store or index reports by MAC when requested or when the report is meant to stay with a miner;
- do not put customer-facing reports in the `asic-rs` repo or skill folder.

## Iteration Rule

When Nick asks to adjust report wording or data sourcing, update the script/template through Skill Workshop so future reports stay deterministic. Do not make one-off wording changes only in chat unless Nick is explicitly reviewing a draft.
