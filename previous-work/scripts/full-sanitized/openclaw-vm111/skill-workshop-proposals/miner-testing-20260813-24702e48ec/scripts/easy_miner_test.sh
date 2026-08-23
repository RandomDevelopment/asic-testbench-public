#!/usr/bin/env bash
#
# Deterministic MegaMiner S21 / S19j Pro preparation and 30+ minute test runner.
#
# This script is intended to run on OpenClaw VM 111. It keeps ASIC.rs MCP open
# for the entire workflow, starts Windows11Games VM 108 when needed, passes an
# ASIC.rs-verified manifest to one Windows PowerShell batch invocation per
# preparation stage, validates every miner without AI interpretation, gathers
# timestamped data, pauses miners at closeout, and emits stable JSON for the
# existing report/SQLite/printing pipeline.
#
# Safety defaults:
#   * dry-run unless --execute is supplied;
#   * only S21 and S19j Pro are accepted;
#   * the Canaan Nano MAC is always excluded;
#   * a target manifest, not a broad Windows-side scan, controls writes;
#   * test duration cannot be less than 30 minutes;
#   * all waits and retries are bounded;
#   * every run gets a unique durable artifact directory.

set -Eeuo pipefail
umask 077

SCRIPT_NAME="$(basename "$0")"
WORKSPACE="${WORKSPACE:-/home/user/.openclaw/workspace}"
ASIC_RS_MCP_BIN="${ASIC_RS_MCP_BIN:-/home/user/.cargo/bin/asic-rs-mcp}"
ASIC_RS_MCP_CONFIG="${ASIC_RS_MCP_CONFIG:-$WORKSPACE/config/asic-rs-mcp.toml}"
SCAN_CIDR="${SCAN_CIDR:-192.0.2.220/22}"
PVE_HOST="${PVE_HOST:-operator@example.invalid}"
PVE_PASSWORD="<REDACTED_SECRET>"
WINDOWS_VMID="${WINDOWS_VMID:-108}"
WINDOWS_WAIT_SECONDS=1800
WINDOWS_POLL_SECONDS=15
WINDOWS_PREP_SCRIPT='C:\Users\Windows11Games\Desktop\Invoke-MegaMiner-Test-Preparation.ps1'
WINDOWS_POOL_SCRIPT='C:\Users\Windows11Games\Desktop\Set-MegaMiner-Pools.ps1'
WINDOWS_S21_SCRIPT='C:\Users\Windows11Games\Desktop\Enforce-MegaMiner-VNish.ps1'
WINDOWS_HASHCORE_HELPER='C:\OpenClaw\Hashcore\hashcore_vnish_install.ps1'
REPORT_FINALIZER="${REPORT_FINALIZER:-$WORKSPACE/scripts/finalize_easy_miner_reports.py}"
PRINTER="${PRINTER:-TEST_PRINTER}"
FIRMWARE_VERSION="latest"
TEST_MINUTES=30
POLL_SECONDS=180
STABILIZE_TIMEOUT_SECONDS=1200
STABILIZE_POLL_SECONDS=60
STABILIZE_SUCCESSES=2
EXECUTE=0
LEAVE_RUNNING=0
KEEP_WINDOWS_RUNNING=1
PRINT_REPORTS=1
EXPLICIT_TARGETS=()
EXCLUDED_CANAAN_MAC='<REDACTED_IDENTITY>'

RUN_ID="$(date -u +%Y%m%dT%H%M%SZ)-$$"
OUTPUT_DIR=""
MCP_STARTED=0
MCP_ID=1
MCP_RESULT=''
FINAL_EXIT=''
COLLECTION_ERROR=0

declare -A STAB_STREAK=()
declare -A STAB_STATUS=()
declare -A STAB_REASON=()
declare -A SAMPLE_FAIL_STREAK=()
declare -A TEST_STATUS=()
declare -A TEST_REASON=()
declare -A TEST_START_UPTIME=()
declare -A TEST_LAST_UPTIME=()

usage() {
    cat <<'USAGE'
Usage:
  easy_miner_test.sh [options]

Target selection:
  --target IP                 Test one IP. Repeat for multiple miners.
  --scan-cidr CIDR            Discovery subnet. Default: 192.0.2.220/22.

Preparation:
  --firmware-version VERSION  MegaMiner VNish version or latest. Default: latest.
  --execute                   Perform pool and firmware/settings changes.
                              Without this flag, Windows stages are dry-run and
                              sampling does not start.

Test timing:
  --test-minutes N            Data window, minimum 30. Default: 30.
  --poll-seconds N            ASIC.rs sample interval, 60-300. Default: 180.
  --stabilize-timeout N       Stabilization timeout seconds, 300-1800. Default: 1200.
  --stabilize-poll N          Stabilization poll seconds, 30-300. Default: 60.

Closeout and output:
  --leave-running             Do not pause miners after the test.
  --output-dir PATH           Explicit artifact directory.
  --printer NAME              CUPS printer. Default: TEST_PRINTER.
  --no-print                  Render and index reports without printing.
  --windows-timeout N         VM/QGA readiness timeout seconds, 60-1800. Default: 1800.
  -h, --help                  Show this help.

Examples:
  # Safe preview of every supported miner discovered on the LAN
  easy_miner_test.sh

  # One S21, full preparation and 30-minute test
  easy_miner_test.sh --target 192.0.2.171 --firmware-version 1.3.3 --execute

  # Two verified targets, latest compatible local MM images, 5-minute samples
  easy_miner_test.sh --target 192.0.2.171 --target 192.0.2.20 \
    --firmware-version latest --poll-seconds 300 --execute
USAGE
}

die() {
    local code="$1"
    shift
    log ERROR "$*"
    FINAL_EXIT="$code"
    exit "$code"
}

log() {
    local level="$1"
    shift
    printf '[%s] [%s] %s\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$level" "$*"
}

is_uint() {
    [[ "$1" =~ ^[0-9]+$ ]]
}

validate_ip() {
    local ip="$1"
    [[ "$ip" =~ ^10\.0\.[0-3]\.([0-9]{1,3})$ ]] || return 1
    (( BASH_REMATCH[1] >= 1 && BASH_REMATCH[1] <= 254 ))
}

normalize_model() {
    tr '[:upper:]' '[:lower:]' <<<"$1" | sed 's/[^a-z0-9]//g'
}

normalize_board() {
    local value
    value="$(tr '[:upper:]' '[:lower:]' <<<"$1" | sed 's/[^a-z0-9]//g')"
    case "$value" in
        aml|amlogic) printf 'aml\n' ;;
        bb|beaglebone|beagleboneblack) printf 'bb\n' ;;
        xil|xilinx) printf 'xil\n' ;;
        cv|cvitek) printf 'cv\n' ;;
        stm|stm32) printf 'stm\n' ;;
        *) printf '\n' ;;
    esac
}

