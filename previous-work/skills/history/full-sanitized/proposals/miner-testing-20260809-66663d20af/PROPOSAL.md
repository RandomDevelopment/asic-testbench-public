---
name: "miner-testing"
description: "Use last-running J/TH and avoid false fan-fault claims after safety stops."
status: proposal
version: "v1"
date: "2026-08-09T00:58:16.744Z"
---

# Miner Testing

Use this skill for Nick/MegaMiner miner workflows: applying Nick's default pools, test bench checks, customer-ready miner reports, report generation, report printing, tape-to-miner reports, packing/shipping notes attached to ASIC hardware, per-MAC report logs, and report lookup by MAC.

Use `asic-rs` through MCP for live miner access whenever possible. `asic-rs` owns generic miner access and control. This skill owns Nick's business workflow, pool policy, report policy, printing, persistence, and completion-message behavior.

## Boundaries

`miner-testing` owns:

- Nick default SHA256 pool workflow;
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

When Nick says to set `my pools`, `MegaMiner pools`, `RD pools`, or equivalent on a SHA256 miner, replace the full pool list with Nick's default SHA256 pool template. Do not merely change workers on third-party/customer pools currently configured on the miner.

The exact pool template lives in `pools.txt` in this skill folder. Load that file only when a task needs Nick's default pool details. Keep literal pool URLs and worker templates out of `SKILL.md` so Skill Workshop can update this skill without scanner quarantines caused by pool-protocol literals.

Use `<mac_suffix>` as the miner MAC lowercased with separators removed. Example: `02:00:00:00:0A:EB` becomes `020000009a5b`.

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

## Watch Report And Pause Command

Use this flow when Nick asks to monitor a miner until it has tested good for a minimum runtime, then produce a report and stop it to save electricity. Trigger phrases include `watch this miner`, `test for 30 minutes`, `report then pause`, `pause after test`, `save electricity after the test`, or equivalent.

Default command shape:

```text
WATCH MINER TEST <ip> [model/hashrate] [duration]
```

Default behavior unless Nick says otherwise:

- poll interval: every 5 minutes;
- minimum good runtime: 30 minutes;
- acceptable hashrate: at least 90% of the stated model hashrate;
- require mining to be true;
- require all expected boards active when board count is exposed;
- require all expected chips non-red/working when chip map is exposed;
- require no critical errors or critical messages;
- generate and send the miner test report when the threshold is met;
- save/index the final report by MAC when the MAC is known;
- read back the SQLite row for durable reports and include the row ID in the completion message;
- pause/stop mining immediately after the report is sent;
- verify the pause by rereading miner state;
- remove the temporary monitor job after success;
- stay quiet until success or a real failure/blocker occurs.

Setup flow:

1. Confirm the target miner identity through `asic-rs` MCP before scheduling.
2. Capture IP, detected model, firmware family, algorithm, current hashrate, board count, chip count, uptime, and whether pause is supported.
3. If model hashrate is known from Nick's words, use that target. If not, infer conservatively from detected model only when obvious and say the target used.
4. Create a temporary cron/agent job that omits `payload.model` so OpenClaw uses the current default model.
5. The job must include its threshold logic in the prompt/payload, including runtime, hashrate, board/chip, error, reporting, SQLite readback, pause, verification, and self-removal requirements.
6. After creating the job, read it back and verify schedule, next run, and that no stale explicit model is present.
7. Tell Nick the job ID, schedule, threshold logic, and that the miner has not been paused unless it already met the threshold.

Report flow at threshold:

1. Re-poll the miner through `asic-rs` MCP first.
2. Use firmware API fallback for missing board, chip, temperature, MAC, or control-board fields when appropriate.
3. Build the deterministic report through the script pipeline when available.
4. Send Nick the report in Telegram before pausing.
5. Do not include internal audit lines such as `Internal: pausing the miner now` in the customer-facing report.
6. Preserve the threshold snapshot used to decide pass/fail before pausing the miner. Use `asic-rs` wattage and efficiency from that pre-pause mining snapshot when they are present.
7. Do not overwrite mining-time power or efficiency with a later post-pause `0 W`, stopped-state `0 W`, or null-efficiency readback.
8. Print `not available from API` only when the pre-pause `asic-rs` snapshot and any relevant firmware fallback both lack a usable value. Never print `0 W` or `0.00 J/TH` for a passing mining report unless that value is verified from the pre-pause mining snapshot or a real meter/source.
9. Use result wording such as `30 min test passed` when the threshold was met.
10. Before saying the test/report is fully complete, save the report under the per-MAC state folder, insert/read back the SQLite row, and record the row ID or exact indexing blocker in the user-facing completion.

## VNish Power And Efficiency Source Rule

For VNish/Hashcore miners, check `/api/v1/model` when `/api/v1/summary` returns `power_consumption: 0`, `power_usage: 0`, or `power_efficiency: 0.0` during a passing mining snapshot.

