---
name: "windows11games-game-control"
description: "Route game names to Windows VM"
status: proposal
version: "v1"
date: "2026-07-12T19:12:54.687Z"
---

# Windows11Games Game Control

## Hard Trigger Rule

When Nick says `open banana`, `open ngu`, `open nguidle`, `open ngu idle`, or `open hashcore`, always treat it as a Windows11Games VM request.

Default target:

- Proxmox VM: `108`
- VM name: `Windows11Games`
- noVNC URL: `https://192.0.2.26:8006/?console=kvm&novnc=1&vmid=108&vmname=Windows11Games&node=pve&resize=off&cmd=`

Do not treat these short requests as web browsing, search, product lookup, or a generic browser task.

## Steam App IDs

- Banana: `steam://rungameid/2923300`
- NGU Idle: `steam://rungameid/1147690`

## Workflow

1. Inspect VM `108` status first.
2. If the VM is stopped and Nick asked to open one of these games/apps, start VM `108`.
3. Prefer QEMU Guest Agent for launch and process checks when available.
4. Keep or open the `pve-novnc-108` console for visual verification.
5. Verify after action with QGA process list, noVNC screenshot, or Steam-visible state before saying done.
6. If QGA is flaky, say that plainly and use noVNC as the fallback.

## Hashcore Disambiguation

Short wording like `open hashcore` means the game/app on Windows11Games.

Only use Hashcore miner/firmware workflow when Nick explicitly mentions miner context such as firmware install, ASICs, VNish, pool changes, miner scan, target IP/MAC/model, or device rows.

## noVNC Remote Key Notes

Local browser key combos may not reach the Windows VM. For noVNC remote keys, use the page controls/IDs when needed:

- `noVNC_toggle_windows_button`
- `noVNC_toggle_alt_button`
- `noVNC_toggle_ctrl_button`
- `noVNC_send_tab_button`
- `noVNC_send_esc_button`
