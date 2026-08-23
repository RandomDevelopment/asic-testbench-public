---
name: "windows11games-game-control"
description: "Use Hashcore CLI helper for VNish installs"
status: proposal
version: "v1"
date: "2026-07-14T07:40:49.713Z"
---

# Windows11Games Hashcore CLI Install Update

## Goal

Use the Windows-side Hashcore VNish install helper for repeat single-miner installs, while preserving the existing stop conditions and external identity verification rules.

## Proven CLI Path

Interactive Hashcore help for `hashcore-toolkit.exe cli install --help` exposes a scriptable `install` command. The important target-scoping option is `--ips-file`.

The helper exists in the shared workspace and has been deployed to VM 108 / Windows11Games:

```text
/home/user/.openclaw/workspace/scripts/hashcore_vnish_install.ps1
C:\OpenClaw\Hashcore\hashcore_vnish_install.ps1
```

The helper defaults to dry-run. It writes a one-line target file, finds local matching firmware candidates, prints the exact Hashcore CLI command, and refuses to flash until `-RunInstall` is supplied.

## Standard Dry Run

After `asic-rs` verifies IP, MAC, model, firmware, and control board, run the dry-run first:

```powershell
C:\OpenClaw\Hashcore\hashcore_vnish_install.ps1 -TargetIp 10.0.x.xxx
```

Expected dry-run behavior:

- writes `C:\OpenClaw\Hashcore\hashcore-target.txt` with exactly one target IP;
- finds a local firmware candidate such as `megaminer-s19jpro-bb-nand-v1.3.3-install.tar.gz` for default S19j Pro BeagleBone NAND installs;
- prints a command shaped like:

```powershell
C:\Users\Windows11Games\Downloads\HashcoreToolkit-1.6.1-Windows\hashcore-toolkit.exe cli install --fw-dir C:\Users\Windows11Games\Downloads --fw-version 1.3.3 --fw-name megaminer --port 22 --limit 1 --platform bb --install-type nand --model s19jpro --fw-type bitmain --ips-file C:\OpenClaw\Hashcore\hashcore-target.txt
```

## Real Install

Only run after the dry-run and external identity verification:

```powershell
C:\OpenClaw\Hashcore\hashcore_vnish_install.ps1 -TargetIp 10.0.x.xxx -RunInstall
```

Never use a broad range with `-RunInstall`. The helper refuses `-RunInstall` unless the target is one single `10.0.x.xxx` IP and `--limit` remains `1`.

## Firmware Source

MegaMiner firmware files are stored in Nick's Google Drive folder and may be updated:

```text
https://source.example.invalid/redacted
```

The helper supports `-OpenFirmwareDrive` for manual refresh and `-RefreshFirmware -RcloneRemote <remote>` if rclone is configured later. Do not assume the VM has a current firmware file when the local candidate check warns that no exact match exists.

## Stop Conditions

Keep the existing stop conditions:

- do not install until `asic-rs` confirms the intended miner identity;
- stop if the dry-run does not find the expected local firmware candidate;
- stop if the target is not a single verified IP;
- stop if the command would select multiple devices;
- after Hashcore reports completion, immediately verify through `asic-rs` and VNish API rather than trusting Hashcore alone.