cleanup() {
    local prior="${1:-$?}"
    local recorded_exit="$prior"
    if [[ "${FINAL_EXIT:-}" =~ ^[0-9]+$ ]]; then
        recorded_exit="$FINAL_EXIT"
    fi
    # Write terminal proof before process cleanup. A stuck or broken MCP child
    # must never prevent the run's real exit code from being preserved.
    if [[ -n "${OUTPUT_DIR:-}" && -d "$OUTPUT_DIR" ]]; then
        jq -n \
          --arg schema_version '1.0' \
          --arg run_id "$RUN_ID" \
          --arg finished_utc "$(date -u +%Y-%m-%dT%H:%M:%SZ)" \
          --argjson exit_code "$recorded_exit" \
          '{schema_version:$schema_version,run_id:$run_id,finished_utc:$finished_utc,exit_code:$exit_code}' \
          >"$OUTPUT_DIR/run-exit.json" 2>/dev/null || true
    fi
    if (( MCP_STARTED == 1 )); then
        exec {MCP_IN_FD}>&- 2>/dev/null || true
        exec {MCP_OUT_FD}<&- 2>/dev/null || true
        if [[ "${ASIC_MCP_PID:-}" =~ ^[0-9]+$ ]] && kill -0 "$ASIC_MCP_PID" 2>/dev/null; then
            kill -TERM "$ASIC_MCP_PID" 2>/dev/null || true
            local stop_deadline=$((SECONDS + 5))
            while kill -0 "$ASIC_MCP_PID" 2>/dev/null && (( SECONDS < stop_deadline )); do
                sleep 0.2
            done
            if kill -0 "$ASIC_MCP_PID" 2>/dev/null; then
                kill -KILL "$ASIC_MCP_PID" 2>/dev/null || true
            fi
        fi
        wait "${ASIC_MCP_PID:-0}" 2>/dev/null || true
    fi
    return 0
}

interrupted() {
    FINAL_EXIT=70
    log ERROR 'Interrupted. Partial logs and samples are preserved in the run directory.'
    exit 70
}

trap 'status=$?; trap - EXIT; cleanup "$status"; exit "${FINAL_EXIT:-$status}"' EXIT
trap interrupted INT TERM HUP

while (($#)); do
    case "$1" in
        --target)
            (($# >= 2)) || { usage >&2; exit 10; }
            EXPLICIT_TARGETS+=("$2")
            shift 2
            ;;
        --scan-cidr)
            SCAN_CIDR="${2:-}"
            shift 2
            ;;
        --firmware-version)
            FIRMWARE_VERSION="${2:-}"
            shift 2
            ;;
        --execute)
            EXECUTE=1
            shift
            ;;
        --test-minutes)
            TEST_MINUTES="${2:-}"
            shift 2
            ;;
        --poll-seconds)
            POLL_SECONDS="${2:-}"
            shift 2
            ;;
        --stabilize-timeout)
            STABILIZE_TIMEOUT_SECONDS="${2:-}"
            shift 2
            ;;
        --stabilize-poll)
            STABILIZE_POLL_SECONDS="${2:-}"
            shift 2
            ;;
        --windows-timeout)
            WINDOWS_WAIT_SECONDS="${2:-}"
            shift 2
            ;;
        --leave-running)
            LEAVE_RUNNING=1
            shift
            ;;
        --output-dir)
            OUTPUT_DIR="${2:-}"
            shift 2
            ;;
        --printer)
            PRINTER="${2:-}"
            shift 2
            ;;
        --no-print)
            PRINT_REPORTS=0
            shift
            ;;
        -h|--help)
            usage
            exit 0
            ;;
        *)
            printf 'Unknown argument: %s\n' "$1" >&2
            usage >&2
            exit 10
            ;;
    esac
done

# Validate all operator inputs before starting MCP or touching VM state.
[[ "$SCAN_CIDR" =~ ^10\.0\.[0-3]\.0/(22|23|24)$|^10\.0\.0\.0/22$ ]] || {
    printf 'Unsupported scan CIDR: %s\n' "$SCAN_CIDR" >&2
    exit 10
}
[[ "$FIRMWARE_VERSION" =~ ^latest$|^[0-9]+\.[0-9]+\.[0-9]+([+-][0-9A-Za-z.-]+)?$ ]] || {
    printf 'Invalid firmware version: %s\n' "$FIRMWARE_VERSION" >&2
    exit 10
}
is_uint "$TEST_MINUTES" && (( TEST_MINUTES >= 30 && TEST_MINUTES <= 1440 )) || exit 10
is_uint "$POLL_SECONDS" && (( POLL_SECONDS >= 60 && POLL_SECONDS <= 300 )) || exit 10
is_uint "$STABILIZE_TIMEOUT_SECONDS" && (( STABILIZE_TIMEOUT_SECONDS >= 300 && STABILIZE_TIMEOUT_SECONDS <= 1800 )) || exit 10
is_uint "$STABILIZE_POLL_SECONDS" && (( STABILIZE_POLL_SECONDS >= 30 && STABILIZE_POLL_SECONDS <= 300 )) || exit 10
is_uint "$WINDOWS_WAIT_SECONDS" && (( WINDOWS_WAIT_SECONDS >= 60 && WINDOWS_WAIT_SECONDS <= 1800 )) || exit 10

for ip in "${EXPLICIT_TARGETS[@]}"; do
    validate_ip "$ip" || { printf 'Invalid target IP: %s\n' "$ip" >&2; exit 10; }
done

OUTPUT_DIR="${OUTPUT_DIR:-$WORKSPACE/state/miner-tests/easy-test-$RUN_ID}"
mkdir -p "$OUTPUT_DIR"
HUMAN_LOG="$OUTPUT_DIR/easy-test.log"
MCP_STDERR="$OUTPUT_DIR/asic-rs-mcp.stderr.log"
SAMPLES_FILE="$OUTPUT_DIR/samples.ndjson"
VALIDATION_FILE="$OUTPUT_DIR/validation.ndjson"
MANIFEST_FILE="$OUTPUT_DIR/targets.json"
FINAL_REPORT_FILE="$OUTPUT_DIR/final-report.json"
WINDOWS_DIR="$OUTPUT_DIR/windows"
mkdir -p "$WINDOWS_DIR"
touch "$SAMPLES_FILE" "$VALIDATION_FILE" "$MCP_STDERR"
exec > >(tee -a "$HUMAN_LOG") 2>&1

log START "Run $RUN_ID. Mode=$([[ $EXECUTE == 1 ]] && echo EXECUTE || echo DRY_RUN); output=$OUTPUT_DIR."

for command in jq curl ssh sshpass timeout iconv base64 sed tr python3; do
    command -v "$command" >/dev/null 2>&1 || die 10 "Required command is missing: $command"
done
[[ -x "$ASIC_RS_MCP_BIN" ]] || die 10 "ASIC.rs MCP binary is missing: $ASIC_RS_MCP_BIN"
[[ -r "$ASIC_RS_MCP_CONFIG" ]] || die 10 "ASIC.rs MCP config is missing: $ASIC_RS_MCP_CONFIG"
[[ -f "$REPORT_FINALIZER" ]] || die 10 "Report finalizer is missing: $REPORT_FINALIZER"
if (( PRINT_REPORTS == 1 )); then
    command -v lp >/dev/null 2>&1 || die 10 'Required print command is missing: lp'
    command -v lpstat >/dev/null 2>&1 || die 10 'Required print command is missing: lpstat'
fi

