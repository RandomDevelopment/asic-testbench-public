---
name: "miner-testing"
description: "Fix miner reports and pause handling"
status: proposal
version: "v1"
date: "2026-07-11T19:27:25.718Z"
---

# Miner Testing

Use this skill for Nick's miner test bench workflows: setting Nick's default pools for testing, running/recording miner tests, generating miner test reports, printing or taping reports to hardware, and finding prior reports by MAC.

This skill is Nick-specific. It complements `asic-rs`; it does not replace it.

## Boundary With `asic-rs`

Use `asic-rs` for live miner access and control:

- miner discovery and identification;
- status, hashrate, fans, temps, hashboards, shares, pools, firmware, serials, MACs, and control board fields;
- pool writes, pause/resume, restarts, LEDs, or power/tuning controls when supported.

Use `miner-testing` for Nick's workflow decisions around that data:

- when to set Nick's default pools;
- which private local pool template to load;
- how to structure test reports;
- how to print or preserve reports;
- how to log reports by miner MAC;
- how to phrase concise pass/fail or handoff summaries.

Do not duplicate low-level miner API details here. Call `asic-rs` first whenever live miner data or control is needed.

## Nick Default Pools

When Nick says `my pools`, `set my pools`, `default pools`, `RD pools`, `MegaMiner pools`, or gives a similar direct command for a SHA256 miner test, replace the full pool list with Nick's private default SHA256 template.

Rules:

- Load the exact template from private workspace notes, currently `TOOLS.md` under `Nick Default SHA256 Miner Pools`.
- Do not infer Nick's desired pool template from whatever pools are already on the miner.
- Do not merely expand or rewrite the worker on current customer, seller, third-party, or test pool URLs.
- Use the miner MAC suffix format from the template: lowercase MAC address with separators removed.
- Use `asic-rs` pool write support first; if unsupported, report the MCP limitation and use the established targeted fallback only for that miner.
- After writing pools, read back saved config and runtime state. Do not say done until pool config is correct and at least one intended pool is alive and accepting shares, or until the exact blocker is reported.

## Test Setup Workflow

When Nick plugs in a miner, asks to test one, or asks for a miner status/test report:

1. Discover or identify the target miner with `asic-rs` first.
2. Read identity and live state: IP, model, firmware, MAC, serials if available, control board, uptime, pools, hashrate, boards/chips, fans, temps, messages, accepted/rejected/stale/hardware-error evidence when available.
3. If the miner is paused, sleeping, stopped, in low-power mode, or otherwise not mining due to a pause/resume state, resume/unpause it through `asic-rs` when supported before judging the test. A paused miner is not a valid mining test state unless Nick explicitly asked for a paused-state report.
4. After resuming/unpausing, wait long enough for the miner to start ramping, then read live state again before drafting the report. If resume fails or the source does not support resume, report the exact blocker and do not treat pause-state zero hashrate as a hardware failure.
5. If Nick asked to set his pools, or the workflow clearly requires Nick's test pools, apply Nick's default pool template before judging mining health.
6. Let the miner run long enough to gather meaningful share/hash evidence when practical. If it is too soon, say it is still warming up and give the current evidence.
7. Separate live facts from inference. Do not declare a miner healthy or failed based only on pool config, pause state, or a short boot window.

## Report Content

For miner test reports, ASIC fault reports, mining status recaps, repair notes, handoff notes, packing reports, or reports intended to stay with a miner, include available fields:

- Target: IP, model, firmware, MAC, worker suffix, serial number when available, and control board when available.
- Runtime: uptime, mining state, current hashrate, expected hashrate, accepted/rejected/stale shares, hardware errors when available.
- Boards: expected boards/chips, working boards/chips, per-board hashrate/temperature/frequency when available.
- Cooling: fan RPMs and temperature summary.
- Pools: include pool names/status/share evidence when relevant to the test. Omit payout addresses and full worker strings by default unless Nick explicitly asks or the report is specifically about pool setup.
- Messages/errors: include exact miner messages or alerts.

