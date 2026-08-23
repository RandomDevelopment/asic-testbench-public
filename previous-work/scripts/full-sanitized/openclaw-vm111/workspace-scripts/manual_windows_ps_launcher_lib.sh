#!/usr/bin/env bash

set -Eeuo pipefail
umask 077

WORKSPACE="/home/user/.openclaw/workspace"
PVE_HOST="operator@example.invalid"
PVE_PASSWORD="<REDACTED_SECRET>"
WINDOWS_VMID="108"
IDENTITY_HELPER="$WORKSPACE/scripts/asic_rs_single_miner_json.py"

ASIC_JSON=''
ASIC_IP=''
ASIC_MAC='<REDACTED_IDENTITY>'
ASIC_SERIAL='<REDACTED_IDENTITY>'
ASIC_MODEL=''
ASIC_MODEL_TOKEN='<REDACTED_SECRET>'
ASIC_FIRMWARE=''
ASIC_FIRMWARE_VERSION=''
ASIC_BOARD=''
QGA_STDOUT=''

pause_before_close() {
    printf '\nPress Enter to close this window.'
    read -r _ || true
}

launcher_error() {
    printf '\nERROR: %s\n' "$*" >&2
    return 1
}

launcher_header() {
    local title="$1"
    clear 2>/dev/null || true
    printf '%s\n' "$title"
    printf '%*s\n\n' "${#title}" '' | tr ' ' '-'
    printf '%s\n' 'Every launcher verifies one exact miner through ASIC.rs and previews the PowerShell action first.'
}

require_launcher_tools() {
    local command
    for command in jq python3 ssh sshpass timeout iconv base64 sha256sum; do
        command -v "$command" >/dev/null 2>&1 || launcher_error "Required command is missing: $command"
    done
    [[ -x "$IDENTITY_HELPER" ]] || launcher_error "ASIC.rs identity helper is missing or not executable: $IDENTITY_HELPER"
}

ps_single_quote() {
    sed "s/'/''/g" <<<"$1"
}

load_asic_identity() {
    local ip="$1" board_raw
    ASIC_JSON="$(python3 "$IDENTITY_HELPER" --ip "$ip")" || return 1
    ASIC_IP="$(jq -er '.ip' <<<"$ASIC_JSON")"
    ASIC_MAC="<REDACTED_IDENTITY>"$ASIC_JSON")"
    ASIC_SERIAL="<REDACTED_IDENTITY>"not available"' <<<"$ASIC_JSON")"
    ASIC_MODEL="$(jq -er '.model' <<<"$ASIC_JSON")"
    ASIC_FIRMWARE="$(jq -er '.firmware' <<<"$ASIC_JSON")"
    ASIC_FIRMWARE_VERSION="$(jq -r '.firmware_version // "not available"' <<<"$ASIC_JSON")"
    board_raw="$(jq -er '.control_board' <<<"$ASIC_JSON" | tr '[:upper:]' '[:lower:]' | tr -cd '[:alnum:]')"
    case "$board_raw" in
        aml|amlogic) ASIC_BOARD='aml' ;;
        bb|beaglebone|beagleboneblack) ASIC_BOARD='bb' ;;
        xil|xilinx) ASIC_BOARD='xil' ;;
        cv|cvitek) ASIC_BOARD='cv' ;;
        stm|stm32) ASIC_BOARD='stm' ;;
        *) launcher_error "Unsupported control board returned by ASIC.rs: $board_raw"; return 1 ;;
    esac
    ASIC_MODEL_TOKEN="<REDACTED_SECRET>"$ASIC_MODEL" | tr -cd '[:alnum:]')"

    printf '\nVerified ASIC.rs identity:\n'
    printf '  IP: %s\n' "$ASIC_IP"
    printf '  MAC: %s\n' "$ASIC_MAC"
    printf '  Serial: %s\n' "$ASIC_SERIAL"
    printf '  Model: %s\n' "$ASIC_MODEL"
    printf '  Firmware: %s %s\n' "$ASIC_FIRMWARE" "$ASIC_FIRMWARE_VERSION"
    printf '  Control board: %s\n' "$ASIC_BOARD"
}

