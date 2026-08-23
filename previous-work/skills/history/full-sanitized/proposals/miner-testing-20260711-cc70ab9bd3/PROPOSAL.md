---
name: "miner-testing"
description: "Script pipeline plus VNish default auth"
status: proposal
version: "v3"
date: "2026-07-11T23:20:42.992Z"
---

# Miner Testing Skill Update Proposal

## Script Pipeline Rule

Miner testing and report generation should be built around small reusable scripts whenever possible. Prefer this pipeline:

1. `scripts/fetch_miner_snapshot.py` gathers source data from asic-rs first and firmware APIs as fallback.
2. `scripts/build_miner_report_params.py` converts the snapshot into strict report params.
3. `scripts/render_miner_report.py` renders the deterministic one-page customer report.

Do not hand-format the printable report body unless the scripts are unavailable, and if that happens, say the exact blocker.

## Authentication Rule For VNish

For VNish/Hashcore miners, if direct firmware API access needs web authentication after a fresh install, try the known fresh-install default password `admin` when appropriate. Do not expose stored passwords or browser/session storage in customer reports. If authentication fails, report that the VNish API fallback is blocked by auth and continue with asic-rs evidence only.

## Customer-Facing Report Rule

Default customer-facing report output must not include:

- assistant attribution such as `Tech: OpenClaw`;
- internal tool notes such as `asic-rs restart returned success:false`;
- operational audit lines such as `Actions done:`;
- repair-context phrases such as `after PSU swap` or `after 20 min burn-in` in the status line;
- pool identity, pool hostnames, worker strings, accepted shares, rejected shares, or backup-pool status.

Pool checks are still part of testing, but they are internal verification only unless Nick explicitly asks for a technical/internal report.

## Board And Temperature Source Rule

Prefer asic-rs for board, chip, and temperature data. If asic-rs high-level fields are empty or null but the miner web panel shows the data, do not write `not exposed by readback` until checking the firmware API directly.

For VNish/Hashcore miners, use `/api/v1/summary` as the fallback source for:

- chain state;
- per-chain hashrate;
- PCB temperature min/max;
- chip temperature min/max;
- chip status counts;
- fan RPM and duty;
- miner state and restart count.

Only print unavailable wording after both asic-rs and the relevant firmware API fail to provide the field.

## Board Detail Rule

If board/chip details are exposed by asic-rs or a firmware API, print a compact board line that is accurate to the available data. Examples:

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

1. Gather live miner data with `scripts/fetch_miner_snapshot.py --ip <ip>`.
2. Verify pools internally when testing, but do not include pool identities or shares in customer-facing reports.
3. Build strict params with `scripts/build_miner_report_params.py --snapshot <snapshot.json> --output <params.json>`.
4. Render with `python3 scripts/render_miner_report.py --input <params.json>`.
5. Paste the rendered report body in chat for Nick to review.
6. Save/index/print the exact rendered body when requested.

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

## Iteration Rule

When Nick asks to adjust report wording or data sourcing, update the script/template via Skill Workshop proposal so future reports stay deterministic. Do not make one-off wording changes only in chat unless Nick is explicitly reviewing a draft.
