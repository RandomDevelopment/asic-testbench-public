#!/usr/bin/env bash
set -euo pipefail

ACTION="${1:-status}"
GAME="${2:-banana}"
PVE_HOST="${PVE_HOST:-operator@example.invalid}"
PVE_PASSWORD="<REDACTED_SECRET>"
VMID="${VMID:-108}"
WIN_USER="<REDACTED_SECRET>"

KNOWN_PROCS=(Banana NGUIdle hashcore-toolkit)

set_game() {
  case "${1,,}" in
    banana)
      GAME_LABEL="Banana"
      PROC="Banana"
      APPID="2923300"
      TASK="OpenClawStartBanana"
      LAUNCHER='C:\OpenClawStartBanana.cmd'
      LAUNCHER_SCH='C:/OpenClawStartBanana.cmd'
      LAUNCH_MODE="steam"
      ;;
    ngu|nguidle|ngu-idle|opennguidle)
      GAME_LABEL="NGU Idle"
      PROC="NGUIdle"
      APPID="1147690"
      TASK="OpenClawStartNGUIdle"
      LAUNCHER='C:\OpenClawStartNGUIdle.cmd'
      LAUNCHER_SCH='C:/OpenClawStartNGUIdle.cmd'
      LAUNCH_MODE="steam"
      ;;
    hashcore|hashcore-toolkit|hashcoretoolkit|toolkit)
      GAME_LABEL="Hashcore Toolkit"
      PROC="hashcore-toolkit"
      TASK="OpenClawStartHashcoreToolkit"
      LAUNCHER='C:\OpenClawStartHashcoreToolkit.cmd'
      LAUNCHER_SCH='C:/OpenClawStartHashcoreToolkit.cmd'
      LAUNCH_MODE="direct"
      EXE_PATH='C:\Users\Windows11Games\Downloads\HashcoreToolkit-1.6.1-Windows\hashcore-toolkit.exe'
      WORKDIR='C:\Users\Windows11Games\Downloads\HashcoreToolkit-1.6.1-Windows'
      ;;
    *)
      echo "Unknown game: $1. Add it to the windows11games-game-control skill first." >&2
      exit 2
      ;;
  esac
  if [[ "${LAUNCH_MODE:-steam}" == "steam" ]]; then
    LAUNCH_CMD="steam://rungameid/$APPID"
  else
    LAUNCH_CMD=""
  fi
}

ssh_pve() {
  sshpass -p "$PVE_PASSWORD" ssh -o StrictHostKeyChecking=no "$PVE_HOST" "$@"
}

qga() {
  ssh_pve qm guest exec "$VMID" -- "$@"
}

ps_b64() {
  printf '%s' "$1" | iconv -f UTF-8 -t UTF-16LE | base64 -w0
}

qga_ps() {
  local enc
  enc="$(ps_b64 "$1")"
  qga powershell.exe -NoProfile -EncodedCommand "$enc"
}

vm_status() {
  ssh_pve qm status "$VMID"
}

vm_config_state() {
  ssh_pve "qm config '$VMID' | grep -E '^vmstate:|^lock:' || true"
}

wait_qga() {
  for _ in $(seq 1 30); do
    if ssh_pve qm guest cmd "$VMID" ping >/dev/null 2>&1; then
      return 0
    fi
    sleep 5
  done
  echo "QEMU Guest Agent did not become ready on VM $VMID" >&2
  return 1
}

process_json() {
  qga_ps "Get-Process $PROC -ErrorAction SilentlyContinue | Select-Object Id,SI,ProcessName,MainWindowTitle | ConvertTo-Json -Compress"
}

process_running() {
  local result
  result="$(qga_ps "if (Get-Process -Name '$PROC' -ErrorAction SilentlyContinue) { exit 0 } else { exit 1 }" 2>/dev/null || true)"
  grep -q '"exitcode"[[:space:]]*:[[:space:]]*0' <<<"$result"
}

cleanup_launcher() {
  qga cmd.exe /c schtasks /Delete /TN "$TASK" /F >/dev/null 2>&1 || true
  qga_ps "Remove-Item -LiteralPath '$LAUNCHER' -Force -ErrorAction SilentlyContinue" >/dev/null 2>&1 || true
}

ensure_running_for_start() {
  local status config
  status="$(vm_status)"
  echo "$status"
  config="$(vm_config_state)"
  [[ -n "$config" ]] && echo "$config"

  if [[ "$status" == *"status: running"* ]]; then
    wait_qga
    return 0
  fi
  if [[ "$status" == *"status: suspended"* ]]; then
    ssh_pve qm resume "$VMID"
    wait_qga
    return 0
  fi
  if [[ "$config" == *"vmstate:"* ]]; then
    ssh_pve qm start "$VMID"
    wait_qga
    return 0
  fi

  ssh_pve qm start "$VMID"
  wait_qga
}