prompt_and_load_target() {
    local ip
    printf 'Miner IP: '
    read -r ip
    [[ -n "$ip" ]] || launcher_error 'No miner IP was entered.'
    load_asic_identity "$ip"
}

pve() {
    sshpass -p "$PVE_PASSWORD" ssh -n -o StrictHostKeyChecking=no -o ConnectTimeout=10 "$PVE_HOST" "$@"
}

ensure_windows_ready() {
    local status deadline
    status="$(pve qm status "$WINDOWS_VMID")" || launcher_error "Could not read Windows VM $WINDOWS_VMID status."
    if grep -q 'status: stopped' <<<"$status"; then
        printf '\nStarting Windows11Games VM %s...\n' "$WINDOWS_VMID"
        pve qm start "$WINDOWS_VMID" >/dev/null
    elif grep -q 'status: suspended' <<<"$status"; then
        printf '\nResuming Windows11Games VM %s...\n' "$WINDOWS_VMID"
        pve qm resume "$WINDOWS_VMID" >/dev/null
    elif ! grep -q 'status: running' <<<"$status"; then
        launcher_error "Windows VM has unsupported state: $status"
        return 1
    fi

    deadline=$((SECONDS + 600))
    while (( SECONDS < deadline )); do
        if pve qm agent "$WINDOWS_VMID" ping >/dev/null 2>&1 && \
           timeout 30s sshpass -p "$PVE_PASSWORD" ssh -n -o StrictHostKeyChecking=no -o ConnectTimeout=10 "$PVE_HOST" \
             qm guest exec "$WINDOWS_VMID" -- cmd.exe /c exit 0 >/dev/null 2>&1; then
            printf 'Windows VM and guest agent are ready.\n'
            return 0
        fi
        sleep 10
    done
    launcher_error 'Windows VM did not become ready within 10 minutes.'
}

qga_powershell() {
    local command="$1" encoded raw guest_status out_data err_data
    encoded="$(printf '%s' "$command" | iconv -f UTF-8 -t UTF-16LE | base64 -w0)"
    raw="$(timeout 7200s sshpass -p "$PVE_PASSWORD" ssh -n -o StrictHostKeyChecking=no -o ConnectTimeout=10 "$PVE_HOST" \
      qm guest exec "$WINDOWS_VMID" --timeout 0 -- powershell.exe -NoLogo -NoProfile -NonInteractive -ExecutionPolicy Bypass -EncodedCommand "$encoded")" || {
        launcher_error 'Windows QGA transport failed.'
        return 1
    }
    guest_status="$(jq -er 'if (.exited == 1 and (.exitcode|type)=="number") then .exitcode else error("invalid QGA response") end' <<<"$raw")" || {
        launcher_error 'Windows returned malformed QGA status.'
        return 1
    }
    out_data="$(jq -r '."out-data" // empty' <<<"$raw")"
    err_data="$(jq -r '."err-data" // empty' <<<"$raw")"
    if [[ "$err_data" == '#< CLIXML'* && "$err_data" != *'<S S="Error"'* ]]; then
        err_data=''
    fi
    QGA_STDOUT="$out_data"
    [[ -n "$out_data" ]] && printf '%s\n' "$out_data"
    [[ -n "$err_data" ]] && printf '%s\n' "$err_data" >&2
    if [[ "$guest_status" != 0 ]]; then
        launcher_error "PowerShell exited with code $guest_status."
        return 1
    fi
}

