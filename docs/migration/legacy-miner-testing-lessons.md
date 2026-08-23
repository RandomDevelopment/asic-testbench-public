# Legacy Miner-Testing Lessons

This document explains what the archived scripts were built to do, what remains worth borrowing, and which assumptions must not survive into ASIC Testbench.

## Evolution of the workflow

### 1. Ad hoc pyasic and shell tools

The earliest scripts answered narrow questions quickly:

- `miner_check_pyasic.py` queried two fixed miners for identity and hashrate.
- `miner_scan_pyasic.py` searched a fixed subnet for pyasic-compatible devices.
- `miner_scan.sh` combined an HTTP scan with firmware, pool, and build checks.
- `miner_provision_pyasic.py` applied a fixed hostname, profile, pool, and unlock value to one miner.
- `pool_fix.py` rewrote a fixed miner configuration.
- `scanner.sh` was a generic raw TCP port scanner.

Useful idea: establish a fast read-only discovery path before attempting richer control.

Shortcomings:

- fixed IPs and subnets;
- mutation without stable identity proof;
- embedded credentials and pool values;
- weak or missing post-write verification;
- JSON parsing with text tools;
- no durable evidence model;
- no separation between discovery, policy, mutation, and presentation.

### 2. L3 PowerShell experiments

The Windows `L3_Project` scripts explored password discovery, backup, reset, remote flashing, double flashing, and reachability monitoring. They include:

- `DiscoverAndBackup.ps1`
- `MinerPassBrute.ps1`
- `SmartBrute.ps1`
- `DeepAuth.ps1`
- `WebResetTry.ps1`
- `RemoteFlash.ps1`
- `DigestFlash.ps1`
- `PostResetFlash.ps1`
- `ForceFlash_NoCheck.ps1`
- `SecretDoubleFlash.ps1`
- `YoloFlash.ps1`
- `CompleteProcess.ps1`
- `MinerMonitor.ps1`

Useful ideas:

- save configuration before a destructive transition;
- monitor disappearance and return separately;
- keep experiments small enough to identify which authentication or update path worked.

Shortcomings and hazards:

- hardcoded addresses, MAC-derived password guesses, and common-password lists;
- credentials printed or stored in output;
- SSH host-key verification disabled;
- attempts to pipe passwords into OpenSSH, which generally does not authenticate that way;
- broad discovery followed by mutation without a target manifest;
- local firmware selected without a hash, brand, model, or board gate;
- forced signature bypasses and fixed-delay double flashes;
- fixed 120-second waits instead of state-based recovery;
- reachability treated as recovery;
- at least one script appears syntactically incomplete;
- names such as `YoloFlash` and `ForceFlash_NoCheck` accurately reflect that they are unsafe prototypes.

None of these scripts should be executed against inventory hardware without a complete rewrite.

### 3. ASIC.rs cleanup and direct protocol fallbacks

The cleanup artifact attempted to consolidate discovery, pool mutation, report generation, dependency updates, and WhatsMiner power control.

Useful ideas:

- prefer ASIC.rs for a common capability layer;
- retain narrow vendor fallbacks when the common layer cannot perform an operation;
- distinguish a real power-off from a low-power mode;
- normalize heterogeneous firmware responses before report rendering.

Known ASIC.rs and wrapper gaps observed at the time:

- `MinerFactory.get_miner(ip)` could identify a reachable device and still return no built miner object.
- Python wrapper authentication was sometimes applied after the build step, too late for firmware discovery that itself needed authentication.
- WhatsMiner construction depended on exact `get_version`, `devdetails`, and `get.device.info` response shapes.
- strict model parsing could reject otherwise reachable devices.
- the UDP listener used port 8888 and needed explicit lifecycle ownership.

Old fallback-specific problems:

- `asic_pool_update.py` embedded private pool values and exposed the successful username/password pair in output.
- Its fallback discovery could scan a `/24` or `/22`, which is inappropriate for an authorized single-miner write.
- `whatsminer_v2_power_off.py` and `whatsminer_v3_service.py` contain protocol-specific defaults and opaque command logic that must be revalidated against current firmware.
- `miner_test_report.py` used a hardcoded report date, exposed active pool and worker details, mixed internal control failures into customer output, and could overwrite running telemetry with a shutdown snapshot.

### 4. Watchers, one-off test runners, and report repair

Scripts such as `watch_s21_195t_vnish.py`, `run_s21_65_full30.py`, and `run_s21_73_full30.py` automated sustained observation for individual units. Separate state scripts inserted or corrected specific SQLite report rows and print records.

Useful ideas:

- evaluate continuous healthy runtime, not a single snapshot;
- preserve intermediate samples;
- perform a final pause and stopped-state check;
- allow deterministic re-rendering when report policy changes;
- record durable report identity by MAC.

Shortcomings:

- unit-specific filenames and hardcoded target expectations;
- duplicated model and threshold logic;
- one-off corrective scripts containing real MACs and report data;
- firmware API fields treated as stable across versions;
- scripts that combined observation, verdict, persistence, printing, and control.

These scripts are evidence for domain requirements. Their unit-specific structure should not become application architecture.

### 5. Deterministic report pipeline

The current skill split report generation into three reusable stages:

1. fetch a source snapshot;
2. build a strict parameter object;
3. render validated plain text.

This is the cleanest directly reusable code in the archive and is copied under `previous-work/scripts/report-pipeline/`.

The source example fixture had drifted behind the renderer. It supplied older pool, board, and chip fields, omitted the required `boards_summary`, and therefore failed strict validation. The tracked example was updated to the current contract, while the exact stale fixture remains in the private archive. Contract changes need fixture tests in CI.

Rules learned through report corrections:

