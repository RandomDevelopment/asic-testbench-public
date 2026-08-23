# Legacy Script Catalog

This catalog covers every located miner-related PowerShell, Bash, Python, and supporting JavaScript source outside the versioned skill proposals. Exact source is retained in the ignored private archive and identified by `previous-work-private/manifest.json`. A sanitized path-preserving copy of all 86 located source files, including versioned proposal scripts, is tracked under `previous-work/scripts/full-sanitized/`.

Status terms:

- `Borrow`: useful structure or code can be adapted after tests and configuration work.
- `Reference`: use as domain evidence, not as a direct dependency.
- `Unsafe prototype`: do not run against inventory hardware.
- `Out of scope`: captured during the sweep but not part of ASIC Testbench.

## OpenClaw controller scripts

| File | Original purpose | Known quirks and shortcomings | Status |
|---|---|---|---|
| `asic_rs_single_miner_json.py` | Keep one ASIC.rs MCP process long enough to return a decoded `MinerData` object for one requested IP | Restricts addresses to the historical bench CIDR, launches a local MCP binary directly, and couples JSON-RPC framing to the installed server | Borrow |
| `capture_vnish_miner_log.mjs` | Capture a bounded VNish miner-log WebSocket stream | Requires a Node runtime with global WebSocket support, writes unfiltered device logs to stdout, and does not authenticate or redact | Borrow |
| `easy_miner_session_notify.py` | Resolve an OpenClaw session, inject progress/terminal updates, and format easy-test closeout | Coupled to OpenClaw CLI/session formats and local run artifacts; notification retries are not testbench domain logic | Reference |
| `easy_miner_test.sh` | End-to-end S21/S19j Pro pool preparation, firmware enforcement, 30-minute test, report, persistence, print, and pause controller | Nearly 2,000 lines, Proxmox/QGA/SMB/path coupling, marker-based output parsing, narrow model support, and mixed access/policy/orchestration/persistence concerns | Borrow |
| `easy_miner_test_launcher.sh` | Interactive terminal wrapper that gathers targets and sticker ratings, then invokes easy-test with execution enabled | Contains a fixed script path, firmware default, and session ID; confirms with the literal word `RUN`; always opts into mutation after confirmation | Reference |
| `enforce_megaminer_vnish.ps1` | Inspect firmware and control board, restore or install exact MegaMiner VNish, reset settings, and verify the final miner | Large vendor-specific orchestrator with historical firmware/API assumptions; depends on locally installed vendor binaries and correct private firmware resolution | Borrow |
| `finalize_easy_miner_reports.py` | Convert run evidence into report parameters, render, insert/read back SQLite rows, submit print jobs, and verify printing | Couples policy to one schema, filesystem layout, CUPS naming, and printer behavior; requires a separately verified pre-print evidence contract | Borrow |
| `hashcore_vnish_install.ps1` | Dry-run-first single-target Hashcore VNish install/update wrapper with model, platform, brand, and hash gates | Exit semantics still depend on an external executable; needs vendor-version regression tests and miner-side readback | Borrow |
| `index_manual_miner_report.py` | Insert an already-rendered report into SQLite and print the verified row | Local schema/path assumptions, no generic migration layer, and caller owns evidence correctness | Borrow |
| `invoke_megaminer_test_preparation.ps1` | Batch exact manifest targets through pool configuration and firmware preparation | QGA execution environment, Windows paths, and model/version rules are embedded; must not accept a discovery scan as write authority | Borrow |
| `manual_windows_ps_launcher_lib.sh` | Shared interactive launcher library for ASIC.rs identity, Proxmox/QGA startup, script synchronization, transcript capture, and explicit confirmation | Historical file embeds the Proxmox password, disables SSH host-key checking, fixes VM ID and paths, and transfers scripts through encoded QGA chunks | Unsafe prototype |
| `map_vnish_s21_sticker_hashrate.py` | Map normalized S21 model and VNish stock theoretical hashrate to a known sticker rating | Table is hand-maintained and model-specific; ambiguity must remain unresolved instead of choosing a nearby rating | Borrow |
| `megaminer_monitor.py` | Download and compare the MegaMiner sales table for price drops and new listings | This is inventory-price monitoring, not ASIC hardware testing; contains a sheet URL and old notification formatting | Out of scope |
| `run_s21_65_full30.py` | Unit-specific full 30-minute S21 test with polling, report, print/index, and pause | Hardcoded IP and unit expectations, duplicated policy, and one-file orchestration | Reference |
| `run_s21_73_full30.py` | Second unit-specific S21 30-minute test runner | Same duplication and hardcoding as the .65 runner, with slightly different data paths and verdict handling | Reference |
| `set_megaminer_pools.ps1` | Dry-run-first complete pool replacement across supported firmware, with MAC worker suffix and readback | Contains private pool policy, historical scan fallback, API-specific write paths, and default credential behavior; only an exact manifest target should be writable | Borrow privately |
| `watch_s21_195t_vnish.py` | Five-minute interval watch that persists state, reports terminal results, prints, pauses, and removes its temporary scheduler job | Unit/model-specific constants, Telegram/OpenClaw and cron coupling, and control/report/persistence in one process | Reference |
| `tests/test_easy_miner_session_notify.py` | Regression tests for notification formatting and session injection helpers | Tests infrastructure integration, not miner safety | Borrow if notification adapter remains |
| `tests/test_map_vnish_s21_sticker_hashrate.py` | Regression tests for exact and ambiguous sticker-map results | Only covers the hand-maintained S21 map | Borrow |

