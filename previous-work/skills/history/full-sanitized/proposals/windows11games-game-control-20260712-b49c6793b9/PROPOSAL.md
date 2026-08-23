---
name: "windows11games-game-control"
description: "Route Banana, NGU, Hashcore to games VM"
status: proposal
version: "v1"
date: "2026-07-12T19:34:57.189Z"
---

# Windows11Games Game Control

## Primary Trigger Rule

When Nick says any of the following, always treat it as a Windows11Games VM request:

- `open banana`
- `open ngu`
- `open nguidle`
- `open ngu idle`
- `open hashcore`
- short variants like `banana`, `ngu`, or `hashcore` when the intent is to open, focus, check, or manage an app/game

Do not route these short requests to web search, product lookup, generic browser automation, or miner firmware workflow.

## Default Target

- Proxmox VM: `108`
- VM name: `Windows11Games`
- noVNC tab label: `pve-novnc-108`
- noVNC URL: `https://192.0.2.26:8006/?console=kvm&novnc=1&vmid=108&vmname=Windows11Games&node=pve&resize=off&cmd=`

## Steam App URLs

- Banana: `steam://rungameid/2923300`
- NGU Idle: `steam://rungameid/1147690`

## Open/Focus Workflow

1. Inspect VM `108` status first.
2. If VM `108` is stopped and Nick asked to open one of these games/apps, start it.
3. Prefer QEMU Guest Agent for launch and process checks when available.
4. Use noVNC for visual confirmation and leave the console/tab open after a successful open request.
5. Verify after action with QGA process list, Steam-visible state, or noVNC screenshot before saying done.
6. If QGA is flaky, say so plainly and use noVNC as fallback evidence.

## Hashcore Disambiguation

Short game/app wording like `open hashcore`, `switch to hashcore`, or `check hashcore` means the Windows11Games app/window.

Only use the Hashcore miner/firmware workflow when Nick explicitly mentions miner context such as firmware install, ASICs, VNish, pool changes, miner scan, target IP/MAC/model, device rows, or Hashcore Toolkit miner operations.

## noVNC Remote Keys

Local browser key combos may not reach the Windows VM. Use noVNC page controls/IDs when needed:

- `noVNC_toggle_windows_button`
- `noVNC_toggle_alt_button`
- `noVNC_toggle_ctrl_button`
- `noVNC_send_tab_button`
- `noVNC_send_esc_button`

## Firmware Workflow Guardrail

For Hashcore firmware/miner tasks only, keep the existing safety rule: use PVE noVNC as the primary UI path and `asic-rs` as source of truth before and after installs. Do not click firmware install unless the visible Hashcore row exactly matches the external `asic-rs` target identity.