- every durable report needs IP, MAC, and serial from the same verified identity;
- sticker/nameplate rating must come from a legible sticker or explicit unit-specific confirmation;
- owner must come from an assignment or record, never a pool worker or hostname;
- stopped-state zero hashrate and fan RPM are not proof of failed boards or fans;
- preserved running telemetry must remain distinguishable from final stopped-state telemetry;
- passed physical reports omit the entire `Result` section;
- failed reports may state concise evidence, but must not promote untested or paused boards to confirmed failure;
- chip state should use diagnostic terms, not color descriptions;
- a small dead-chip count alone does not establish failure when boards, stability, hashrate, and pools meet policy;
- physical reports must not contain revision-history or correction language;
- rendering success is not test completion;
- SQLite readback and exact report-path proof are required for durable storage;
- printer submission is not printer completion.

### 6. Windows Hashcore and MegaMiner VNish orchestration

Four current PowerShell tools were located:

- `Set-MegaMiner-Pools.ps1`
- `Enforce-MegaMiner-VNish.ps1`
- `Invoke-MegaMiner-Test-Preparation.ps1`
- `hashcore_vnish_install.ps1`

The first three deployed Windows copies matched the controller copies by SHA-256. The deployed `hashcore_vnish_install.ps1` did not.

The deployed Hashcore copy was an older revision that:

- defaulted the firmware version instead of requiring a validated requested version;
- lacked explicit install versus update operation selection;
- lacked model omission and force controls;
- did not hard-stop on non-MegaMiner branding;
- used looser ambiguity and hash handling;
- could report a blank child-process exit result;
- lacked the newer GUI/process conflict gate;
- lacked the newer direct executable result handling.

This drift is a concrete reason to make tool deployment content-addressed and to fail when the remote helper hash differs from the approved version.

Other Windows and QGA lessons:

- QEMU Guest Agent success proves the guest command launched, not that PowerShell succeeded.
- The agent runs as LocalSystem, so profile paths differ from the interactive desktop user.
- Network mappings visible to a desktop user may not exist for LocalSystem.
- Firmware installer output needs an explicit result marker, exit code, target count, mode, and per-target failure count.
- A successful firmware process exit still needs miner-side brand, version, board, identity, pool, and operating-state readback.
- Hashcore GUI processes can conflict with CLI operations and must be detected.
- The active helper path expected by the current skill was absent during inspection, suggesting deployment happens on demand and should never be assumed.

### 7. Easy miner test controller

`easy_miner_test.sh` became the most complete legacy controller. It owns a persistent ASIC.rs MCP process, builds a single-target or multi-target manifest, stages verified Windows scripts, applies pool and firmware operations, checks stabilization, records at least 30 minutes of machine-reported runtime, finalizes reports and SQLite rows, prints when enabled, then pauses and verifies prepared miners.

Strong routines worth carrying forward:

- dry-run by default;
- exact target manifest built from live ASIC.rs identity;
- private MegaMiner firmware only;
- model and control-board gates;
- hash verification for staged tools;
- operation-specific Windows CLI arguments;
- two consecutive stable readbacks after important transitions;
- resume gates after mutation and before stabilization;
- preserve terminal startup evidence separately from later samples;
- use machine-reported uptime for the required duration;
- fail only after two consecutive health failures during a sustained run;
- normalize only the optional pool URL scheme before exact comparison;
- refresh sticker mapping only after the firmware exposes enough evidence;
- preserve unrelated firmware settings when applying a narrow sensor gate;
- always finalize evidence, persistence, printing state, and pause verification, including on failure paths.

Known limitations:

- nearly 2,000 lines in one Bash controller;
- strong coupling to two Proxmox VM IDs, QGA, local paths, SMB staging, and current firmware tooling;
- current supported-model assumptions are narrower than the planned application;
- Linux and Windows responsibilities are intertwined;
- output parsing depends on marker conventions rather than typed RPC;
- live state, policy, orchestration, persistence, and notifications remain tightly coupled;
- some setup knowledge exists only in the skill and README;
- unavailable or unplugged hardware can be confused with firmware failure unless the availability gate remains explicit.

## Non-negotiable requirements for ASIC Testbench

The new application should preserve these requirements even when it replaces all legacy code:

1. Resolve and lock one physical target by stable identity before mutation.
2. Record pre-action IP, MAC, serial, model, firmware, control board, pools, and capabilities.
3. Treat a missing sticker rating as unknown, not as identity failure.
4. Select firmware by vendor, branding, exact model, control board, cooling variant, version, and install/update operation.
5. Verify downloaded and staged tool hashes.
6. Apply configuration as an exact desired state and read it back independently.
7. Separate live telemetry from stopped-state telemetry.
8. Require continuous machine-reported healthy runtime, not wall-clock sleep alone.
9. Persist source samples and terminal fault evidence.
10. Build reports from a strict evidence contract.
11. Verify durable database insertion and printer completion.
12. Pause or stop the miner after testing and verify non-mining state.
13. Never expose credentials, pool payout identities, customer details, or private firmware in public artifacts.
14. Make every vendor fallback narrow, capability-declared, and independently tested.

## Self-confirmation checklist for other agents

Before borrowing a routine, confirm:

- the source file hash in the private manifest;
- whether the source was current, deployed, stale, rejected, or quarantined;
- current ASIC.rs behavior and authentication order;
- the current vendor CLI syntax and exit semantics;
- model and control-board compatibility on disposable hardware;
- API field meaning while mining and while stopped;
- timeout and reboot behavior from observed state, not old fixed delays;
- that no source credential, payout value, MAC, serial, IP, customer detail, or private link remains;
- replay tests for both success and terminal failure;
- idempotence and safe recovery after interruption.