## Early controller-root scripts

| File | Original purpose | Known quirks and shortcomings | Status |
|---|---|---|---|
| `miner_check_pyasic.py` | Query identity/hashrate for two known miners | Two hardcoded IPs and no durable output | Reference |
| `miner_provision_pyasic.py` | Configure one miner's pool, hostname, profile, and unlock value | Hardcoded target and desired state, embedded credential, broad mutation, weak readback | Unsafe prototype |
| `miner_scan.sh` | Scan HTTP devices and check for MegaMiner VNish build and expected pool | Fixed subnet, text parsing of JSON, real pool assumptions, and no stable identity | Reference |
| `miner_scan_pyasic.py` | pyasic subnet discovery | Fixed subnet, no capability/evidence persistence | Reference |
| `pool_fix.py` | Rewrite one miner's pool and system configuration | Hardcoded target and policy, changes unrelated settings, weak response validation | Unsafe prototype |
| `scanner.sh` | Generic raw TCP port scanner | Not miner-aware, no identity or protocol validation | Out of scope |

## Current skill-bundled scripts

| File | Original purpose | Known quirks and shortcomings | Status |
|---|---|---|---|
| `miner-testing/scripts/fetch_miner_snapshot.py` | Fetch a narrow live VNish summary when ASIC.rs omits report fields | VNish-only fallback with a known fresh-install default credential; snapshot trust still belongs to the caller | Borrow, tracked copy included |
| `miner-testing/scripts/build_miner_report_params.py` | Build a strict report parameter object from key/value input | Does not prove that values share one identity or test interval | Borrow, tracked copy included |
| `miner-testing/scripts/render_miner_report.py` | Reject missing/extra fields and render deterministic plain text | Presentation policy is embedded; printing and evidence validation remain external | Borrow, tracked copy included |
| `windows11games-game-control/scripts/windows11games_game_control.sh` | Start/stop/status Windows apps and use Proxmox/QGA for VM control | Historical helper embeds an infrastructure password, disables SSH host-key checking, and mixes game control with miner-tool routing | Unsafe prototype, exact raw copy only |

## ASIC.rs cleanup artifact

| File | Original purpose | Known quirks and shortcomings | Status |
|---|---|---|---|
| `asic_pool_update.py` | Read or replace pools through ASIC.rs with network fallbacks | Embeds private values, tries default credentials, can scan broad CIDRs, and exposes the successful auth pair in output | Unsafe prototype |
| `miner_test_report.py` | Produce a customer-oriented HTML miner report from live data | Hardcoded date, includes pool/worker identity, weak expected-rate policy, IP-based identity, and running telemetry can be overwritten by shutdown data | Reference |
| `update-asic-rs-mcp.sh` | Update the locally installed ASIC.rs MCP checkout/binary | Assumes a particular source/install layout and should be replaced by pinned packaged releases | Reference |
| `whatsminer_v2_power_off.py` | Direct WhatsMiner V2 power-off fallback | Default unlock data and opaque protocol crypto, narrow firmware assumptions | Reference only after protocol tests |
| `whatsminer_v3_service.py` | Direct WhatsMiner V3 service-command fallback | Default service credentials and raw protocol assumptions, no declared capability negotiation | Reference only after protocol tests |

## Windows current deployment

| File | Original purpose | Known quirks and shortcomings | Status |
|---|---|---|---|
| `Set-MegaMiner-Pools.ps1` | Deployed pool configuration helper | SHA-256 matched the controller copy at collection time | Borrow privately |
| `Enforce-MegaMiner-VNish.ps1` | Deployed MegaMiner VNish enforcement helper | SHA-256 matched the controller copy at collection time | Borrow |
| `Invoke-MegaMiner-Test-Preparation.ps1` | Deployed multi-target preparation orchestrator | SHA-256 matched the controller copy at collection time | Borrow |
| `hashcore_vnish_install.ps1` | Deployed Hashcore wrapper | Did not match the controller copy. It was older and missed mandatory version/operation/model/brand/process/result gates | Reference as deployment-drift evidence |

## Windows L3 prototypes

