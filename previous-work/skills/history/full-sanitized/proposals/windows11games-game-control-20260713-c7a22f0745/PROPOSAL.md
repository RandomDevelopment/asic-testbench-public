---
name: "windows11games-game-control"
description: "Control Windows11Games apps and Hashcore workflows"
status: proposal
version: "v1"
date: "2026-07-13T01:03:15.461Z"
---

# Windows11Games Game Control

Use this skill when Nick asks to open, focus, check, launch, close, or manage games/apps on the Windows11Games VM, or when Nick asks for Hashcore Toolkit firmware work from that VM.

## Primary Routing Rule

When Nick says any of the following, treat it as a Windows11Games VM request:

- `open banana`
- `open ngu`
- `open nguidle`
- `open ngu idle`
- `open hashcore`
- short variants like `banana`, `ngu`, or `hashcore` when the intent is to open, focus, check, launch, close, or manage an app/game

Do not route these short app/game requests to web search, product lookup, generic browser automation, or miner firmware workflow.

## Default Target

- Proxmox VM: `108`
- VM name: `Windows11Games`
- noVNC tab label: `pve-novnc-108`
- noVNC URL: `https://192.0.2.26:8006/?console=kvm&novnc=1&vmid=108&vmname=Windows11Games&node=pve&resize=off&cmd=`

## Steam App URLs

- Banana: `steam://rungameid/2923300`
- NGU Idle: `steam://rungameid/1147690`

## App Open/Focus Workflow

1. Inspect VM `108` status first.
2. If VM `108` is stopped and Nick asked to open one of these games/apps, start it.
3. Prefer QEMU Guest Agent for launch and process checks when available.
4. For Steam games, launch with the Steam app URL when practical.
5. Use noVNC for visual confirmation when QGA cannot prove the state.
6. Leave the noVNC console/tab open after a successful open request unless Nick asks otherwise.
7. Verify after action with QGA process list, Steam-visible state, or noVNC screenshot before saying done.
8. If QGA is flaky, say so plainly and use noVNC as fallback evidence.

## Hashcore Disambiguation

Hashcore has two meanings in this environment:

- `open hashcore`, `switch to hashcore`, `check hashcore`, or other short app-style wording means the Windows11Games app/window.
- Hashcore firmware/miner operations mean the miner workflow only when Nick explicitly mentions firmware install, miners, ASICs, VNish, pool config, scanning, device rows, or a target miner IP/MAC/model.

For game/app open requests, do not load the miner firmware install procedure unless miner context is present.

## Hashcore Firmware Core Rule

For Hashcore firmware/miner tasks, use `asic-rs` as the source of truth before and after installs. Prefer a verified Hashcore CLI or scheduled-task command path over GUI navigation when it can target exactly one miner by IP/MAC and report task success. Use PVE noVNC as the visual fallback and safety check, not as the first choice when a proven command path exists.

Do not start a firmware install unless the target identity has been verified outside Hashcore and the Hashcore command or visible row exactly matches that target.

## Hashcore Verified Defaults

- Proxmox VM: `108`
- VM name: `Windows11Games`
- Hashcore install directory: `C:\Users\Windows11Games\Downloads`
- Hashcore Toolkit directory: `C:\Users\Windows11Games\Downloads\HashcoreToolkit-1.6.1-Windows`
- Hashcore executable: `C:\Users\Windows11Games\Downloads\HashcoreToolkit-1.6.1-Windows\hashcore-toolkit.exe`
- Hashcore CLI wrapper: `C:\Users\Windows11Games\Downloads\HashcoreToolkit-1.6.1-Windows\toolkit_cli.bat`
- CLI wrapper behavior: `hashcore-toolkit.exe cli %*`
- Firmware name: `megaminer`
- Firmware version: `1.3.3`
- Threads: `3`
- SSH port: `22`

## Command-Line First Path For Firmware Tasks

Before opening noVNC for a firmware task, check whether QGA is available and whether Hashcore exposes a usable CLI for the needed action.

