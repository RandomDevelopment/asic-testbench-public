---
name: "miner-testing"
description: "Verify identity, ownership, control, test state, and board evidence before miner reports are printed."
status: proposal
version: "v1"
date: "2026-08-15T18:56:49.980Z"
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


### Reusable Pool-Setting Script

Use the reusable Windows11Games pool orchestrator when the test workflow is running from Windows11Games, during firmware transitions, or when a deterministic firmware/API fallback is needed:

```text
C:\Users\Windows11Games\Desktop\Set-MegaMiner-Pools.ps1
```

Canonical source:

```text
/home/user/.openclaw/workspace/scripts/set_megaminer_pools.ps1
```

The script defaults to dry-run. Verify the single miner identity and MAC with asic-rs first, run the script without `-Execute`, inspect the complete proposed three-pool replacement and MAC-derived worker suffix, then rerun the same validated command with `-Execute` when the pool change is authorized.

The script must replace the complete pool list, derive the worker suffix from the live MAC, and read back the saved configuration. After it succeeds, independently reread pools and runtime share state through asic-rs when available. Do not use it against a range or more than one miner.

The S21 firmware orchestrator below calls this pool script between firmware transitions. Do not duplicate those intermediate pool writes outside the firmware orchestrator.

## Script Pipeline

Prefer reusable scripts for deterministic test reports:

1. `scripts/fetch_miner_snapshot.py --ip <ip>` gathers source data from `asic-rs` first and firmware APIs as fallback.
2. `scripts/build_miner_report_params.py --snapshot <snapshot.json> --output <params.json>` converts the snapshot into strict report params.
3. `python3 scripts/render_miner_report.py --input <params.json>` renders the deterministic one-page customer report.

Do not hand-format the printable report body unless the scripts are unavailable. If unavailable, say the exact blocker.

## Authentication Rule For VNish

For VNish/Hashcore miners, if direct firmware API access needs web authentication after a fresh install, try the known fresh-install default password `admin` when appropriate. Do not expose stored passwords or browser/session storage in customer reports. If authentication fails, report that the VNish API fallback is blocked by auth and continue with `asic-rs` evidence only.


## S21 MegaMiner VNish Firmware Orchestrator

When an S21 needs MegaMiner VNish installed, reinstalled, upgraded, downgraded, or enforced at a requested version, use:

```text
C:\Users\Windows11Games\Desktop\Enforce-MegaMiner-VNish.ps1
```

Canonical source:

```text
/home/user/.openclaw/workspace/scripts/enforce_megaminer_vnish.ps1
```

This applies when the S21 currently runs stock Bitmain, another VNish version or brand, Braiins OS, or LuxOS. Do not substitute an ad hoc Hashcore command, manual web upload, public VNish image, or another reseller's VNish build.

Before invoking it:

1. Use asic-rs to verify the exact single target IP, MAC, model, control board, current firmware, and pools.
2. Pass the verified identity through `-AsicRsIdentityJson`.
3. Pass `-FirmwareVersion` when Nick names a version such as `1.2.7`, `1.2.8`, or `1.3.3`. Use `latest`, or omit the parameter, only when Nick wants the highest compatible local MegaMiner build.
4. Verify the requested local image is MegaMiner branded. If the exact requested version is absent, stop. Never substitute public VNish or another reseller image.
5. Supply the verified current S21 Bitmain production image and its expected version. Do not infer that an arbitrary local image is the latest correct Bitmain bridge.
6. Run without `-Execute` first. Inspect the full dry-run, exact identity, selected images, versions, transition plan, and Hashcore state.
7. For an authorized firmware request, rerun the same validated command with `-Execute`.

The orchestrator owns the full transition:

- detect stock Bitmain, VNish, Braiins OS, or LuxOS;
- use the supported uninstall or restore endpoint for the detected custom firmware;
- return to stock and install the supplied current Bitmain firmware;
- call `Set-MegaMiner-Pools.ps1` between reverts, flashes, and upgrades;
- install only the selected MegaMiner VNish image;
- validate `build_name=megaminer`, requested version, S21 model, and control board;
- reset VNish settings to defaults and then restore and verify MegaMiner pools;
- close Hashcore only immediately before CLI use when necessary;
- restart Hashcore only if it was running at launch and the orchestrator closed it;
- produce timestamped stage output and persistent run/failure logs under:
  `C:\Users\Windows11Games\Desktop\Firmware-Install-Logs`.

