---
name: "windows11games-game-control"
description: "Route game commands to Windows11Games VM"
status: proposal
version: "v1"
date: "2026-07-05T18:19:21.831Z"
---

# Windows11Games Game Command Routing Update

## Trigger Rule

When Nick says commands such as:

- `open banana`
- `close banana`
- `open nguidle`
- `close nguidle`
- `open ngu idle`
- `close ngu idle`

interpret these as Windows11Games VM game-control requests by default, not web browsing or web search requests.

## Default Target

Use the Windows games VM:

- Proxmox VM: `108`
- VM name: `Windows11Games`
- Helper path, when present: `scripts/windows11games_game_control.sh`

## Required Behavior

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

If verification fails, say exactly what was checked and what blocked it.
