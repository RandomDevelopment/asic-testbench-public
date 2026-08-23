---
name: "windows11games-game-control"
description: "Script-first Windows11Games start/stop/hibernate control."
status: proposal
version: "v5"
date: "2026-06-12T05:20:33.929Z"
---

# Windows11Games Game Control

Use when Nick asks to open, start, close, stop, restart, check, close all games, hibernate, or unhibernate the Windows 11 games VM, including short commands like `open banana`, `close banana`, `opennguidle`, `close all games`, `hibernate games vm`, or `unhibernate games vm`.

## Required Behavior

- This is script-first. Prefer `scripts/windows11games_game_control.sh` for start, stop, status, close-all, hibernate, and unhibernate so the workflow is reproducible and low-token.
- Use the markdown body only for routing, safety, and fallback when the script is missing or fails.
- This skill covers starting/stopping individual games, closing all known games, and hibernating/resuming VM `108`.
- When Nick mentions a new game for this Windows11Games VM workflow, update this skill proposal/live skill through Skill Workshop. Add the game mapping to both `Known Games` and the helper script.
- Do not leave new game knowledge only in chat memory if it should be reusable.

## Source Of Truth

- Proxmox host: `operator@example.invalid`.
- Games VM: VM `108`, name `Windows11Games`.
- Logged-in Windows user: `windows11games`, usually console session `1`.
- Use current workspace credentials from `TOOLS.md`; do not ask Nick for approval for read/status checks or for requested game start/stop/hibernate/resume actions.
- Do not use OpenClaw CLI to inspect OpenClaw itself. For this workflow, ordinary SSH/QGA commands are fine.

## Known Games

- `banana`
  - Steam appid: `2923300`
  - Process: `Banana`
  - Launch method: Steam appid through an interactive scheduled task.
  - Temporary task name: `OpenClawStartBanana`.
- `nguidle`
  - Aliases: `ngu`, `ngu-idle`, `opennguidle`.
  - Steam appid: `1147690`
  - Process: `NGUIdle`
  - Launch method: Steam appid through an interactive scheduled task.
  - Temporary task name: `OpenClawStartNGUIdle`.

## Primary Commands

Use these from the skill directory after install:

```bash
scripts/windows11games_game_control.sh start banana
scripts/windows11games_game_control.sh stop banana
scripts/windows11games_game_control.sh status banana
scripts/windows11games_game_control.sh start nguidle
scripts/windows11games_game_control.sh stop nguidle
scripts/windows11games_game_control.sh status nguidle
scripts/windows11games_game_control.sh close-all
scripts/windows11games_game_control.sh hibernate
scripts/windows11games_game_control.sh unhibernate
scripts/windows11games_game_control.sh vm-status
```

Expected behavior:

- `start`: verifies VM/QGA, avoids duplicate process, launches through Steam appid via temporary scheduled task, verifies process, cleans up task/file.
- `stop`: verifies VM/QGA, stops process if present, verifies it is gone.
- `status`: reports VM state and process state.
- `close-all`: stops every known game process and verifies they are absent.
- `hibernate`: closes known games first, checks VM status/config, then hibernates VM `108` using Proxmox suspend-to-disk.
- `unhibernate`: resumes VM `108` from suspended/hibernated/stopped-with-vmstate state and waits for QGA.
- `vm-status`: reports Proxmox VM status and any `vmstate` line.

## Manual Fallback

Only use this if the script is unavailable or fails and Nick needs the task completed now.

1. Inspect first:
   - `qm status 108`
   - `qm config 108 | rg '^vmstate:'`
   - if running, `qm guest cmd 108 ping`
   - `qm guest exec 108 -- cmd.exe /c query user`
   - check game processes with PowerShell, for example `Get-Process Banana,NGUIdle`.
2. If starting a game:
   - If VM `108` is stopped with a `vmstate` line, start it to resume the hibernated state. If it is suspended, use `qm resume 108`. If it is cold-stopped, start it.
   - Wait for QGA before launching the game.
   - Do not launch duplicate game processes. If the target process already exists, report that it is already open.
   - Prefer Steam appid launch through an interactive scheduled task under `windows11games`.
   - Use a temporary batch file plus `schtasks` to avoid QGA/Windows quote loss.
   - Verify the process appears in the interactive Windows session.
   - Delete the temporary scheduled task and launcher file after startup.
3. If stopping a game or closing all games:
   - If the VM is not running, report that the games cannot be running.
   - Stop known processes by name through QGA PowerShell, then verify absence.
   - Do not suspend, hibernate, shut down, or reboot the VM unless Nick explicitly asks.
4. If hibernating:
   - Close known games first.
   - Check for Proxmox locks/backups before suspend.
   - Use `qm suspend 108 --todisk 1` for a resumable hibernated state.
   - Report `qm status` and any `vmstate` line after hibernation.
5. If unhibernating:
   - If VM is suspended, use `qm resume 108`.
   - If VM is stopped and config has `vmstate:`, use `qm start 108` to resume the hibernated state.
   - If VM is already running, report that and verify QGA.
   - Wait for QGA before reporting success.

## Adding A New Game

When a new game appears in Nick's request:

1. Identify its launch source: Steam appid if Steam-managed, executable path if not.
2. Identify the process name after launch.
3. Test start, stop, and status once if Nick's request allows it.
4. Revise this skill through Skill Workshop, adding the game under `Known Games` and updating `scripts/windows11games_game_control.sh`.
5. Report the exact mapping saved.

## Reporting

Keep Telegram replies short:

- Start: `<Game> is open now. Verified on VM 108 / Windows11Games: <process>.exe is running, PID <pid>. Temporary launch task cleaned up.`
- Stop: `<Game> is closed. Verified no <process> process is running on VM 108 / Windows11Games.`
- Close all: `Closed all known games on VM 108 / Windows11Games. Verified no Banana or NGUIdle process is running.`
- Hibernate: `Windows11Games VM is hibernated. Verified <status/vmstate>.`
- Unhibernate: `Windows11Games VM is running again. QGA answered.`
- New game mapping: `Saved <game> mapping: process <process>, launch <appid/path>.`
- Blocked: include the exact failed command, exact error, and next fix.