- If `/api/v1/model` reports `overclock.power_metering: false`, treat power and J/TH as not usable from the miner API even though the `power_efficiency` key exists.
- In internal notes, say `VNish exposes power_efficiency, but power metering is disabled and the API returned 0.0 while hashing`.
- In customer-facing reports, avoid the misleading phrase `not available from API` when the field exists but is unusable. Prefer `not metered by miner API` for both power and efficiency.
- Never print `0 W` or `0.00 J/TH` on a passing mining report when the miner is hashing and `/api/v1/model` says `power_metering: false`.
- If `/api/v1/model` reports `power_metering: true` and `/api/v1/summary` still returns zero values while hashing, preserve the snapshot and flag it as an API inconsistency instead of silently replacing it with unavailable wording.
- Update `build_miner_report_params.py` to load the firmware model endpoint in snapshots and map this case to `not metered by miner API` rather than `not available from API`.

## Failed-Report Power, Efficiency, Fan, And Overheat Rule

For a failed report produced after a firmware safety stop, preserve both the terminal stopped snapshot and the latest trustworthy nonzero mining snapshot.

- If the terminal snapshot reports 0 W, 0 TH/s, or 0.0 J/TH because the miner stopped itself, do not claim that power or efficiency is unavailable when a prior persisted running snapshot exposed those fields.
- Print the last-running value with an explicit qualifier such as `264.21 J/TH at last running sample`; never present a warm-up/startup efficiency value as normal operating efficiency.
- Keep terminal stopped-state hashrate, boards, chips, temperatures, errors, and failure code clearly identified as terminal facts.
- Do not infer that a fan failed merely because every fan reads 0 RPM after a safety stop.
- Name a specific fan as faulty only when a running-state snapshot, firmware status, or error message identifies that fan by position or shows a materially abnormal RPM relative to the others.
- If all fans were spinning at comparable RPM before shutdown and firmware still reports each fan status as okay, state `No failed fan identified`.
- Identify the overheated hashboard or chain separately when firmware exposes it. A chain overheat is not evidence of a particular fan failure.
- Failed-report result wording must name only the verified fault. Use wording such as `FAILED - hashboard 2 chip overheat; fan fault not identified` instead of `physical cooling/fan inspection required` when no fan fault was actually observed.

## Pause Flow After Report

1. Use `asic-rs` MCP pause/stop controls when supported.
2. If MCP cannot pause the miner, report the exact limitation and use a narrow firmware/API fallback only for the target miner.
3. Reread miner state after the pause.
4. Do not say complete until `is_mining=false`, paused/stopped state, or an equivalent verified non-mining state is observed.
5. If pause verification fails, warn Nick immediately because power may still be in use.

## Failure And Cleanup Rules

- If the monitor job fails or times out, inspect before retrying and verify whether any actions already happened.
- Remove broken/stale monitor jobs once they are no longer needed.
- Never leave a repeating monitor active after the miner has passed and been paused.
- Save/index the final report by MAC when the MAC is known.
- If SQLite indexing fails, preserve the report text in the per-MAC folder and report the exact blocker.
- If Nick asks to print after the report, print the corrected final report and verify the print queue.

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
6. Save/index/print the exact rendered body when requested or when the report is meant to stay with a miner.
7. For durable reports, read back the row from `/home/user/.openclaw/workspace/state/miner-reports/miner_reports.sqlite3` and include the row ID, MAC key, and report path in the completion message.
8. If SQLite indexing is skipped or fails, say that plainly with the exact blocker before claiming completion.
9. After any write/control action, verify by rereading miner state when possible before saying complete.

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
- for printed, taped, attached, packed, shipped, or otherwise durable miner reports, copy the exact final report into `/home/user/.openclaw/workspace/state/miner-reports/<mac_suffix>/` and insert/read back a row in `/home/user/.openclaw/workspace/state/miner-reports/miner_reports.sqlite3` before saying the report is fully saved;
- include SQLite readback proof in the user-facing completion: row ID, MAC key, and report path;
- if SQLite indexing fails, say the exact blocker and still preserve the report text in the per-MAC state folder when possible;
- do not put customer-facing reports in the `asic-rs` repo or skill folder.

## Completion Message Rule

For any miner-test report that is printed, taped, packed, shipped, or otherwise meant to stay with a miner, the final Telegram/status message must include:

- pass/fail or blocked result;
- MAC and IP;
- report path;
- SQLite row ID from a readback query, or the exact SQLite blocker;
- print job ID when printed;
- pause/stop verification state when the miner was supposed to be stopped.

Do not silently save to SQLite. Nick should not have to ask whether the row exists.

## Iteration Rule

When Nick asks to adjust report wording or data sourcing, update the script/template through Skill Workshop so future reports stay deterministic. Do not make one-off wording changes only in chat unless Nick is explicitly reviewing a draft.
