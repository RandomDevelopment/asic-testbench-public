---
name: "windows11games-game-control"
description: "Make MegaMiner VNish installs script-first and model-exact."
status: proposal
version: "v1"
date: "2026-08-08T19:26:58.379Z"
---

# Windows11Games Hashcore CLI Install

## Core Rule

For repeat VNish installs, use the Windows-side Hashcore CLI helper first. Do not begin by driving the Hashcore GUI, Proxmox noVNC console, screenshots, or coordinate automation.

The approved helper is:

```text
/home/user/.openclaw/workspace/scripts/hashcore_vnish_install.ps1
C:\OpenClaw\Hashcore\hashcore_vnish_install.ps1
```

GUI or noVNC control is fallback only after the script path has a specific verified blocker.

## Preflight

Before any install:

1. Use asic-rs to verify the exact target IP, MAC, model, current firmware, and control-board family.
2. Read current pools.
3. Confirm the target is one single miner IP.
4. Select only a MegaMiner-branded firmware image.
5. Match the exact air/immersion/hydro model and control-board platform. Never allow a loose filename match such as S21 to substitute S21 Immersion, S21 Pro, S21 XP, or Hydro.
6. If the requested model/version has no exact MegaMiner image, stop and report the conflict. Do not substitute public VNish or another reseller image.

## Standard Dry Run

Run the helper without `-RunInstall` first:

```powershell
C:\OpenClaw\Hashcore\hashcore_vnish_install.ps1 -TargetIp 10.0.x.xxx -Model <exact-model> -Platform <platform> -InstallType nand -FirmwareVersion <version>
```

The dry run must show:

- one exact target IP;
- `--limit 1`;
- `--ips-file C:\OpenClaw\Hashcore\hashcore-target.txt`;
- firmware name `megaminer`;
- the exact model/platform/version image expected for the verified miner.

A warning about no exact image is a hard stop. A candidate for a different cooling or model variant is also a hard stop.

## QGA Execution

Use Proxmox QGA to run the helper when available. If synchronous `qm guest exec` times out or the guest agent is intermittent:

1. Wake the guest non-destructively if it is asleep.
2. Use `qm guest exec <vmid> --synchronous 0 -- ...`.
3. Capture the returned PID.
4. Read completion with `qm guest exec-status <vmid> <pid>`.
5. Quote Windows paths so Linux shell processing does not remove backslashes.

Do not reboot VM 108 merely to recover QGA without Nick's explicit approval.

## Real Install

After the dry run and external identity check:

```powershell
C:\OpenClaw\Hashcore\hashcore_vnish_install.ps1 -TargetIp 10.0.x.xxx -Model <exact-model> -Platform <platform> -InstallType nand -FirmwareVersion <version> -RunInstall
```

Never use a broad range. Keep `--limit 1`.

Hashcore may return a blank PowerShell `$LASTEXITCODE` even when the install actually completed. Treat that as an ambiguous wrapper result, not proof of failure. Immediately verify the target through asic-rs and the VNish API:

- firmware family and exact version changed as expected;
- IP and MAC still match;
- model/control board are correct;
- all expected boards/chips are visible;
- pools were preserved or restored;
- mining resumes and shares are accepted.

Live target readback is the authority for install success.

## Firmware Source

MegaMiner firmware files are stored in Nick's Google Drive folder:

```text
https://source.example.invalid/redacted
```

Use `-OpenFirmwareDrive` for a manual refresh or `-RefreshFirmware -RcloneRemote <remote>` if rclone is configured.

## Fallback Order

1. Scripted Hashcore CLI helper.
2. Asynchronous QGA execution of the same helper.
3. Hashcore logs plus live asic-rs/VNish verification.
4. Proxmox noVNC/Hashcore GUI only when the scripted path has a concrete blocker.

If fallback GUI work is required, state the exact script blocker first and keep the GUI action scoped to the one verified miner.
