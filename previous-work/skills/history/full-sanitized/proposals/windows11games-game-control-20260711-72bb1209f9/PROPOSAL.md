---
name: "windows11games-game-control"
description: "Add Hashcore noVNC workflow"
status: proposal
version: "v1"
date: "2026-07-11T00:18:49.926Z"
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
- Helper path, when present: `scripts/windows11games_game_control.sh`
- Proxmox noVNC console URL for interactive Hashcore work after logging into PVE: `https://192.0.2.26:8006/?console=kvm&novnc=1&vmid=108&vmname=Windows11Games&node=pve&resize=off&cmd=`

## Required Behavior For Games

1. Inspect the existing game-control helper and VM state before acting.
2. Use the helper for known games when available, for example:

```bash
scripts/windows11games_game_control.sh start banana
scripts/windows11games_game_control.sh stop banana
scripts/windows11games_game_control.sh status banana
scripts/windows11games_game_control.sh start nguidle
scripts/windows11games_game_control.sh stop nguidle
scripts/windows11games_game_control.sh status nguidle
```

3. Verify the actual Windows process state after the action, for example `Banana.exe` or `NGUIdle.exe`, through the helper, QGA, or the established Windows11Games control path.
4. Report the VM/game/process result, not a browser tab result.
5. Do not open a browser search, Steam store page, Kongregate page, Armor Games page, or other web page unless Nick explicitly asks for a website/browser page.
6. If a requested game name is ambiguous, first check the helper's known game aliases and prior memory for Windows11Games before falling back to web/browser interpretation.

## Required Behavior For Hashcore And Firmware

Use the Proxmox noVNC console as the primary interactive path for Hashcore Toolkit work, especially firmware installs.

Rules:

- Open or use the PVE noVNC URL above after logging into PVE before trying QGA coordinate automation.
- Use QGA/scripted coordinate clicks only for low-risk setup checks or as a fallback when noVNC is unavailable, not as the primary path for firmware installation.
- Do not spend extended time reverse-engineering Hashcore GUI coordinates, scheduled tasks, or screenshots when the noVNC console is available.
- Before installing firmware, verify the target miner identity outside Hashcore with `asic-rs` when available: IP, model, firmware, control board, MAC, and pools.
- In Hashcore, verify the visible selected row matches the target miner before clicking `Install firmware`.
- For Nick's VNish/Hashcore defaults, expect the Hashcore install dialog to show firmware name `megaminer`, version `1.3.3`, directory `C:\Users\Windows11Games\Downloads`, threads `3`, and SSH port `22`, unless Nick says otherwise.
- After firmware install, verify with `asic-rs` that firmware changed to VNish/Hashcore, pools are still Nick's intended pools, and at least one intended pool is alive and accepting shares.
- If the install needs manual action through noVNC, say exactly what screen/action is needed instead of continuing fragile automation.

## Known Game Meaning

- `banana` means the Banana game on Windows11Games, not a Google search and not the Steam store page.
- `nguidle`, `ngu idle`, and `ngu` mean NGU Idle on Windows11Games, not a web game page, unless Nick explicitly says browser/web page.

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