start_mcp() {
    log ASIC_RS "Starting one persistent ASIC.rs MCP process for discovery, validation, sampling, and pause."
    coproc ASIC_MCP { "$ASIC_RS_MCP_BIN" --config "$ASIC_RS_MCP_CONFIG" 2>>"$MCP_STDERR"; }
    exec {MCP_IN_FD}>&"${ASIC_MCP[1]}"
    exec {MCP_OUT_FD}<&"${ASIC_MCP[0]}"

    local init response
    init="$(jq -nc '{jsonrpc:"2.0",id:1,method:"initialize",params:{protocolVersion:"2025-06-18",capabilities:{},clientInfo:{name:"megaminer-easy-test",version:"1.0"}}}')"
    printf '%s\n' "$init" >&"$MCP_IN_FD"
    if ! IFS= read -r -t 30 response <&"$MCP_OUT_FD"; then
        die 20 'ASIC.rs MCP initialization timed out.'
    fi
    jq -e '.id == 1 and .result.protocolVersion' >/dev/null <<<"$response" || die 20 "ASIC.rs MCP initialization failed: $response"
    printf '%s\n' '{"jsonrpc":"2.0","method":"notifications/initialized","params":{}}' >&"$MCP_IN_FD"
    MCP_STARTED=1
}

# Call one ASIC.rs MCP tool and place the decoded JSON tool payload in
# MCP_RESULT. The function does not use command substitution because doing so
# would lose the persistent coprocess file descriptors in a subshell.
mcp_call() {
    local tool="$1"
    local arguments="$2"
    local request response response_id is_error text_payload
    MCP_ID=$((MCP_ID + 1))
    request="$(jq -nc --argjson id "$MCP_ID" --arg name "$tool" --argjson args "$arguments" '{jsonrpc:"2.0",id:$id,method:"tools/call",params:{name:$name,arguments:$args}}')"
    printf '%s\n' "$request" >&"$MCP_IN_FD"

    while true; do
        if ! IFS= read -r -t 120 response <&"$MCP_OUT_FD"; then
            log ERROR "ASIC.rs tool $tool timed out waiting for MCP response id $MCP_ID."
            return 1
        fi
        response_id="$(jq -r '.id // empty' <<<"$response" 2>/dev/null || true)"
        [[ "$response_id" == "$MCP_ID" ]] || continue
        if jq -e '.error != null' >/dev/null <<<"$response"; then
            log ERROR "ASIC.rs tool $tool returned MCP error: $(jq -c '.error' <<<"$response")"
            return 1
        fi
        is_error="$(jq -r '.result.isError // false' <<<"$response")"
        text_payload="$(jq -r '.result.content[]? | select(.type=="text") | .text' <<<"$response" | head -n1)"
        if [[ -z "$text_payload" ]] || ! jq -e . >/dev/null 2>&1 <<<"$text_payload"; then
            log ERROR "ASIC.rs tool $tool returned no valid JSON text payload."
            return 1
        fi
        MCP_RESULT="$(jq -c . <<<"$text_payload")"
        if [[ "$is_error" == true ]]; then
            log ERROR "ASIC.rs tool $tool returned tool error: $MCP_RESULT"
            return 1
        fi
        return 0
    done
}

start_mcp

