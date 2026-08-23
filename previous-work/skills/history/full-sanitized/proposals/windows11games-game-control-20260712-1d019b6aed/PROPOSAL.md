---
name: "windows11games-game-control"
description: "Add Hashcore VNish install procedure"
status: proposal
version: "v1"
date: "2026-07-12T03:29:04.911Z"
---

# Windows11Games Hashcore VNish Install Procedure

Add this procedure to the Hashcore firmware workflow.

## Core Rule

Use PVE noVNC as the primary UI path and `asic-rs` as the source of truth before and after Hashcore installs. Do not click firmware install unless the visible Hashcore row exactly matches the external `asic-rs` target identity.

## Verified Defaults

- Proxmox VM: `108`
- VM name: `Windows11Games`
- noVNC URL: `https://192.0.2.26:8006/?console=kvm&novnc=1&vmid=108&vmname=Windows11Games&node=pve&resize=off&cmd=`
- Hashcore install directory: `C:\Users\Windows11Games\Downloads`
- Firmware name: `megaminer`
- Firmware version: `1.3.3`
- Threads: `3`
- SSH port: `22`

## Required Flow

1. Verify the target miner outside Hashcore with `asic-rs`: IP, MAC, model, firmware, control board, mining state, boards/chips, and pools.
2. Open or start Hashcore on Windows11Games using the helper when QGA is available.
3. Open the PVE noVNC console. If noVNC shows `401 Authentication failed`, log into PVE and reopen the console URL with a fresh ticket.
4. If noVNC is black, click the canvas, send a safe wake key such as `Enter`, then re-check the screenshot. If it stays black, stop instead of blind-clicking.
5. In Hashcore, wait for scanning to find miners. Verify the visible row exactly matches the target IP and external `asic-rs` identity.
6. If multiple miners are visible, select only the target row. Example lesson: `192.0.2.221` was the stock target while `192.0.2.8` was already Hashcore; only `192.0.2.221` was selected.
7. Open `All commands`, search `install`, choose `Install firmware`, and verify the dialog values before starting.
8. Confirm the final Hashcore prompt only when it says it will install firmware for exactly `1 device`.
9. Poll `asic-rs` until the miner returns. Successful first-stage result is VNish/API `1.3.3`, same MAC, pools present, and state `initializing` or `mining`.
10. Schedule or perform a 30-minute post-install check after ramp starts. Use the `miner-testing` report pipeline for any customer report.

## Stop Conditions

Stop and report, do not click install, if:

- Hashcore shows the wrong IP, wrong model, or ambiguous selected row.
- More than one miner is selected.
- The install dialog differs from expected defaults and Nick has not authorized the difference.
- Hashcore shows a firmware compatibility warning or scary prompt.
- noVNC is black or expired and cannot be recovered.
- QGA/noVNC instability prevents visual verification.

## Documentation

A full operating doc exists at `docs/hashcore-vnish-install-windows11games.md`. Keep the doc and this skill aligned when the workflow changes.
