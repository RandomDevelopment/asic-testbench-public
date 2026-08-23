---
name: "windows11games-game-control"
description: "Add Computer Use Hashcore console steps"
status: proposal
version: "v1"
date: "2026-07-11T05:26:01.526Z"
---

# Windows11Games Control

## Trigger Rule

When Nick says commands such as:

- `open banana`
- `close banana`
- `open nguidle`
- `close nguidle`
- `open ngu idle`
- `close ngu idle`

interpret these as Windows11Games VM game-control requests by default, not web browsing or web search requests.

When Nick asks to use Hashcore, open Hashcore, install VNish/Vinish, install firmware, or manage miner firmware from Hashcore, treat it as a Windows11Games VM Hashcore-control request.

## Default Target

Use the Windows games VM:

- Proxmox VM: `108`
- VM name: `Windows11Games`
- Helper path, when present: `skills/windows11games-game-control/scripts/windows11games_game_control.sh`
- Proxmox noVNC console URL for interactive Hashcore work after logging into PVE: `https://192.0.2.26:8006/?console=kvm&novnc=1&vmid=108&vmname=Windows11Games&node=pve&resize=off&cmd=`

## Required Behavior For Games

1. Inspect the existing game-control helper and VM state before acting.
2. Use the helper for known games when available, for example:

```bash
skills/windows11games-game-control/scripts/windows11games_game_control.sh start banana
skills/windows11games-game-control/scripts/windows11games_game_control.sh stop banana
skills/windows11games-game-control/scripts/windows11games_game_control.sh status banana
skills/windows11games-game-control/scripts/windows11games_game_control.sh start nguidle
skills/windows11games-game-control/scripts/windows11games_game_control.sh stop nguidle
skills/windows11games-game-control/scripts/windows11games_game_control.sh status nguidle
skills/windows11games-game-control/scripts/windows11games_game_control.sh start hashcore
skills/windows11games-game-control/scripts/windows11games_game_control.sh stop hashcore
skills/windows11games-game-control/scripts/windows11games_game_control.sh status hashcore
```

3. Verify the actual Windows process state after the action, for example `Banana.exe`, `NGUIdle.exe`, or `hashcore-toolkit.exe`, through the helper, QGA, or the established Windows11Games control path.
4. Report the VM/game/process result, not a browser tab result.
5. Do not open a browser search, Steam store page, Kongregate page, Armor Games page, or other web page unless Nick explicitly asks for a website/browser page.
6. If a requested game name is ambiguous, first check the helper's known game aliases and prior memory for Windows11Games before falling back to web/browser interpretation.

## Required Behavior For Hashcore And Firmware

Use the Proxmox noVNC console as the primary interactive path for Hashcore Toolkit work, especially firmware installs.

Rules:

- Open or use the PVE noVNC URL above after logging into PVE before trying QGA coordinate automation.
- Use Computer Use against the visible Proxmox noVNC console for Hashcore GUI steps: selecting a miner row, opening the install dialog, verifying firmware fields, and clicking Hashcore buttons.
- Begin any Computer Use turn with the desktop/app-state check required by the available Computer Use tool, then use screenshots/element state from the Proxmox browser/noVNC window rather than guessing coordinates.
- Keep QGA/scripted PowerShell for low-risk process control and status checks only: start Hashcore, close Hashcore, confirm process state, or prepare files. Do not use QGA coordinate clicks as the primary firmware-install path while noVNC is available.
- Do not spend extended time reverse-engineering Hashcore GUI coordinates, scheduled tasks, or screenshots when the noVNC console is available.
- Before installing firmware, verify the target miner identity outside Hashcore with `asic-rs` when available: IP, model, firmware, control board, MAC, and pools.
- In Hashcore, visually verify the selected row in the noVNC console matches the target miner before clicking `Install firmware` or any equivalent destructive/action button.
- For Nick's VNish/Hashcore defaults, expect the Hashcore install dialog to show firmware name `megaminer`, version `1.3.3`, directory `C:\Users\Windows11Games\Downloads`, threads `3`, and SSH port `22`, unless Nick says otherwise.
- If Hashcore shows a scary prompt, firmware mismatch, missing device, wrong IP/MAC/model, or unclear selected row, stop and report exactly what is visible before clicking install.
- After firmware install, verify with `asic-rs` that firmware changed to VNish/Hashcore, pools are still Nick's intended pools, and at least one intended pool is alive and accepting shares.
- If the install needs manual action through noVNC, say exactly what screen/action is needed instead of continuing fragile automation.

## Hashcore Computer Use Workflow

For Hashcore firmware work, use this order:

1. Verify VM 108 state from Proxmox, then start/resume it if needed.
2. Start Hashcore with the helper or confirm `hashcore-toolkit` is already running.
3. Open/focus the Proxmox noVNC URL for VM 108 in the OpenClaw browser.
4. Use Computer Use screenshots/app state to locate the Windows desktop and Hashcore window inside noVNC.
5. Verify the target miner outside Hashcore with `asic-rs`.
6. In the visible Hashcore UI, select the miner row only after matching IP/model/MAC/control-board evidence.
7. Verify the install dialog fields before clicking install.
8. Let Nick perform manual noVNC clicks when the GUI state is ambiguous or when the risk is higher than the automation confidence.
9. After install or manual action, verify the miner from `asic-rs`, not from Hashcore alone.
10. Close Hashcore when finished if Nick asks, and verify `hashcore-toolkit` is not running.

## Known Game Meaning

- `banana` means the Banana game on Windows11Games, not a Google search and not the Steam store page.
- `nguidle`, `ngu idle`, and `ngu` mean NGU Idle on Windows11Games, not a web game page, unless Nick explicitly says browser/web page.
- `hashcore` means Hashcore Toolkit on Windows11Games when the context is miner firmware, VNish, ASIC flashing, or firmware install.

## Reporting

Keep confirmations short and concrete:

```text
Done. Opened Banana on Windows11Games and verified `Banana.exe` is running.
```

or

```text
Done. Closed NGU Idle on Windows11Games and verified `NGUIdle.exe` is not running.
```

For Hashcore firmware work, report the target miner IP/model/MAC, firmware version before and after, pool/share verification, and any manual noVNC action Nick performed.

If verification fails, say exactly what was checked and what blocked it.