sync_windows_script() {
    local local_script="$1" windows_script="$2" label="$3"
    local expected observed command payload remote chunk offset index
    [[ -f "$local_script" ]] || launcher_error "Canonical script is missing: $local_script"
    expected="$(sha256sum "$local_script" | awk '{print $1}')"
    command="\$ErrorActionPreference='Stop'; if (Test-Path -LiteralPath '$windows_script' -PathType Leaf) { Write-Output ('SCRIPT_SHA256=' + (Get-FileHash -LiteralPath '$windows_script' -Algorithm SHA256).Hash.ToLowerInvariant()) } else { Write-Output 'SCRIPT_SHA256=missing' }; exit 0"
    qga_powershell "$command" >/dev/null || return 1
    observed="$(grep '^SCRIPT_SHA256=' <<<"$QGA_STDOUT" | tail -n1 | cut -d= -f2 | tr '[:upper:]' '[:lower:]' | tr -d '\r\n')"
    if [[ "$observed" == "$expected" ]]; then
        printf '%s is current on Windows.\n' "$label"
        return 0
    fi

    printf 'Updating %s on Windows and verifying its hash...\n' "$label"
    payload="$(base64 -w0 "$local_script")"
    remote="C:\\Users\\Windows11Games\\Desktop\\Miner-Test-Automation\\manual-sync-$$.b64"
    command="\$ErrorActionPreference='Stop'; New-Item -ItemType Directory -Path 'C:\Users\Windows11Games\Desktop\Miner-Test-Automation' -Force | Out-Null; [IO.File]::WriteAllText('$remote','',[Text.Encoding]::ASCII); exit 0"
    qga_powershell "$command" >/dev/null || return 1
    index=0
    for ((offset=0; offset<${#payload}; offset+=3000)); do
        chunk="${payload:offset:3000}"
        command="\$ErrorActionPreference='Stop'; \$stream=[IO.File]::Open('$remote',[IO.FileMode]::OpenOrCreate,[IO.FileAccess]::Write,[IO.FileShare]::None); try { \$stream.Position=$offset; \$bytes=[Text.Encoding]::ASCII.GetBytes('$chunk'); \$stream.Write(\$bytes,0,\$bytes.Length); exit 0 } finally { \$stream.Dispose() }"
        qga_powershell "$command" >/dev/null || return 1
        index=$((index + 1))
    done
    command="\$ErrorActionPreference='Stop'; try { \$bytes=[Convert]::FromBase64String([IO.File]::ReadAllText('$remote',[Text.Encoding]::ASCII)); [IO.File]::WriteAllBytes('$windows_script',\$bytes); Write-Output ('SCRIPT_SHA256=' + (Get-FileHash -LiteralPath '$windows_script' -Algorithm SHA256).Hash.ToLowerInvariant()); exit 0 } finally { Remove-Item -LiteralPath '$remote' -Force -ErrorAction SilentlyContinue }"
    qga_powershell "$command" >/dev/null || return 1
    observed="$(grep '^SCRIPT_SHA256=' <<<"$QGA_STDOUT" | tail -n1 | cut -d= -f2 | tr '[:upper:]' '[:lower:]' | tr -d '\r\n')"
    [[ "$observed" == "$expected" ]] || launcher_error "$label hash verification failed after synchronization."
    printf '%s synchronized and verified.\n' "$label"
}

run_ps_command() {
    local description="$1" command="$2" log_path wrapped readback run_status
    log_path="C:\\Users\\Windows11Games\\Desktop\\Miner-Test-Automation\\manual-$RANDOM-$(date +%Y%m%d-%H%M%S).log"
    printf '\nRunning %s...\n\n' "$description"
    wrapped="\$ErrorActionPreference='Stop'; New-Item -ItemType Directory -Path 'C:\Users\Windows11Games\Desktop\Miner-Test-Automation' -Force | Out-Null; \$status=0; \$lines=@(); try { \$lines=@($command *>&1); if (\$LASTEXITCODE -and \$LASTEXITCODE -ne 0) { \$status=[int]\$LASTEXITCODE } } catch { \$lines += \$_ | Out-String; \$status=1 }; \$lines | Out-String -Width 240 | Set-Content -LiteralPath '$log_path' -Encoding UTF8; exit \$status"
    if qga_powershell "$wrapped" >/dev/null; then
        run_status=0
    else
        run_status=$?
    fi
    readback="\$ErrorActionPreference='Stop'; if (-not (Test-Path -LiteralPath '$log_path' -PathType Leaf)) { Write-Error 'Manual transcript is missing.'; exit 2 }; Get-Content -LiteralPath '$log_path' -Raw; exit 0"
    if qga_powershell "$readback"; then
        printf '\nWindows transcript: %s\n' "$log_path"
    else
        launcher_error "Could not read the Windows transcript: $log_path"
        return 1
    fi
    return "$run_status"
}

confirm_exact() {
    local prompt="$1" expected="$2" response
    printf '\n%s\nType %s to continue: ' "$prompt" "$expected"
    read -r response
    [[ "$response" == "$expected" ]]
}
