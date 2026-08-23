---
name: "windows11games-game-control"
description: "Add Hashcore Toolkit with helper script update"
status: proposal
version: "v2"
date: "2026-07-03T03:01:03.187Z"
---

# Update: Hashcore Toolkit on Windows11Games

Add Hashcore Toolkit as a known Windows11Games app and update the helper script in the same proposal. This proposal should not be applied as prose-only; the bundled script support file is part of the change.

## Known Games Addition

Add this under `Known Games` in `SKILL.md`:

- `hashcore`
  - Aliases: `hashcore-toolkit`, `toolkit`, `hashcoretoolkit`.
  - Process: `hashcore-toolkit`.
  - Launch method: direct executable through an interactive scheduled task under `windows11games`.
  - Temporary task name: `OpenClawStartHashcoreToolkit`.
  - Executable: `C:\Users\Windows11Games\Downloads\HashcoreToolkit-1.6.1-Windows\hashcore-toolkit.exe`.
  - Working directory: `C:\Users\Windows11Games\Downloads\HashcoreToolkit-1.6.1-Windows`.

## Primary Commands Addition

Add examples:

```bash
scripts/windows11games_game_control.sh start hashcore
scripts/windows11games_game_control.sh stop hashcore
scripts/windows11games_game_control.sh status hashcore
```

## Script Change Bundled

Replace `scripts/windows11games_game_control.sh` with the bundled support file in this proposal. It adds:

- `hashcore-toolkit` to `KNOWN_PROCS` so `close-all` can stop it.
- A `set_game` case for `hashcore|hashcore-toolkit|hashcoretoolkit|toolkit`.
- `LAUNCH_MODE=steam` for Banana and NGU Idle, preserving existing Steam appid behavior.
- `LAUNCH_MODE=direct` for Hashcore Toolkit.
- Direct executable launcher generation:
  - `cd /d "<WORKDIR>"`
  - `start "" "<EXE_PATH>"`
- Quoted `Stop-Process -Name '$PROC'` so process names with hyphens are handled correctly.
- Usage text that includes `hashcore`.

## Operational Note

If a desktop shortcut points to `C:\Windows\system32\config\systemprofile\Downloads\...`, treat that as stale. Use the verified executable under the `Windows11Games` user Downloads folder instead.

## Verification After Apply

After applying this proposal, verify from the skill directory:

```bash
scripts/windows11games_game_control.sh status hashcore
scripts/windows11games_game_control.sh start hashcore
scripts/windows11games_game_control.sh status hashcore
scripts/windows11games_game_control.sh stop hashcore
scripts/windows11games_game_control.sh status hashcore
```

Expected proof:

- VM 108 is running or resumes cleanly.
- `hashcore-toolkit` starts without a duplicate process.
- Status sees `Hashcore Toolkit` running by process name.
- Stop closes it and status reports not running.
- Temporary scheduled task and launcher file are cleaned up after start.