1. Verify VM state and QGA.
2. Verify the Hashcore CLI wrapper exists.
3. Discover CLI verbs with read-only commands first. Current observed behavior: `--help` prints only the wrapper line and no command list. Do not assume install verb syntax from GUI labels alone.
4. If an exact CLI install command is discovered and verified, use it only when all of these are true:
   - It accepts a single target IP or stable target identifier.
   - It accepts or derives the expected firmware directory, firmware name `megaminer`, firmware version `1.3.3`, SSH port `22`, and thread count `3`.
   - It prints or logs enough task status to prove start/completion/failure.
   - `asic-rs` confirms the target IP/MAC/model before command execution.
   - Hashcore logs confirm the same target IP after command execution.
5. If the command must run in the interactive Windows user session, launch it through a one-shot Scheduled Task under `Windows11Games`, using the same pattern as existing helpers. This is preferred over manual noVNC navigation once the command is proven.

## Scheduled-Task Injection Pattern

Use QGA to create and run Windows Scheduled Tasks for interactive user-session launches when needed.

Pattern:

```text
Create a temporary .cmd under C:\
Create and run a one-shot scheduled task as user Windows11Games with /IT
Wait for process/log evidence
Delete the task and temporary .cmd
```

Use scheduled-task injection for launching Hashcore or a verified CLI command that needs the interactive session. Do not leave recurring tasks behind.

## GUI Fallback Path For Firmware Tasks

Use PVE noVNC only when the CLI path is unavailable, not understood, or cannot safely target exactly one miner.

1. Verify the target miner outside Hashcore with `asic-rs`: IP, MAC, model, firmware, control board, mining state, boards/chips, and pools.
2. Open or start Hashcore on Windows11Games using the helper when QGA is available.
3. Open the PVE noVNC console. If noVNC shows `401 Authentication failed`, log into PVE and reopen the console URL with a fresh ticket.
4. If noVNC is black, click the canvas, send a safe wake key such as `Enter`, then re-check the screenshot. If it stays black, stop instead of blind-clicking.
5. In Hashcore, wait for scanning to find miners. Verify the visible row exactly matches the target IP and external `asic-rs` identity.
6. If multiple miners are visible, select only the target row.
7. Open `All commands`, search `install`, choose `Install firmware`, and verify the dialog values before starting.
8. Confirm the final Hashcore prompt only when it says it will install firmware for exactly `1 device`.

## Required Firmware Verification Flow

1. Before install, use `asic-rs` to verify target IP, MAC, model, firmware, controller type, pools, and mining/board state.
2. Before install, ensure Nick's pool template is set or ready to restore. If the miner has a reused MAC, use the reused MAC suffix for the worker name.
3. Install with the verified CLI path when available, otherwise use the GUI fallback.
4. Poll `asic-rs` until the miner returns.
5. Successful first-stage result is VNish/API `1.3.3`, same MAC, pools present, and state `initializing` or `mining`.
6. Confirm Hashcore logs mention the same target IP and task result. Useful log path:

```text
C:\Users\Windows11Games\AppData\Roaming\Hashcore\Hashcore Toolkit\logs\current.log
```

7. Schedule or perform a 30-minute post-install check after ramp starts. Use the `miner-testing` report pipeline for any customer report.

## noVNC Remote Keys

Local browser key combos may not reach the Windows VM. Use noVNC page controls/IDs when needed:

- `noVNC_toggle_windows_button`
- `noVNC_toggle_alt_button`
- `noVNC_toggle_ctrl_button`
- `noVNC_send_tab_button`
- `noVNC_send_esc_button`

## Firmware Stop Conditions

Only use these stop conditions for Hashcore firmware/miner tasks, not simple game/app open requests.

Stop and report, do not install firmware, if:

- The CLI syntax is not proven for the firmware install action.
- The CLI cannot target exactly one miner.
- Hashcore shows the wrong IP, wrong model, or ambiguous selected row.
- More than one miner is selected.
- The install dialog or CLI parameters differ from expected defaults and Nick has not authorized the difference.
- Hashcore shows a firmware compatibility warning or scary prompt.
- noVNC is black or expired and cannot be recovered when visual confirmation is needed.
- QGA/noVNC instability prevents identity verification.

## Documentation

A fuller operating doc may exist at `docs/hashcore-vnish-install-windows11games.md`. Keep the doc and this skill aligned when the workflow changes. Next documentation improvement: add exact CLI commands if a safe install verb is proven.
