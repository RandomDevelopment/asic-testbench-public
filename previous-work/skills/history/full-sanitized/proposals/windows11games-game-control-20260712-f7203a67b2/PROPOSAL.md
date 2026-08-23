---
name: "windows11games-game-control"
description: "Route Banana/NGU/Hashcore to games VM"
status: proposal
version: "v1"
date: "2026-07-12T19:10:09.232Z"
---

# Windows11Games Game Control

## Core Routing Rule

When Nick says to open, switch to, check, launch, focus, close, or manage any of these, always treat it as a Windows11Games VM request:

- Banana
- NGU
- NGU Idle
- Hashcore, when mentioned as a game/app to open or focus
- any short variant such as `open banana`, `open ngu`, `open nguidle`, `open hashcore`

Do not interpret those requests as web browsing, product lookup, generic search, or miner/firmware work unless Nick adds miner context such as firmware install, miner scan, pool changes, ASIC identity, VNish, or Hashcore Toolkit.

Default target:

- Proxmox VM: `108`
- VM name: `Windows11Games`
- noVNC URL: `https://192.0.2.26:8006/?console=kvm&novnc=1&vmid=108&vmname=Windows11Games&node=pve&resize=off&cmd=`

## Game Launch Workflow

1. Inspect first: verify VM `108` state from Proxmox before claiming anything is open.
2. If VM `108` is stopped, start it only if the user asked to open a game or otherwise implied the games VM should be active.
3. Prefer QEMU Guest Agent for clean launch/status checks when it is available.
4. For Steam games, use Steam app URLs:
   - Banana: `steam://rungameid/2923300`
   - NGU Idle: `steam://rungameid/1147690`
5. After launch, verify with a source of truth before saying done:
   - Windows process list through QGA, or
   - visible noVNC screenshot/window state, or
   - Steam/client status if available.
6. If QGA is flaky, say so plainly and use noVNC as visual fallback.
7. Keep the noVNC tab open when Nick asked to open a game.

## Hashcore Disambiguation

Hashcore has two meanings in this environment:

- `open hashcore`, `switch to hashcore`, or short game-style wording means the Windows11Games VM app/window.
- Hashcore firmware/miner operations mean the miner workflow only when Nick mentions firmware install, miners, ASICs, VNish, pool config, scanning, device rows, or a target miner IP/MAC/model.

For game/app open requests, do not load the miner firmware install procedure unless miner context is present.

## noVNC Notes

Use PVE noVNC as the primary visual UI path when QGA cannot prove state.

If noVNC shows `401 Authentication failed`, log into PVE and reopen the console URL with a fresh ticket.

If noVNC is black, click the canvas, send a safe wake key such as `Enter`, then re-check the screenshot. If it stays black, stop instead of blind-clicking.

noVNC exposes useful control IDs for remote keys:

- `noVNC_toggle_windows_button`
- `noVNC_toggle_alt_button`
- `noVNC_toggle_ctrl_button`
- `noVNC_send_tab_button`
- `noVNC_send_esc_button`

Use these instead of assuming local browser key combos will reach Windows.

## Hashcore Firmware Stop Conditions

Only use this section for Hashcore firmware/miner tasks, not simple game/app open requests.

Stop and report, do not click install, if:

- Hashcore shows the wrong IP, wrong model, or ambiguous selected row.
- More than one miner is selected.
- The install dialog differs from expected defaults and Nick has not authorized the difference.
- Hashcore shows a firmware compatibility warning or scary prompt.
- noVNC is black or expired and cannot be recovered.
- QGA/noVNC instability prevents visual verification.

## Existing Hashcore Firmware Defaults

For actual Hashcore firmware workflow only:

- Hashcore install directory: `C:\Users\Windows11Games\Downloads`
- Firmware name: `megaminer`
- Firmware version: `1.3.3`
- Threads: `3`
- SSH port: `22`

A fuller operating doc may exist at `docs/hashcore-vnish-install-windows11games.md`; keep it aligned when firmware workflow changes.