Control board rule:

- Include `Control board: <value>` when the data source exposes it.
- If unavailable, include `Control board: unavailable from readback` only when the report is for hardware identification, resale, repair, or inventory handoff.
- Prefer structured `asic-rs` fields such as `control_board_version.name` over UI text scraping.
- Do not infer the control board from firmware, model, IP, or memory.

Report delivery rule:

- Always paste the complete report body into the user-visible reply when Nick asks for a report or draft report.
- Saving a report file, indexing it, or linking a filesystem path is not a substitute for printing the report in chat. Nick may not be on the same filesystem.
- If a durable file is also saved, mention the saved path only after the report body.
- Do not answer only with `saved here`, `linked here`, or a local file path unless Nick explicitly asked for path-only output.

## Printing And Tape-To-Miner Reports

If Nick asks for a printed report, printable report, paper report, tape-to-miner report, packing report, or shipping note attached to ASIC hardware:

1. Generate a text report first.
2. Paste the complete report body in chat for Nick unless he explicitly asked not to.
3. Save it to the durable per-MAC report layout.
4. Print only after the file exists.
5. Verify the printer/job path when available.
6. If printing fails, keep the saved report and log the blocker.

Do not call chat text a printed paper report. Do not call a saved path a delivered draft report.

## Durable Per-MAC Report Log

Every time a miner report is generated or printed, preserve a standing record keyed by miner MAC address.

Storage layout:

- Text report files: `/home/user/.openclaw/workspace/state/miner-reports/<mac_key>/<timestamp>-<ip-or-label>.txt` for new reports.
- SQLite index: `/home/user/.openclaw/workspace/state/miner-reports/miner_reports.sqlite3`.

`mac_key` is the lowercase MAC address with separators removed, for example `02:00:00:00:D8:4C` becomes `020000003096`.

If a legacy report already exists outside the per-MAC directory, keep it in place and index its actual path. Do not move or delete old report files just to normalize layout.

Create the SQLite table if missing:

```sql
CREATE TABLE IF NOT EXISTS miner_reports (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  created_at TEXT NOT NULL,
  mac TEXT NOT NULL,
  mac_key TEXT NOT NULL,
  ip TEXT,
  model TEXT,
  firmware TEXT,
  worker_suffix TEXT,
  report_path TEXT NOT NULL,
  printer TEXT,
  print_job_id TEXT,
  status_summary TEXT,
  hashrate_ths REAL,
  accepted INTEGER,
  rejected INTEGER,
  temps_c TEXT,
  fans_rpm TEXT,
  notes TEXT
);
```

Create this index if missing:

```sql
CREATE INDEX IF NOT EXISTS idx_miner_reports_mac_key_created_at
ON miner_reports(mac_key, created_at DESC);
```

Use `sqlite3` CLI if installed. If unavailable, use Python standard-library `sqlite3`. Do not fail the report workflow just because the CLI is unavailable.

Insert or update the row after the report text file is written. If printing is requested, capture printer and job id when available.

## Report Lookup

When Nick asks for an old miner report, report history, standing record, or report by MAC, search the SQLite index by:

1. exact normalized `mac_key`;
2. exact colon-form MAC;
3. recent IP address if MAC is not known;
4. worker suffix if it follows the normalized MAC convention.

Return the latest matching report first, then mention how many older records exist for the same `mac_key`.

## Reporting Back To Nick

Keep confirmations short and proof-oriented:

- for pool work: IP, model, worker suffix, active pool, accepted shares, hashrate, and any dead intended pools;
- for testing: short status plus the evidence that supports it;
- for reports: paste the full report body first, then mention saved/indexed paths or print job verification;
- for printing: report path and print job verification, or exact print blocker.

If a command fails or a source is unavailable, report the exact tool/path used and the exact blocker. Do not smooth over missing evidence.