start_game() {
  set_game "$GAME"
  ensure_running_for_start
  qga cmd.exe /c query user || true

  if process_running; then
    echo "$GAME_LABEL is already running."
    process_json || true
    return 0
  fi

  cleanup_launcher
  if [[ "${LAUNCH_MODE:-steam}" == "direct" ]]; then
    qga_ps "Set-Content -Path '$LAUNCHER' -Value '@echo off', 'cd /d \"$WORKDIR\"', 'start \"\" \"$EXE_PATH\"'"
  else
    qga_ps "Set-Content -Path '$LAUNCHER' -Value 'start \"\" \"$LAUNCH_CMD\"'"
  fi
  qga cmd.exe /c schtasks /Create /TN "$TASK" /TR "$LAUNCHER_SCH" /SC ONCE /ST 23:59 /RL HIGHEST /F /RU "$WIN_USER" /IT
  qga cmd.exe /c schtasks /Run /TN "$TASK"

  for _ in $(seq 1 18); do
    sleep 5
    if process_running; then
      process_json || true
      cleanup_launcher
      return 0
    fi
  done

  qga cmd.exe /c schtasks /Query /TN "$TASK" /V /FO LIST || true
  cleanup_launcher
  echo "$GAME_LABEL launch was requested but $PROC was not observed running." >&2
  exit 4
}

stop_game() {
  set_game "$GAME"
  local status
  status="$(vm_status)"
  echo "$status"
  if [[ "$status" != *"status: running"* ]]; then
    echo "VM $VMID is not running; $GAME_LABEL is closed."
    return 0
  fi

  wait_qga
  if ! process_running; then
    echo "$GAME_LABEL is already closed."
    return 0
  fi

  qga_ps "Stop-Process -Name '$PROC' -Force"
  sleep 3
  if process_running; then
    echo "$GAME_LABEL still appears to be running after Stop-Process." >&2
    process_json || true
    exit 5
  fi
  echo "$GAME_LABEL is closed."
}

status_game() {
  set_game "$GAME"
  vm_status
  vm_config_state
  wait_qga || exit 0
  if process_running; then
    echo "$GAME_LABEL is running."
    process_json || true
  else
    echo "$GAME_LABEL is not running."
  fi
}

close_all_games() {
  local status ps_names
  status="$(vm_status)"
  echo "$status"
  if [[ "$status" != *"status: running"* ]]; then
    echo "VM $VMID is not running; known games are closed."
    return 0
  fi

  wait_qga
  local ps_names=""
  for proc in "${KNOWN_PROCS[@]}"; do
    ps_names+="'$proc',"
  done
  ps_names="${ps_names%,}"
  qga_ps "\$names = @($ps_names); Get-Process -Name \$names -ErrorAction SilentlyContinue | Stop-Process -Force"
  sleep 3
  qga_ps "\$names = @($ps_names); Get-Process -Name \$names -ErrorAction SilentlyContinue | Select-Object ProcessName,Id | ConvertTo-Json -Compress"
  echo "Close-all requested for known game processes: ${KNOWN_PROCS[*]}"
}

hibernate_vm() {
  local status config
  close_all_games || true
  status="$(vm_status)"
  config="$(vm_config_state)"
  echo "$status"
  [[ -n "$config" ]] && echo "$config"
  if [[ "$status" != *"status: running"* ]]; then
    echo "VM $VMID is not running; no hibernate needed."
    return 0
  fi
  if [[ "$config" == *"lock:"* ]]; then
    echo "VM $VMID has a lock; not hibernating." >&2
    exit 6
  fi
  ssh_pve qm suspend "$VMID" --todisk 1
  vm_status
  vm_config_state
}

unhibernate_vm() {
  local status config
  status="$(vm_status)"
  config="$(vm_config_state)"
  echo "$status"
  [[ -n "$config" ]] && echo "$config"

  if [[ "$status" == *"status: running"* ]]; then
    wait_qga
    echo "VM $VMID is already running."
    return 0
  fi
  if [[ "$status" == *"status: suspended"* ]]; then
    ssh_pve qm resume "$VMID"
    wait_qga
    vm_status
    return 0
  fi
  ssh_pve qm start "$VMID"
  wait_qga
  vm_status
}

case "${ACTION,,}" in
  open|start|launch) start_game ;;
  close|stop|kill) stop_game ;;
  status|check) status_game ;;
  close-all|closeall|all-close|stop-all|stopall) close_all_games ;;
  hibernate|suspend-to-disk) hibernate_vm ;;
  unhibernate|resume|wake|start-vm) unhibernate_vm ;;
  vm-status|vmstatus) vm_status; vm_config_state ;;
  *)
    echo "Usage: $0 start|stop|status banana|nguidle|hashcore OR close-all|hibernate|unhibernate|vm-status" >&2
    exit 2
    ;;
esac