# Step 1 and 2: discover through ASIC.rs, then collect full fleet identity data.
if ((${#EXPLICIT_TARGETS[@]} == 0)); then
    log DISCOVERY "Scanning $SCAN_CIDR with ASIC.rs."
    scan_args="$(jq -nc --arg subnet "$SCAN_CIDR" '{subnet:$subnet,scan_timeout_secs:45,identification_timeout_secs:8,connectivity_timeout_ms:1200}')"
    mcp_call scan_network "$scan_args" || die 20 'ASIC.rs network scan failed.'
    printf '%s\n' "$MCP_RESULT" >"$OUTPUT_DIR/scan.json"
    mapfile -t candidate_ips < <(jq -r '.miners[]? | select((.model|ascii_downcase|gsub("[^a-z0-9]";"")) == "s21" or (.model|ascii_downcase|gsub("[^a-z0-9]";"")) == "s19jpro") | .ip' <<<"$MCP_RESULT" | sort -Vu)
else
    candidate_ips=("${EXPLICIT_TARGETS[@]}")
    printf '%s\n' "$(printf '%s\n' "${candidate_ips[@]}" | sort -Vu)" >"$OUTPUT_DIR/explicit-targets.txt"
fi

((${#candidate_ips[@]} > 0)) || die 20 'No S21 or S19j Pro candidates were found.'
ips_json="$(printf '%s\n' "${candidate_ips[@]}" | sort -Vu | jq -R . | jq -s .)"
fleet_args="$(jq -nc --argjson ips "$ips_json" '{ips:$ips,per_miner_timeout_secs:35}')"
fleet_attempts=1
((${#EXPLICIT_TARGETS[@]} > 0)) && fleet_attempts=3
for ((fleet_attempt=1; fleet_attempt<=fleet_attempts; fleet_attempt++)); do
    mcp_call get_fleet_data "$fleet_args" || {
        if (( fleet_attempt == fleet_attempts )); then die 20 'ASIC.rs fleet identity read failed.'; fi
        log RETRY "ASIC.rs fleet identity call failed on attempt $fleet_attempt/$fleet_attempts; retrying in 15s."
        sleep 15
        continue
    }
    identity_errors="$(jq --argjson ips "$ips_json" '[ $ips[] as $ip | select((.results[$ip].error_type // "") != "") ] | length' <<<"$MCP_RESULT")"
    if (( identity_errors == 0 )); then break; fi
    if (( fleet_attempt == fleet_attempts )); then break; fi
    log RETRY "ASIC.rs returned $identity_errors target identity error(s) on attempt $fleet_attempt/$fleet_attempts; retrying in 15s."
    sleep 15
done
printf '%s\n' "$MCP_RESULT" >"$OUTPUT_DIR/discovery-fleet.json"

manifest_lines="$OUTPUT_DIR/manifest-lines.ndjson"
: >"$manifest_lines"
for ip in "${candidate_ips[@]}"; do
    data="$(jq -c --arg ip "$ip" '.results[$ip] // empty' <<<"$MCP_RESULT")"
    if [[ -z "$data" ]] || jq -e '.error_type != null' >/dev/null 2>&1 <<<"$data"; then
        identity_reason="$(jq -r 'if . == null or . == "" then "NOT_FOUND_OR_OFFLINE" else [(.error_type // "UNKNOWN"),(.message // "no detail")] | join(": ") end' <<<"${data:-null}" 2>/dev/null || printf 'NOT_FOUND_OR_OFFLINE')"
        if ((${#EXPLICIT_TARGETS[@]} > 0)); then
            die 20 "Explicit target $ip did not return usable ASIC.rs identity data after $fleet_attempts attempt(s): $identity_reason"
        fi
        log SKIP "$ip did not return usable ASIC.rs identity data: $identity_reason"
        continue
    fi

    raw_model="$(jq -r '.device_info.model // ""' <<<"$data")"
    model="$(normalize_model "$raw_model")"
    case "$model" in
        s21|s19jpro) ;;
        *)
            if ((${#EXPLICIT_TARGETS[@]} > 0)); then die 20 "Explicit target $ip model '$raw_model' is unsupported."; fi
            log SKIP "$ip model '$raw_model' is unsupported."
            continue
            ;;
    esac
    mac="<REDACTED_IDENTITY>""' <<<"$data" | tr '[:upper:]' '[:lower:]' | sed 's/[^0-9a-f]//g')"
    [[ ${#mac} == 12 ]] || die 20 "$ip has no valid ASIC.rs MAC address."
    if [[ "$mac" == "$EXCLUDED_CANAAN_MAC" ]]; then
        log EXCLUDED "$ip matches the hardcoded Canaan Nano MAC exclusion."
        continue
    fi
    raw_board="$(jq -r '.control_board_version.name // .control_board_version // ""' <<<"$data")"
    board="$(normalize_board "$raw_board")"
    [[ -n "$board" ]] || die 20 "$ip model=$raw_model has no supported ASIC.rs control-board identity."

    jq -nc --arg ip "$ip" --arg mac "$mac" --arg model "$model" --arg board "$board" \
      '{ip:$ip,mac:$mac,model:$model,control_board:$board,identity_source:"asic-rs-get_fleet_data"}' >>"$manifest_lines"
    log VERIFIED "$ip model=$model board=$board MAC=$mac accepted into the write manifest."
done

jq -s 'sort_by(.ip)' "$manifest_lines" >"$MANIFEST_FILE"
target_count="$(jq 'length' "$MANIFEST_FILE")"
(( target_count > 0 )) || die 20 'No supported, fully identified targets remain after validation.'
log MANIFEST "$target_count verified target(s) written to $MANIFEST_FILE."

# Proxmox/QGA helpers. VM status and readiness are checked separately: running
# power state is not treated as proof that guest-exec can run PowerShell.
pve() {
    sshpass -p "$PVE_PASSWORD" ssh -o StrictHostKeyChecking=no -o ConnectTimeout=10 "$PVE_HOST" "$@"
}

windows_guest_exec_smoke() {
    timeout 25s sshpass -p "$PVE_PASSWORD" ssh -o StrictHostKeyChecking=no -o ConnectTimeout=10 "$PVE_HOST" \
      qm guest exec "$WINDOWS_VMID" -- cmd.exe /c exit 0 >/dev/null 2>&1
}

ensure_windows_ready() {
    local status config deadline elapsed action_done=0
    status="$(pve qm status "$WINDOWS_VMID" 2>&1)" || die 30 "Could not read Windows VM $WINDOWS_VMID status: $status"
    config="$(pve qm config "$WINDOWS_VMID" 2>&1)" || die 30 "Could not read Windows VM $WINDOWS_VMID config: $config"
    log WINDOWS "Initial VM state: $status"

    if grep -q 'status: stopped' <<<"$status"; then
        log WINDOWS "Starting Windows11Games VM $WINDOWS_VMID."
        pve qm start "$WINDOWS_VMID" || die 30 "Proxmox refused to start Windows VM $WINDOWS_VMID."
        action_done=1
    elif grep -q 'status: suspended' <<<"$status"; then
        log WINDOWS "Resuming Windows11Games VM $WINDOWS_VMID."
        pve qm resume "$WINDOWS_VMID" || die 30 "Proxmox refused to resume Windows VM $WINDOWS_VMID."
        action_done=1
    elif ! grep -q 'status: running' <<<"$status"; then
        die 30 "Windows VM $WINDOWS_VMID has unsupported Proxmox state: $status"
    fi

    deadline=$((SECONDS + WINDOWS_WAIT_SECONDS))
    while (( SECONDS < deadline )); do
        elapsed=$((WINDOWS_WAIT_SECONDS - (deadline - SECONDS)))
        status="$(pve qm status "$WINDOWS_VMID" 2>&1 || true)"
        if grep -q 'status: running' <<<"$status" && pve qm agent "$WINDOWS_VMID" ping >/dev/null 2>&1 && windows_guest_exec_smoke; then
            log WINDOWS "VM $WINDOWS_VMID is running, QGA answers, and guest-exec succeeded after ${elapsed}s. start_or_resume=$action_done."
            return 0
        fi
        log WINDOWS "Waiting for VM $WINDOWS_VMID PowerShell readiness: elapsed=${elapsed}s, timeout=${WINDOWS_WAIT_SECONDS}s, state='$status'."
        sleep "$WINDOWS_POLL_SECONDS"
    done
    die 30 "WINDOWS_VM_STARTUP_ERROR: VM $WINDOWS_VMID did not provide working QGA guest-exec within ${WINDOWS_WAIT_SECONDS}s. Last state: $status"
}

qga_powershell() {
    local stage="$1"
    local command="$2"
    local encoded raw_file raw ssh_status guest_status out_data err_data attempt
    QGA_STDOUT=''
    encoded="$(printf '%s' "$command" | iconv -f UTF-8 -t UTF-16LE | base64 -w0)"
    raw_file="$WINDOWS_DIR/${stage}.qga.json"
    for attempt in 1 2 3; do
        set +e
        raw="$(timeout 7200s sshpass -p "$PVE_PASSWORD" ssh -o StrictHostKeyChecking=no -o ConnectTimeout=10 "$PVE_HOST" \
          qm guest exec "$WINDOWS_VMID" -- powershell.exe -NoLogo -NoProfile -NonInteractive -ExecutionPolicy Bypass -EncodedCommand "$encoded" 2>&1)"
        ssh_status=$?
        set -e
        printf '%s\n' "$raw" >"$WINDOWS_DIR/${stage}.attempt-${attempt}.qga.json"
        if (( ssh_status == 0 )); then break; fi
        log RETRY "Windows stage $stage QGA transport failed on attempt $attempt/3 with exit $ssh_status."
        (( attempt < 3 )) && sleep 15
    done
    printf '%s\n' "$raw" >"$raw_file"
    if (( ssh_status != 0 )); then
        log ERROR "Windows stage $stage failed at QGA transport after 3 attempts. Raw response: $raw_file"
        return 1
    fi
    if ! guest_status="$(jq -er 'if (.exited == 1 and (.exitcode | type) == "number") then .exitcode else error("QGA response lacks exited=1 and a numeric exitcode") end' <<<"$raw" 2>/dev/null)"; then
        log ERROR "Windows stage $stage returned malformed QGA JSON or no authoritative guest exit code. Raw response: $raw_file"
        return 1
    fi
    out_data="$(jq -r '."out-data" // empty' <<<"$raw" 2>/dev/null || true)"
    err_data="$(jq -r '."err-data" // empty' <<<"$raw" 2>/dev/null || true)"
    QGA_STDOUT="$out_data"
    [[ -n "$out_data" ]] && printf '%s\n' "$out_data" | tee "$WINDOWS_DIR/${stage}.stdout.log"
    [[ -n "$err_data" ]] && printf '%s\n' "$err_data" | tee "$WINDOWS_DIR/${stage}.stderr.log" >&2
    if [[ "$guest_status" != 0 ]]; then
        log ERROR "Windows stage $stage returned guest exit $guest_status. Raw response: $raw_file"
        return 1
    fi
    return 0
}

windows_script_preflight() {
    local ps_command
    ps_command="\$required=@('$WINDOWS_PREP_SCRIPT','$WINDOWS_POOL_SCRIPT','$WINDOWS_S21_SCRIPT','$WINDOWS_HASHCORE_HELPER'); \$missing=@(\$required | Where-Object { -not (Test-Path -LiteralPath \$_ -PathType Leaf) }); if (\$missing.Count -gt 0) { Write-Error ('Missing required Windows script(s): ' + (\$missing -join ', ')); exit 42 }; \$required | ForEach-Object { Write-Output ('SCRIPT_OK=' + \$_) }; exit 0"
    log WINDOWS 'Checking every required Windows PowerShell interface before preparation.'
    qga_powershell 'script-preflight' "$ps_command" || return 1
    local observed
    observed="$(grep -c '^SCRIPT_OK=' <<<"$QGA_STDOUT" || true)"
    [[ "$observed" == 4 ]] || {
        log ERROR "Windows script preflight returned $observed SCRIPT_OK marker(s), expected 4."
        return 1
    }
}

run_windows_stage() {
    local operation="$1"
    local lower manifest_b64 ps_command
    lower="$(tr '[:upper:]' '[:lower:]' <<<"$operation")"
    manifest_b64="$(base64 -w0 "$MANIFEST_FILE")"
    ps_command="\$ErrorActionPreference='Stop'; try { & '$WINDOWS_PREP_SCRIPT' -Operation '$operation' -TargetsJsonBase64 '$manifest_b64' -FirmwareVersion '$FIRMWARE_VERSION'"
    if (( EXECUTE == 1 )); then ps_command+=" -Execute"; fi
    ps_command+="; if (\$LASTEXITCODE -and \$LASTEXITCODE -ne 0) { exit \$LASTEXITCODE }; exit 0 } catch { Write-Error \$_; exit 1 }"
    log WINDOWS "Invoking one $operation PowerShell batch for all $target_count manifest target(s)."
    qga_powershell "prep-$lower" "$ps_command" || return 1

    # PowerShell emits one stable machine-readable summary marker. Do not
    # trust a zero process exit alone because earlier QGA runs proved that a
    # missing script or a per-miner failure can otherwise be misclassified.
    local summary_line summary_json summary_mode summary_failures summary_targets
    summary_line="$(grep '^MM_PREP_RESULT_JSON=' <<<"$QGA_STDOUT" | tail -n1 || true)"
    [[ -n "$summary_line" ]] || {
        log ERROR "Windows stage $operation returned no MM_PREP_RESULT_JSON marker."
        return 1
    }
    summary_json="${summary_line#MM_PREP_RESULT_JSON=}"
    jq -e . >/dev/null 2>&1 <<<"$summary_json" || {
        log ERROR "Windows stage $operation returned invalid result JSON."
        return 1
    }
    summary_mode="$(jq -r '.mode // ""' <<<"$summary_json")"
    summary_failures="$(jq -r '.failure_count // -1' <<<"$summary_json")"
    summary_targets="$(jq -r '.target_count // -1' <<<"$summary_json")"
    [[ "$summary_targets" == "$target_count" ]] || {
        log ERROR "Windows stage $operation reported target_count=$summary_targets, expected $target_count."
        return 1
    }
    [[ "$summary_failures" == 0 ]] || {
        log ERROR "Windows stage $operation reported $summary_failures per-miner failure(s)."
        return 1
    }
    if (( EXECUTE == 1 )); then
        [[ "$summary_mode" == EXECUTE ]] || { log ERROR "Windows stage $operation unexpectedly reported mode=$summary_mode."; return 1; }
    else
        [[ "$summary_mode" == DRY_RUN ]] || { log ERROR "Windows stage $operation unexpectedly reported mode=$summary_mode."; return 1; }
    fi
    printf '%s\n' "$summary_json" >"$WINDOWS_DIR/prep-$lower.result.json"
}

ensure_windows_ready
windows_script_preflight || die 30 'WINDOWS_SCRIPT_PREFLIGHT_ERROR: one or more required PowerShell files are missing or unreadable.'
run_windows_stage Pools || die 40 'POOL_PREPARATION_ERROR: Windows batch pool stage failed.'
run_windows_stage VNish || die 41 'VNISH_PREPARATION_ERROR: Windows batch firmware stage failed.'

if (( EXECUTE == 0 )); then
    log DRY_RUN 'Windows pool and VNish batch previews completed. Sampling was not started because --execute was not supplied.'
    jq -n --arg schema_version '1.0' --arg run_id "$RUN_ID" --arg status 'DRY_RUN' --slurpfile targets "$MANIFEST_FILE" \
      '{schema_version:$schema_version,run_id:$run_id,status:$status,targets:$targets[0]}' >"$FINAL_REPORT_FILE"
    log COMPLETE "Dry-run report: $FINAL_REPORT_FILE"
    exit 0
fi

# Direct VNish endpoints are used only for brand and detailed chain evidence
# that ASIC.rs does not currently expose. They never replace ASIC.rs identity,
# fleet polling, or controls.
vnish_json() {
    local ip="$1"
    local endpoint="$2"
    local result
    result="$(curl --silent --show-error --fail --connect-timeout 5 --max-time 15 "http://$ip/api/v1/$endpoint" 2>/dev/null || true)"
    if jq -e . >/dev/null 2>&1 <<<"$result"; then printf '%s\n' "$result"; else printf 'null\n'; fi
}

# Produce a deterministic validation object. Every failure reason is generated
# from exact values, allowed status sets, or regular expressions.
validate_snapshot() {
    local ip="$1"
    local data="$2"
    local info="$3"
    local target="$4"
    jq -nc \
      --arg ip "$ip" \
      --arg requested_version "$FIRMWARE_VERSION" \
      --argjson data "$data" \
      --argjson info "$info" \
      --argjson target "$target" '
      def norm: ascii_downcase | gsub("[^a-z0-9]";"");
      def hval: if type=="number" then . elif type=="object" then (.value // 0) else 0 end;
      def critical_message:
        ((.severity // "") == "Error") and
        ((.message // "") | test("(?i)(hashboard|hash board|chain).*(missing|not found|fail|failed|dead|error|overheat|overheat|offline)|chip.*(overheat|init fail)|temperature.*critical"));
      ($data.expected_hashboards // 0) as $expected |
      ($data.hashboards // []) as $boards |
      ([range(0;($boards|length)) as $i | ($boards[$i].position // $i)] | any(. == 0)) as $zero_based |
      [range(0;($boards|length)) as $i |
        $boards[$i] |
        select((.active == false) or ((.active == null) and (((.hashrate // 0)|hval) <= 0))) |
        ((.position // $i) + (if $zero_based then 1 else 0 end))
      ] as $bad_hashboards |
      [
        (if (($data.device_info.model // "")|norm) != ($target.model|norm) then "MODEL_MISMATCH" else empty end),
        (if (($data.mac // "")|norm) != ($target.mac|norm) then "MAC_MISMATCH" else empty end),
        (if $info == null then "VNISH_INFO_UNAVAILABLE" else empty end),
        (if (($info.build_name // "")|ascii_downcase) != "megaminer" then "NOT_MEGAMINER_BUILD" else empty end),
        (if (($info.fw_name // "")|ascii_downcase) != "vnish" then "NOT_VNISH" else empty end),
        (if ($requested_version != "latest" and ($info.fw_version // "") != $requested_version then "FIRMWARE_VERSION_MISMATCH" else empty end),
        (if (($info.model // "")|norm) != ($target.model|norm) then "VNISH_MODEL_MISMATCH" else empty end),
        (if $expected <= 0 then "EXPECTED_BOARD_COUNT_UNKNOWN" else empty end),
        (if ($boards|length) != $expected then "HASHBOARD_COUNT_MISMATCH" else empty end),
        (if ($bad_hashboards|length) > 0 then "BAD_OR_INACTIVE_HASHBOARD:" + ($bad_hashboards|map("HB" + tostring)|join(",")) else empty end),
        (if ($data.is_mining // false) != true then "NOT_MINING" else empty end),
        (if (($data.hashrate // 0)|hval) <= 0 then "ZERO_HASHRATE" else empty end),
        (if ([($data.pools // [])[].pools[]? | select(.active == true and .alive == true)]|length) == 0 then "NO_ACTIVE_ALIVE_POOL" else empty end),
        ([$data.messages[]? | select(critical_message) | .message] | if length>0 then "CRITICAL_MINER_MESSAGE:" + join(" | ") else empty end)
      ] as $reasons |
      {
        schema_version:"1.0",
        timestamp_utc:(now|todateiso8601),
        ip:$ip,
        status:(if ($reasons|length)==0 then "PASS" else "FAIL" end),
        reasons:$reasons,
        observed:{
          model:($data.device_info.model // "UNKNOWN"),
          mac:($data.mac // "UNKNOWN"),
          firmware_family:($data.device_info.firmware // "UNKNOWN"),
          firmware_version:($data.firmware_version // $info.fw_version // "UNKNOWN"),
          build_name:($info.build_name // "UNKNOWN"),
          expected_hashboards:(if $expected>0 then $expected else "UNKNOWN" end),
          hashboards_seen:($boards|length),
          bad_hashboards:$bad_hashboards,
          is_mining:($data.is_mining // "UNKNOWN"),
          hashrate:($data.hashrate // "NOT_AVAILABLE")
        }
      }'
}

poll_fleet() {
    local ips="$1"
    local args attempt
    args="$(jq -nc --argjson ips "$ips" '{ips:$ips,per_miner_timeout_secs:40}')"
    for attempt in 1 2 3; do
        if mcp_call get_fleet_data "$args"; then return 0; fi
        log RETRY "ASIC.rs fleet poll failed on attempt $attempt/3."
        (( attempt < 3 )) && sleep 15
    done
    return 1
}

# Step 6 and 7: post-install verification and consecutive stabilization passes.
log STABILIZE "Beginning bounded stabilization. Need $STABILIZE_SUCCESSES consecutive PASS samples, ${STABILIZE_POLL_SECONDS}s apart, within ${STABILIZE_TIMEOUT_SECONDS}s."
for ip in $(jq -r '.[].ip' "$MANIFEST_FILE"); do
    STAB_STREAK["$ip"]=0
    STAB_STATUS["$ip"]='PENDING'
    STAB_REASON["$ip"]='NOT_YET_EVALUATED'
    TEST_STATUS["$ip"]='NOT_STARTED'
    TEST_REASON["$ip"]='NOT_STARTED'
    SAMPLE_FAIL_STREAK["$ip"]=0
    TEST_START_UPTIME["$ip"]=''
    TEST_LAST_UPTIME["$ip"]=''
done

stab_deadline=$((SECONDS + STABILIZE_TIMEOUT_SECONDS))
all_ips_json="$(jq '[.[].ip]' "$MANIFEST_FILE")"
while (( SECONDS < stab_deadline )); do
    if ! poll_fleet "$all_ips_json"; then
        for ip in $(jq -r '.[].ip' "$MANIFEST_FILE"); do
            [[ "${STAB_STATUS[$ip]}" == PENDING ]] || continue
            STAB_REASON["$ip"]='ASIC_RS_STABILIZATION_POLL_ERROR'
        done
        log ERROR 'ASIC.rs fleet polling failed after bounded retries during stabilization.'
        break
    fi
    fleet="$MCP_RESULT"
    pending=0
    for ip in $(jq -r '.[].ip' "$MANIFEST_FILE"); do
        [[ "${STAB_STATUS[$ip]}" == PENDING ]] || continue
        pending=$((pending + 1))
        target="$(jq -c --arg ip "$ip" '.[]|select(.ip==$ip)' "$MANIFEST_FILE")"
        data="$(jq -c --arg ip "$ip" '.results[$ip] // {error_type:"missing",message:"No ASIC.rs result"}' <<<"$fleet")"
        info="$(vnish_json "$ip" info)"
        validation="$(validate_snapshot "$ip" "$data" "$info" "$target")"
        printf '%s\n' "$validation" >>"$VALIDATION_FILE"
        status="$(jq -r '.status' <<<"$validation")"
        reason="$(jq -r '.reasons|join(";") // ""' <<<"$validation")"
        if [[ "$status" == PASS ]]; then
            STAB_STREAK["$ip"]=$((STAB_STREAK["$ip"] + 1))
            STAB_REASON["$ip"]='PASS'
            log STABILIZE "$ip PASS streak=${STAB_STREAK[$ip]}/$STABILIZE_SUCCESSES."
            if (( STAB_STREAK["$ip"] >= STABILIZE_SUCCESSES )); then
                STAB_STATUS["$ip"]='PASS'
                TEST_STATUS["$ip"]='RUNNING'
                TEST_REASON["$ip"]='PASS'
                log STABILIZE "$ip entered the test-ready set."
            fi
        else
            STAB_STREAK["$ip"]=0
            STAB_REASON["$ip"]="$reason"
            log STABILIZE "$ip FAIL: $reason"
        fi
    done
    (( pending == 0 )) && break
    sleep "$STABILIZE_POLL_SECONDS"
done

ready_ips=()
for ip in $(jq -r '.[].ip' "$MANIFEST_FILE"); do
    if [[ "${STAB_STATUS[$ip]}" == PASS ]]; then
        ready_ips+=("$ip")
    else
        STAB_STATUS["$ip"]='FAIL'
        STAB_REASON["$ip"]="STABILIZATION_TIMEOUT:${STAB_REASON[$ip]}"
        TEST_STATUS["$ip"]='FAIL'
        TEST_REASON["$ip"]="${STAB_REASON[$ip]}"
        log STABILIZE "$ip did not stabilize: ${STAB_REASON[$ip]}"
    fi
done
if ((${#ready_ips[@]} == 0)); then
    log FAIL 'No miner passed MegaMiner VNish, board-health, mining, and pool stabilization checks. A structured failure report will still be generated.'
fi

# Step 8: one uninterrupted, wall-clock bounded ASIC.rs sampling loop.
if ((${#ready_ips[@]} > 0)); then
    ready_ips_json="$(printf '%s\n' "${ready_ips[@]}" | jq -R . | jq -s .)"
else
    ready_ips_json='[]'
fi
test_seconds=$((TEST_MINUTES * 60))
test_start_epoch="$(date +%s)"
test_end_epoch=$((test_start_epoch + test_seconds))
if ((${#ready_ips[@]} > 0)); then
    log TEST "Data collection started for ${#ready_ips[@]} miner(s). Minimum wall-clock duration=${test_seconds}s; interval=${POLL_SECONDS}s."
fi

if ((${#ready_ips[@]} > 0)); then
while true; do
    sample_epoch="$(date +%s)"
    sample_utc="$(date -u +%Y-%m-%dT%H:%M:%SZ)"
    if ! poll_fleet "$ready_ips_json"; then
        for ip in "${ready_ips[@]}"; do
            [[ "${TEST_STATUS[$ip]}" == RUNNING ]] || continue
            TEST_STATUS["$ip"]='FAIL'
            TEST_REASON["$ip"]='ASIC_RS_DATA_COLLECTION_ERROR'
        done
        COLLECTION_ERROR=1
        log ERROR 'ASIC.rs fleet polling failed after bounded retries during the data period. Partial samples will be aggregated.'
        break
    fi
    fleet="$MCP_RESULT"
    active_count=0
    for ip in "${ready_ips[@]}"; do
        [[ "${TEST_STATUS[$ip]}" == RUNNING ]] || continue
        active_count=$((active_count + 1))
        target="$(jq -c --arg ip "$ip" '.[]|select(.ip==$ip)' "$MANIFEST_FILE")"
        data="$(jq -c --arg ip "$ip" '.results[$ip] // {error_type:"missing",message:"No ASIC.rs result"}' <<<"$fleet")"
        info="$(vnish_json "$ip" info)"
        summary="$(vnish_json "$ip" summary)"
        validation="$(validate_snapshot "$ip" "$data" "$info" "$target")"
        validation_status="$(jq -r '.status' <<<"$validation")"
        validation_reason="$(jq -r '.reasons|join(";")' <<<"$validation")"
        jq -nc \
          --arg schema_version '1.0' --arg ts "$sample_utc" --arg ip "$ip" \
          --argjson epoch "$sample_epoch" --argjson validation "$validation" \
          --argjson asic "$data" --argjson vnish_info "$info" --argjson vnish_summary "$summary" \
          '{schema_version:$schema_version,timestamp_utc:$ts,epoch:$epoch,ip:$ip,validation:$validation,asic:$asic,vnish_info:$vnish_info,vnish_summary:$vnish_summary}' \
          >>"$SAMPLES_FILE"

        hashrate="$(jq -r '.hashrate.value // .hashrate // "NOT_AVAILABLE"' <<<"$data")"
        wattage="$(jq -r '.wattage.value // .wattage // "NOT_AVAILABLE"' <<<"$data")"
        uptime="$(jq -r '.uptime.secs // .uptime // "NOT_AVAILABLE"' <<<"$data")"
        if [[ "$uptime" =~ ^[0-9]+$ ]]; then
            if [[ -z "${TEST_START_UPTIME[$ip]}" ]]; then
                TEST_START_UPTIME["$ip"]="$uptime"
            elif (( uptime < TEST_LAST_UPTIME[$ip] )); then
                TEST_STATUS["$ip"]='FAIL'
                TEST_REASON["$ip"]="MACHINE_UPTIME_RESET:${TEST_LAST_UPTIME[$ip]}_TO_${uptime}"
                log FAIL "$ip machine-reported uptime reset during the test."
            fi
            TEST_LAST_UPTIME["$ip"]="$uptime"
        fi
        boards="$(jq -r '(.hashboards // [])|length' <<<"$data")/$(jq -r '.expected_hashboards // "UNKNOWN"' <<<"$data")"
        log SAMPLE "$ip time=$sample_utc validation=$validation_status hashrate=$hashrate TH/s power=$wattage W boards=$boards uptime=$uptime."

        if [[ "$validation_status" == PASS ]]; then
            SAMPLE_FAIL_STREAK["$ip"]=0
        else
            SAMPLE_FAIL_STREAK["$ip"]=$((SAMPLE_FAIL_STREAK["$ip"] + 1))
            log WARNING "$ip validation failure streak=${SAMPLE_FAIL_STREAK[$ip]}: $validation_reason"
            if (( SAMPLE_FAIL_STREAK["$ip"] >= 2 )); then
                TEST_STATUS["$ip"]='FAIL'
                TEST_REASON["$ip"]="TWO_CONSECUTIVE_VALIDATION_FAILURES:$validation_reason"
                log FAIL "$ip removed from active sampling after two consecutive validation failures."
            fi
        fi
    done

    now="$(date +%s)"
    (( now >= test_end_epoch )) && break
    (( active_count > 0 )) || break
    remaining=$((test_end_epoch - now))
    sleep_for="$POLL_SECONDS"
    (( remaining < sleep_for )) && sleep_for="$remaining"
    log WAIT "Next ASIC.rs sample in ${sleep_for}s; ${remaining}s remain in the minimum data window."
    sleep "$sleep_for"
done
fi

test_finish_epoch="$(date +%s)"
actual_duration=$((test_finish_epoch - test_start_epoch))
for ip in "${ready_ips[@]}"; do
    if [[ "${TEST_STATUS[$ip]}" == RUNNING ]]; then
        start_uptime="${TEST_START_UPTIME[$ip]}"
        last_uptime="${TEST_LAST_UPTIME[$ip]}"
        if [[ -z "$start_uptime" || -z "$last_uptime" ]]; then
            TEST_STATUS["$ip"]='FAIL'
            TEST_REASON["$ip"]='MACHINE_UPTIME_NOT_AVAILABLE'
        else
            machine_runtime=$((last_uptime - start_uptime))
        fi
        if [[ "${TEST_STATUS[$ip]}" == RUNNING ]] && (( actual_duration >= test_seconds && machine_runtime >= test_seconds )); then
            TEST_STATUS["$ip"]='PASS'
            TEST_REASON["$ip"]='PASS'
        elif [[ "${TEST_STATUS[$ip]}" == RUNNING ]]; then
            TEST_STATUS["$ip"]='FAIL'
            TEST_REASON["$ip"]="MACHINE_RUNTIME_TOO_SHORT:${machine_runtime}s;WALL_CLOCK:${actual_duration}s"
        fi
    fi
done

# Step 9: aggregate stable SQLite/report inputs. Missing numeric evidence is a
# sentinel string, never a fabricated zero.
: >"$OUTPUT_DIR/final-report.ndjson"
for ip in $(jq -r '.[].ip' "$MANIFEST_FILE"); do
    target="$(jq -c --arg ip "$ip" '.[]|select(.ip==$ip)' "$MANIFEST_FILE")"
    records="$(jq -sc --arg ip "$ip" '[.[]|select(.ip==$ip)]' "$SAMPLES_FILE")"
    status="${TEST_STATUS[$ip]}"
    reason="${TEST_REASON[$ip]}"
    jq -nc \
      --arg schema_version '1.0' --arg run_id "$RUN_ID" --arg ip "$ip" \
      --arg status "$status" --arg reason "$reason" \
      --arg stabilization_status "${STAB_STATUS[$ip]}" --arg stabilization_reason "${STAB_REASON[$ip]}" \
      --argjson requested_duration_seconds "$test_seconds" --argjson actual_duration_seconds "$actual_duration" \
      --arg start_machine_uptime "${TEST_START_UPTIME[$ip]}" --arg last_machine_uptime "${TEST_LAST_UPTIME[$ip]}" \
      --argjson target "$target" --argjson records "$records" '
      def nums($path): [$records[] | getpath($path) | select(type=="number")];
      def metric($a): if ($a|length)==0 then "NOT_AVAILABLE" else {min:($a|min),max:($a|max),avg:($a|add/length),last:$a[-1]} end;
      def hvalues: [$records[] | (.asic.hashrate.value // .asic.hashrate) | select(type=="number")];
      def wattvalues: [$records[] | (.asic.wattage.value // .asic.wattage) | select(type=="number" and .>0)];
      def efficiencyvalues: [$records[] | (.asic.efficiency.value // .asic.efficiency) | select(type=="number" and .>0)];
      def uptimes: [$records[] | (.asic.uptime.secs // .asic.uptime) | select(type=="number")];
      ($records[-1] // {}) as $last |
      {
        schema_version:$schema_version,
        run_id:$run_id,
        ip:$ip,
        mac:$target.mac,
        model:$target.model,
        control_board:$target.control_board,
        status:(if $status=="PASS" then "PASS" elif $status=="FAIL" then "FAIL" else "ERROR" end),
        result_reason:(if $reason=="" then "UNKNOWN" else $reason end),
        stabilization_status:$stabilization_status,
        stabilization_reason:$stabilization_reason,
        firmware_family:($last.asic.device_info.firmware // "UNKNOWN"),
        firmware_brand:($last.vnish_info.build_name // "UNKNOWN"),
        firmware_version:($last.vnish_info.fw_version // $last.asic.firmware_version // "UNKNOWN"),
        test_start_utc:($records[0].timestamp_utc // "NOT_AVAILABLE"),
        test_end_utc:($records[-1].timestamp_utc // "NOT_AVAILABLE"),
        requested_duration_seconds:$requested_duration_seconds,
        actual_duration_seconds:$actual_duration_seconds,
        machine_runtime_seconds:(
          if ($start_machine_uptime|test("^[0-9]+$")) and ($last_machine_uptime|test("^[0-9]+$"))
          then (($last_machine_uptime|tonumber)-($start_machine_uptime|tonumber))
          else "NOT_AVAILABLE" end
        ),
        sample_count:($records|length),
        hashrate_ths:metric(hvalues),
        power_w:metric(wattvalues),
        efficiency_j_th:metric(efficiencyvalues),
        uptime_seconds:{start:(uptimes[0] // "NOT_AVAILABLE"),end:(uptimes[-1] // "NOT_AVAILABLE")},
        expected_hashboards:($last.asic.expected_hashboards // "UNKNOWN"),
        final_hashboards:($last.asic.hashboards // "NOT_AVAILABLE"),
        final_board_validation:($last.validation.observed // "NOT_AVAILABLE"),
        temperatures:($last.asic.temperatures // $last.vnish_summary.miner.chains // "NOT_AVAILABLE"),
        fans:($last.asic.fans // "NOT_AVAILABLE"),
        pools:($last.asic.pools // "NOT_AVAILABLE"),
        messages:($last.asic.messages // []),
        errors:([$records[].asic.messages[]? | select((.severity // "") == "Error")] | unique),
        warnings:([$records[].asic.messages[]? | select((.severity // "") == "Warning")] | unique),
        raw_samples_file:"samples.ndjson",
        sqlite_ready_fields:{
          date:($records[-1].timestamp_utc // "NOT_AVAILABLE"),
          unit:$target.model,
          ip:$ip,
          mac:$target.mac,
          firmware:($last.vnish_info.fw_version // $last.asic.firmware_version // "UNKNOWN"),
          control:$target.control_board,
          worker_suffix:$target.mac,
          runtime_minutes:($actual_duration_seconds/60|floor),
          runtime_display:(($actual_duration_seconds/60|floor|tostring) + " min"),
          runtime_mode:"show",
          status:(if $status=="PASS" then "PASS" else "FAIL" end),
          hashrate_current_ths:(hvalues[-1] // "NOT_AVAILABLE"),
          hashrate_target_ths:($last.asic.expected_hashrate.value // "NOT_AVAILABLE"),
          power_w:(wattvalues[-1] // "NOT_AVAILABLE"),
          efficiency_j_th:(efficiencyvalues[-1] // "NOT_AVAILABLE"),
          boards_summary:($last.validation.observed // "NOT_AVAILABLE"),
          board_hashes:($last.asic.hashboards // "NOT_AVAILABLE"),
          temps:($last.asic.temperatures // "NOT_AVAILABLE"),
          fans_rpm:($last.asic.fans // "NOT_AVAILABLE"),
          errors:([$records[].asic.messages[]? | select((.severity // "") == "Error")] | unique),
          fault_light:($last.asic.light_flashing // "UNKNOWN"),
          result:(if $reason=="" then "UNKNOWN" else $reason end)
        }
      }' >>"$OUTPUT_DIR/final-report.ndjson"
done
jq -s '.' "$OUTPUT_DIR/final-report.ndjson" >"$FINAL_REPORT_FILE"

# Render, index, read back, print, and verify each final report before pausing.
# A finalization failure does not skip the normal electricity-saving pause.
FINALIZATION_FILE="$OUTPUT_DIR/finalization-result.json"
finalizer_args=(
    --input "$FINAL_REPORT_FILE"
    --output "$FINALIZATION_FILE"
    --printer "$PRINTER"
)
(( PRINT_REPORTS == 0 )) && finalizer_args+=(--no-print)
log REPORT "Rendering, indexing, and $([[ $PRINT_REPORTS == 1 ]] && echo printing || echo saving) $target_count report(s)."
set +e
python3 "$REPORT_FINALIZER" "${finalizer_args[@]}" | tee "$OUTPUT_DIR/finalization.log"
FINALIZATION_EXIT=${PIPESTATUS[0]}
set -e
if (( FINALIZATION_EXIT != 0 )); then
    log ERROR "Report finalization returned exit $FINALIZATION_EXIT. Pause closeout will still run."
fi

# Normal miner-testing closeout pauses every prepared target unless explicitly
# overridden, then verifies non-mining state through ASIC.rs.
pause_failed=0
if (( LEAVE_RUNNING == 0 )); then
    log PAUSE 'Pausing all prepared targets after preserving the final mining samples.'
    while IFS= read -r ip; do
        pause_args="$(jq -nc --arg ip "$ip" '{ip:$ip,delay_secs:0}')"
        if ! mcp_call pause_mining "$pause_args"; then
            log ERROR "$ip pause command failed."
            pause_failed=1
        fi
    done < <(jq -r '.[].ip' "$MANIFEST_FILE")
    sleep 15
    poll_fleet "$all_ips_json" || pause_failed=1
    pause_fleet="$MCP_RESULT"
    tmp_report="$OUTPUT_DIR/final-report.with-pause.json"
    jq --argjson fleet "$pause_fleet" '
      map(. as $r | ($fleet.results[$r.ip] // {}) as $p |
        . + {post_test_state:{
          is_mining:($p.is_mining // "UNKNOWN"),
          hashrate:($p.hashrate // "NOT_AVAILABLE"),
          verified_paused:(($p.is_mining == false) or (($p.hashrate.value // $p.hashrate // 1) == 0))
        }})' "$FINAL_REPORT_FILE" >"$tmp_report"
    mv "$tmp_report" "$FINAL_REPORT_FILE"
    if jq -e 'any(.post_test_state.verified_paused != true)' "$FINAL_REPORT_FILE" >/dev/null; then
        pause_failed=1
    fi
else
    log PAUSE 'Skipped because --leave-running was supplied.'
    tmp_report="$OUTPUT_DIR/final-report.leave-running.json"
    jq 'map(. + {post_test_state:{is_mining:"NOT_CHECKED",hashrate:"NOT_CHECKED",verified_paused:false,reason:"LEAVE_RUNNING_REQUESTED"}})' "$FINAL_REPORT_FILE" >"$tmp_report"
    mv "$tmp_report" "$FINAL_REPORT_FILE"
fi

printf '\n===MEGAMINER_EASY_TEST_FINAL_REPORT_BEGIN===\n'
jq -c '.[]' "$FINAL_REPORT_FILE"
printf '===MEGAMINER_EASY_TEST_FINAL_REPORT_END===\n'
log COMPLETE "Structured report: $FINAL_REPORT_FILE"
log COMPLETE "Samples: $SAMPLES_FILE"
log COMPLETE "Human log: $HUMAN_LOG"

if (( pause_failed != 0 )); then
    die 61 'Test data was preserved, but one or more miners did not verify paused.'
fi
if (( FINALIZATION_EXIT != 0 )); then
    die 62 'Report rendering, SQLite readback, printing, or print verification failed. Review finalization-result.json.'
fi
if (( COLLECTION_ERROR != 0 )); then
    die 51 'ASIC.rs failed during the data-collection window. Partial structured evidence was preserved.'
fi
if jq -e 'any(.status != "PASS")' "$FINAL_REPORT_FILE" >/dev/null; then
    die 50 'One or more requested miners failed stabilization or testing. Review the structured final report.'
fi

FINAL_EXIT=0
exit 0