The low-level helper is:

```text
C:\OpenClaw\Hashcore\hashcore_vnish_install.ps1
/home/user/.openclaw/workspace/scripts/hashcore_vnish_install.ps1
```

The firmware orchestrator calls this helper. Miner-testing should not bypass the orchestrator and invoke the helper directly except for narrow troubleshooting that does not flash a miner.

After success, independently verify through asic-rs and the VNish API: IP, MAC, model, control board, MegaMiner branding, requested version, pools, mining state, and any reported errors. Do not treat the miner as production-ready until this readback passes.

If identity differs, branding is ambiguous, the requested image is missing, source firmware is unknown, a vendor uninstall fails, or the script rejects the workflow, stop and report the exact error and transcript path. Log model-specific failures for future procedure work.

This orchestrator is intentionally S21-only. Other models require a separately verified model-specific workflow.

## VM 111 Easy-Test Automation For S21 And S19j Pro

For repeatable S21 or S19j Pro preparation and testing from OpenClaw VM 111, use `/home/user/.openclaw/workspace/scripts/easy_miner_test.sh`. Read `/home/user/.openclaw/workspace/scripts/easy_miner_test.README.md` for arguments, prerequisites, paths, timeouts, retries, outputs, exit codes, and examples.

The controller keeps one ASIC.rs MCP process open, creates an exact ASIC.rs-verified manifest, starts or resumes Windows11Games VM 108 when necessary, runs multi-miner PowerShell Pools and VNish batches, performs deterministic brand, board, and operational stabilization checks, collects at least 30 minutes of machine-reported runtime, finalizes reports and SQLite rows, prints when enabled, then pauses and verifies each prepared miner unless Nick explicitly requested otherwise.

Dry-run one miner:

```bash
/home/user/.openclaw/workspace/scripts/easy_miner_test.sh --target 192.0.2.171
```

Execute one miner:

```bash
/home/user/.openclaw/workspace/scripts/easy_miner_test.sh --target 192.0.2.171 --firmware-version 1.3.3 --execute
```

Repeat `--target` for multiple miners. With no target, discovery scans `192.0.2.220/22`. When an authorized run includes `--execute`, do not add an extra confirmation pause between the validated gates and the scripted pool/firmware stages.

Required safeguards:

- only ASIC.rs-verified S21 and S19j Pro identities enter the manifest;
- Windows receives the exact manifest and may not broaden it;
- only MegaMiner-branded VNish images are permitted;
- unsupported models, unknown boards, ambiguous images, or missing images stop safely;
- the hardcoded Canaan Nano MAC is always excluded;
- waits and retries are bounded;
- post-write and post-flash readback is required;
- partial logs and artifacts remain on failure or interruption.

S21 uses `Enforce-MegaMiner-VNish.ps1`. S19j Pro uses the Hashcore helper only from a verified supported source workflow. Braiins, LuxOS, and unknown S19j Pro sources remain refused until their exact uninstall paths are verified.

### VNish 1.3.3 Linux Pre-Test Setting Gate

Before stabilization and the 30-minute timed test, the deterministic Bash runner must inspect MegaMiner VNish 1.3.3 S21 and S19-family targets through the authenticated VNish HTTP API from Linux.

- Set `miner.misc.ignore_broken_sensors=true`, which is the web UI toggle labeled `Ignore non-functional temperature sensors`.
- Do not use Hashcore or Windows for this settings step.
- Read the complete existing `miner.misc` object first, preserve every unrelated value, and write only when the target setting is false.
- If the settings response requires a mining restart or system reboot, perform exactly that API action before stabilization.
- Re-authenticate after the apply action and require exact readback of the enabled setting.
- Verify unrelated `miner.misc` values did not change.
- Record the prior value, verified value, model, firmware version, transport, and apply action in the run artifacts.
- Fail closed before the timed test if authentication, write, apply, or readback fails.
- Skip the rule on firmware versions other than 1.3.3 unless a later version has been separately verified and added to the deterministic rule.

