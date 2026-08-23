---
name: "windows11games-game-control"
description: "Control Windows11Games apps and Hashcore workflows"
status: proposal
version: "v2"
date: "2026-07-13T04:28:41.191Z"
---

# Windows11Games Game Control Update Proposal

## Goal

Add durable Hashcore/VNish install pacing rules to the live `windows11games-game-control` skill without changing the existing app-routing, target-verification, or firmware stop-condition boundaries.

## Hashcore Install Pacing Rule

For repeat Hashcore/VNish firmware installs, treat slow setup as workflow friction unless logs prove the firmware flash itself is slow.

Observed baseline from the 2026-07-12 S19j Pro install on `192.0.2.65`:

- Hashcore logged `Install firmware` completion in about 60 seconds.
- The expensive time was setup, visual navigation, stale noVNC/PVE login state, target verification, and post-install waiting.

Operational rule: front-load Hashcore setup and target verification before Nick is ready to flash, then move quickly from install completion to API-based burn-in verification.

## Pre-Install Setup

Before Nick is ready to install firmware:

1. Ensure Proxmox VM `108` / `Windows11Games` is running and QGA responds.
2. Ensure `hashcore-toolkit.exe` is already running or launchable.
3. Keep a fresh PVE/noVNC console tab ready, logging into PVE first if the noVNC ticket is stale.
4. Verify target IP, MAC, model, current firmware, control board, and pool state with `asic-rs` before touching Hashcore.
5. If CLI syntax is not proven, use the GUI only to select the single verified stock miner row and start `Install firmware`.
6. Do not wait until the final moment to discover stale noVNC auth, missing Hashcore process state, or a target-identity mismatch.

## Install Execution

When the target miner is verified and Nick is ready to flash:

1. Confirm the visible Hashcore row or proven CLI target matches the single intended miner.
2. Start `Install firmware` only for exactly one verified device.
3. Use Hashcore logs for task start/completion/failure proof.
4. After Hashcore reports install completion, immediately poll `asic-rs` and the VNish API.
5. Do not spend extra time judging post-flash miner health inside Hashcore after the flash completes.
6. Start the burn-in/report timer when VNish API responds and mining/ramp begins, not when the GUI task was clicked.

## CLI Status

The Hashcore CLI wrapper exists at:

```text
C:\Users\Windows11Games\Downloads\HashcoreToolkit-1.6.1-Windows\toolkit_cli.bat
```

The wrapper currently contains:

```text
hashcore-toolkit.exe cli %*
```

Read-only probing with `toolkit_cli.bat --help` did not expose install syntax. Do not run a CLI install until an exact command is discovered that can target exactly one miner by IP or stable identifier and prints/logs task status.

## Expected Timing Target

For a normal repeat S19j Pro install when Hashcore already sees the row:

- GUI/setup time: under 5 minutes.
- Firmware flash task: about 1 minute once started.
- Post-install: poll APIs until VNish `1.3.3` and mining/ramp are visible, then begin the report timer.

## Stop Conditions Remain

Do not save time by skipping safety checks. Stop if:

- Hashcore row identity is ambiguous.
- Multiple miners are selected.
- noVNC is not visible when visual confirmation is required.
- CLI syntax cannot target exactly one miner.
- Hashcore parameters differ from expected defaults without Nick authorizing the difference.

## Relationship To Miner Testing

After VNish responds and mining begins, use `miner-testing` for the timed burn-in, report generation, report saving/indexing, printing, pool handling, and pause-after-report flow.