| File | Original purpose | Known quirks and shortcomings | Status |
|---|---|---|---|
| `DiscoverAndBackup.ps1` | Discover an L3 miner, try credentials, and back up configuration | Appears syntactically incomplete, includes unused command construction, hardcoded targets and credentials | Unsafe prototype |
| `MinerPassBrute.ps1` | Try common miner passwords | Credential probing, secret output, hardcoded target | Unsafe prototype |
| `SmartBrute.ps1` | Try a narrowed credential set and MAC-derived candidates | Assumes password derivation rules and prints discoveries | Unsafe prototype |
| `DeepAuth.ps1` | Probe deeper web/SSH authentication paths | Hardcoded auth methods and target assumptions | Unsafe prototype |
| `WebResetTry.ps1` | Attempt a web reset before another update path | Firmware-specific reset behavior and weak target proof | Unsafe prototype |
| `RemoteFlash.ps1` | Upload and execute firmware remotely | Disables host-key checks, relies on unverified firmware and auth | Unsafe prototype |
| `DigestFlash.ps1` | Try digest-authenticated firmware upload | Vendor-endpoint assumptions and no artifact/model gates | Unsafe prototype |
| `PostResetFlash.ps1` | Flash after reset | Fixed sequence and delay, no independent recovery verification | Unsafe prototype |
| `ForceFlash_NoCheck.ps1` | Force an update without normal checks | Explicitly bypasses safety checks and signature expectations | Unsafe prototype |
| `SecretDoubleFlash.ps1` | Execute a rapid two-stage flash experiment | Two-second fixed gap and no safe recovery model | Unsafe prototype |
| `YoloFlash.ps1` | Direct `sysupgrade` experiment | No meaningful guardrails, fixed recovery wait, broad post-scan | Unsafe prototype |
| `CompleteProcess.ps1` | Chain discovery/auth/reset/flash steps | Inherits every unsafe assumption from its component experiments | Unsafe prototype |
| `MinerMonitor.ps1` | Wait for ping reachability after a disruptive action | Reachability is not firmware, identity, configuration, or mining verification | Reference |

## One-off report and print state scripts

These scripts are exact unit-specific database repairs. They are useful evidence for the schema and correction history, but must never become migrations or reusable application code.

| File | Original purpose | Known quirk |
|---|---|---|
| `02608127cf7a/runs/20260808-2230/insert_report.py` | Insert a passing S21 195T report and print job | Hardcoded unit, row values, printer, and paths |
| `02608127cf7a/runs/20260809-1133-insert-failed-report.py` | Insert a later chain-break failure for the same unit | Captures an internal pause-command discrepancy in customer-facing status |
| `0266dcde2ee6/runs/20260809-1151-insert-failed-report.py` | Insert an S21 chip-indicator failure | Uses historical color terminology later prohibited by report policy |
| `02c46e86c644/runs/20260808-1927/insert_report.py` | Insert an overheat failure | Stopped-state zero fan values initially risked implying fan failure |
| `02c46e86c644/runs/20260808-1927/insert_report_corrected.py` | Insert corrected overheat evidence | Demonstrates why preserved running fan telemetry matters |
| `02de42a29b76/runs/20260802-2023/insert_report.py` | Insert a passing S21 195T report | Some share fields were unavailable |
| `02de42a29b76/runs/20260802-2023/update_print_job.py` | Attach a later CUPS job ID | Hardcoded database row ID |
| `02f02d211058/runs/20260714-201718/insert_report.py` | Insert a passing S19j Pro report | Hardcoded schema values and printer |
| `02f02d211058/runs/20260714-201718/update_print_job.py` | Attach its CUPS job ID | Hardcoded database row ID |
| `02f478c04273/runs/20260802-1818/insert_report.py` | Insert a passing S21 195T report | Some share fields were unavailable |
| `02f478c04273/runs/20260802-1818/update_print_job.py` | Attach its CUPS job ID | Hardcoded database row ID |
| `02fc5cd357ec/runs/20260802-1654/insert_report.py` | Insert an S21 failed-hashboard report | Unit-specific failure classification |
| `02fc5cd357ec/runs/20260802-1654/update_print_job.py` | Attach its CUPS job ID | Hardcoded database row ID |
| `index_20260811_1644_corrected_reports.py` | Batch-index corrected reports for two units | Stores correction/revision wording later banned from physical reports |
| `index_20260811_1656_final_printouts.py` | Batch-index replacement final printouts | Still hardcodes two identities and report evidence |
| `index_20260814_1251_hashboard_labels.py` | Index reports with explicit HB labels | One-off table of identities and BAD board labels |
| `runtime-retest-20260812/index_80.py` | Index a machine-runtime low-hashrate failure | Hardcoded unit, print job, and verdict |

The replacement is the generic finalizer plus idempotent database and print-job services, with typed evidence and unit identity passed as data.