### Windows And QGA Proof Rules

Before Pools or VNish, QGA verifies `Invoke-MegaMiner-Test-Preparation.ps1`, `Set-MegaMiner-Pools.ps1`, `Enforce-MegaMiner-VNish.ps1`, and `hashcore_vnish_install.ps1`.

Every QGA response must contain `exited=1` and a numeric guest `exitcode`. Transport success alone is not PowerShell success. Each batch must emit valid `MM_PREP_RESULT_JSON`, report the exact manifest target count, match DRY_RUN or EXECUTE mode, and report zero per-miner failures. Missing scripts, malformed QGA JSON, absent result markers, wrong counts, or nonzero failures stop the Bash workflow.

QGA PowerShell runs as LocalSystem. Firmware-directory resolution rejects `systemprofile\Downloads` and resolves the approved Windows11Games Downloads directory or requires an explicit directory.

### Log-Derived Regression Rules

- VNish may omit the optional pool URL scheme in readback. Normalize only that optional scheme, then compare host, port, order, and worker exactly.
- Explicit pool detection uses three bounded VNish/stock attempts. Post-write pool verification retries for up to 90 seconds.
- A missing or unplugged miner is an availability failure after bounded ASIC.rs retries, not evidence of bad firmware or a bad hashboard.
- Bash writes the true terminal code to `run-exit.json` before bounded MCP child shutdown.
- Hashcore helper calls require exact `megaminer` branding, call the executable directly, and treat a missing native exit code as failure.
- The wrapper closes Hashcore through verified WMI termination before CLI use, then restores it only when it was running at launch and the wrapper stopped it.
- Non-MegaMiner helper arguments are refused.

### Public SMB Transfer

VM 111 may use the network-wide public TrueNAS SMB share mounted at `/mnt/truenas-public` to stage non-secret <REDACTED_SECRET> Windows QGA runs as LocalSystem and uses an explicitly authenticated temporary mapping when the UNC is not visible. Never expose or persist SMB credentials in logs or model-visible arguments. Verify copied hashes before treating Windows scripts as deployed.

Default artifacts live under `/home/user/.openclaw/workspace/state/miner-tests/easy-test-<UTC>-<PID>/`.

Stable exit codes: 0 success/dry-run, 10 arguments/prerequisites, 20 discovery/identity, 30 Windows/QGA readiness or script preflight, 40 pools, 41 VNish, 50 stabilization/test result, 51 collection, 61 pause verification, 62 finalization, and 70 interruption.


## Monitor Poll Interval Rule

For long-running miner watch, burn-in, report, tune-settle, and pause-after-test jobs, use a 1, 3, or 5 minute polling interval.

Default to 5 minutes for ordinary tests lasting 30 minutes or longer. Use 3 minutes when the window is short or Nick is actively waiting. Use 1 minute only for brief settling windows, immediate post-change observation, or final pass/fail/pause verification.

A 30-second cadence is allowed only as a short verification burst after a pool write, restart, tune change, firmware transition, or pause. Do not use it as the repeating monitor schedule.

Keep completion behavior quiet. Report success, a real failure or blocker, or an explicit status Nick requested.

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
- evaluate chip indicators by chain using the Chip And Hashboard Diagnostic Rule; a small number of indicators is not an automatic failure;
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

## Chip And Hashboard Diagnostic Rule

Customer-facing reports must describe chip-map evidence in functional hardware terms, not colors.

- Use `dead-chip indicator` for a chip entry the firmware or API marks failed or non-working.
- Use `marginal indicator` for a weak, suspect, or intermediate chip entry.
- Do not use `red chip`, `red chip marker`, `non-red`, or other color-map wording.
- Always identify the affected chain or board when the evidence supports it.
- On failed reports, include the count of known dead or unusable hashboards separately from per-chip indicators, for example `Known dead/unusable HBs: 1/3`.
- A small number of dead-chip indicators is not an automatic failure by itself. Evaluate whether the miner held the requested hashrate for the required machine-reported runtime on Nick's pools, kept expected boards active, avoided critical errors, and remained mining.
- If a miner passes with indicators, use a concise note such as `Chain 1: 3 dead-chip indicators, 1 marginal indicator; chains 2-3 clean`.
- When a failure is tied to a chain or hashboard, identify the exact hashboard or chain in the Result section when evidence supports it.
- If the summary API exposes only a generic failure, inspect firmware logs before printing. For VNish or Anthill-style builds, inspect the `status`, `miner`, and `autotune` WebSocket logs under `ws://<ip>/api/v1/logs-ws/`, preferring the miner log for exact chain and chip errors.
- If logs still do not isolate the board, say `affected chain not isolated by API/logs`, but only after the log check.

Update and use `scripts/build_miner_report_params.py` so board summaries and errors translate `chip_statuses` into dead-chip and marginal counts by chain.

## Passed Report Result Section Rule

For a passing printed miner report, omit the entire `Result:` section. Do not print explanatory, supersession, operator-disposition, caveat, or current-state text under a Result heading on a passed report.

State the passing disposition once with `STATUS: PASS`, then include only approved identifying information and measured test telemetry.

Failed reports may retain a Result section when it concisely identifies the failed hashboard, chain, fault, or other actionable failure evidence.

## Printout Language Rule

Never use the words `corrected`, `correction`, `superseded`, `revised`, `operator disposition`, or similar document-history language on a miner printout, including its title, headings, result, notes, and customer-visible filename.

Keep revision history only in internal indexing or audit records. The physical printout must read as the final standalone report.

## Always Pause And Verify When Testing Ends

When a miner test ends, attempt to pause or stop the miner unless Nick explicitly says to keep it running. This applies to pass, fail, blocked, contaminated, and aborted conclusions.

1. Preserve the final trustworthy mining snapshot before pausing so the report retains mining-time hashrate, power, efficiency, temperatures, board state, and errors.
2. Use asic-rs pause or stop controls first when supported.
3. If asic-rs cannot control the miner, report the exact limitation and use a narrow firmware/API fallback only for that verified miner.
4. If the control call reports failure, do not trust the return code alone. Reread the miner state.
5. Accept closeout only when readback verifies a non-mining state, such as:
   - `is_mining=false`;
   - paused, stopped, sleep, or failure state with 0 TH/s;
   - 0 W or equivalent non-power draw from the miner API.
6. If mining or power draw remains, warn Nick immediately and do not say the test is fully complete.
7. Final completion messages must include the verified post-test state, such as `paused, 0 W`, `stopped, 0 W`, or the exact blocker.

Never overwrite pre-pause passing telemetry with post-pause zeros.

## Failure And Cleanup Rules

- If the monitor job fails or times out, inspect before retrying and verify whether any actions already happened.
- Remove broken/stale monitor jobs once they are no longer needed.
- Never leave a repeating monitor active after the miner has passed and been paused.
- Save/index the final report by MAC when the MAC is known.
- If SQLite indexing fails, preserve the report text in the per-MAC folder and report the exact blocker.
- If Nick asks to print after the report, print the final report and verify the print queue.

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
Boards: 3/3 mining; chain 1 has 1 dead-chip indicator; chains 2-3 clean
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

1. Gather live miner data, including the unit serial number, with `scripts/fetch_miner_snapshot.py --ip <ip>` or direct `asic-rs` MCP if this is not a report task.
2. Verify pools internally when testing, but do not include pool identities or shares in customer-facing reports.
3. Build strict params with `scripts/build_miner_report_params.py --snapshot <snapshot.json> --output <params.json>`.
4. Render with `python3 scripts/render_miner_report.py --input <params.json>`.
5. Paste the rendered report body in chat for Nick to review.
6. Save/index/print the exact rendered body when requested or when the report is meant to stay with a miner.
7. For durable reports, read back the row from `/home/user/.openclaw/workspace/state/miner-reports/miner_reports.sqlite3` and include the row ID, MAC key, and report path in the completion message.
8. If SQLite indexing is skipped or fails, say that plainly with the exact blocker before claiming completion.
9. After any write/control action, verify by rereading miner state when possible before saying complete.

## Serial Number Rule

Every customer-facing miner test report and physical printout must include a `Serial:` line. Use the verified ASIC.rs `serial_number` from the same identity snapshot that supplied the report MAC and IP. Preserve the serial through easy-test manifests, final report JSON, strict params, saved text, SQLite notes, and printing. If ASIC.rs omits it, check the narrow firmware identity endpoint. If both sources omit it, print `Serial: not available from API`; never infer a serial from a MAC, hostname, worker, or hashboard label.

## Strict Report Param Contract

The report params JSON must contain exactly these top-level keys:

```text
date
unit
ip
mac
serial_number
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

## Pre-Print Acceptance Gate

Run this gate before rendering a final physical printout, saving or indexing a report as final, or submitting a print job. A chat draft may be generated for review, but it is not print-ready until every gate item passes.

Create a single-unit acceptance record and verify that every item belongs to the same MAC, IP, and serial:

1. **Serial number:** Read the actual unit serial from ASIC.rs or the narrow firmware identity endpoint. For a physical printout, `Serial: not available from API` is not acceptable. Stop printing until the serial is verified from a live source, a legible unit label/photo, or Nick's explicit unit-specific confirmation.
2. **Sticker hashrate:** Read the nameplate/sticker hashrate from a legible photo or Nick's explicit unit-specific confirmation. Do not infer it from the detected model, firmware profile, tuned target, pool worker, or observed hashrate.
3. **Owner:** Verify the assigned owner from Nick's unit assignment, the test manifest, or the relevant Trello/CRM record. Do not infer ownership from pool workers, hostnames, prior location, or nearby units.
4. **Control method:** Verify the actual control board and control path used for the test, including firmware family and whether control came through ASIC.rs or a documented narrow fallback. Do not copy a control-board value from another unit or infer it from the model alone.
5. **Actual test state:** Record exactly one state: `PASS`, `FAIL`, `BLOCKED - TEST NOT RUN`, `ABORTED`, or `CONTAMINATED`. The state must match the preserved running/test evidence, not the later paused snapshot.
6. **Hashboard classification:** Separate boards that were paused, stopped, never started, or not evaluated from boards with confirmed running-state failure evidence. Name a failed board only when a running snapshot or specific firmware error/log identifies it.

Any missing value, unit-identity mismatch, ambiguous owner, unverified sticker hashrate, or unsupported board-failure claim blocks final rendering and printing. Report the exact missing evidence instead of guessing.

Before submitting the print job:

1. Compare the rendered report against the acceptance record.
2. Confirm the printed serial, sticker hashrate or unit designation, owner-specific handling, control method, status, and board wording match the verified evidence.
3. Preserve post-test pause/stop state separately from the test result.
4. Submit the print job only after the readback passes, then verify the queue/job receipt.

For easy-test and other automated finalization, persist a machine-readable pre-print acceptance artifact in the run directory. Finalization must fail closed when the artifact is absent, a required field is unverified, identity fields disagree, or paused/untested boards are labeled as confirmed failures.

## Paused-State Classification And Resume Gate

A paused or stopped miner is not evidence of failed hashboards.

Before stabilization or timed testing:

1. Read the verified miner identity and mining state through ASIC.rs.
2. If the target is paused or stopped and the workflow is authorized to test it, call the supported resume control.
3. Reread the miner until mining startup is observable or a bounded resume/startup timeout expires.
4. Start stabilization only after the resume gate passes.

Classification rules:

- Zero hashrate, zero board hashrate, inactive boards, and zero fan RPM while the miner is paused or stopped are state evidence only, not hardware-failure evidence.
- Never label a board bad, dead, unusable, or failed solely from a paused or stopped snapshot.
- Hardware failure requires pre-pause mining evidence, a running-state board fault, or a specific firmware error/log identifying the board or chain.
- If the miner never resumes, classify the run as `BLOCKED - TEST NOT RUN`, state that hashboard health was not evaluated, and print nothing until the pre-print gate is satisfied.
- Preserve pause state separately as post-test closeout evidence.

The easy-test workflow must resume before stabilization and must not emit `ALL_HASHBOARDS_STOPPED` as a hardware-failure reason when the miner is paused, stopped, or has unknown mining state. Regression coverage must include an already-paused miner, a resume timeout, and a genuine running-state hashboard failure.
