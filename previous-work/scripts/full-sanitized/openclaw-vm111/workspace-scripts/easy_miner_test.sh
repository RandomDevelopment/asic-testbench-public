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
LOCAL_WINDOWS_PREP_SCRIPT="$WORKSPACE/scripts/invoke_megaminer_test_preparation.ps1"
LOCAL_WINDOWS_POOL_SCRIPT="$WORKSPACE/scripts/set_megaminer_pools.ps1"
LOCAL_WINDOWS_S21_SCRIPT="$WORKSPACE/scripts/enforce_megaminer_vnish.ps1"
LOCAL_WINDOWS_HASHCORE_HELPER="$WORKSPACE/scripts/hashcore_vnish_install.ps1"
WINDOWS_PREP_SCRIPT='C:\Users\Windows11Games\Desktop\Invoke-MegaMiner-Test-Preparation.ps1'
WINDOWS_POOL_SCRIPT='C:\Users\Windows11Games\Desktop\Set-MegaMiner-Pools.ps1'
WINDOWS_S21_SCRIPT='C:\Users\Windows11Games\Desktop\Enforce-MegaMiner-VNish.ps1'
WINDOWS_HASHCORE_HELPER='C:\OpenClaw\Hashcore\hashcore_vnish_install.ps1'
WINDOWS_AUTOMATION_DIR='C:\Users\Windows11Games\Desktop\Miner-Test-Automation'
REPORT_FINALIZER="${REPORT_FINALIZER:-$WORKSPACE/scripts/finalize_easy_miner_reports.py}"
VNISH_STICKER_MAP="${VNISH_STICKER_MAP:-$WORKSPACE/scripts/map_vnish_s21_sticker_hashrate.py}"
STICKER_RATING_REGISTRY="${STICKER_RATING_REGISTRY:-$WORKSPACE/config/miner-sticker-ratings.json}"
SESSION_NOTIFY_HELPER="${SESSION_NOTIFY_HELPER:-$WORKSPACE/scripts/easy_miner_session_notify.py}"
VNISH_LOG_CAPTURE_HELPER="${VNISH_LOG_CAPTURE_HELPER:-$WORKSPACE/scripts/capture_vnish_miner_log.mjs}"
PRINTER="${PRINTER:-TEST_PRINTER}"
FIRMWARE_VERSION="latest"
TEST_MINUTES=30
POLL_SECONDS=180
STABILIZE_TIMEOUT_SECONDS=1200
STABILIZE_POLL_SECONDS=60
STABILIZE_SUCCESSES=2
VNISH_PRETEST_SETTINGS_TIMEOUT_SECONDS=180
RESUME_GATE_TIMEOUT_SECONDS=180
RESUME_GATE_POLL_SECONDS=15
VNISH_PASSWORD="<REDACTED_SECRET>"
EXECUTE=0
SKIP_PREPARATION=0
SETTINGS_ONLY=0
LEAVE_RUNNING=0
KEEP_WINDOWS_RUNNING=1
PRINT_REPORTS=1
NOTIFY_SESSION_INPUT=''
NOTIFY_SESSION_KEY=''
NOTIFICATION_FILE=''
TERMINAL_NOTIFICATION_SENT=0
EXPLICIT_TARGETS=()
declare -A STICKER_THS_BY_IP=()
EXCLUDED_CANAAN_MAC='<REDACTED_IDENTITY>'

RUN_ID="$(date -u +%Y%m%dT%H%M%SZ)-$$"
OUTPUT_DIR=""
MCP_STARTED=0
MCP_ID=1
MCP_RESULT=''
FINAL_EXIT=''
FINAL_MESSAGE=''
COLLECTION_ERROR=0
NOTIFY_PIDS=()

declare -A STAB_STREAK=()
declare -A STAB_STATUS=()
declare -A STAB_REASON=()
declare -A SAMPLE_FAIL_STREAK=()
declare -A TEST_STATUS=()
declare -A TEST_REASON=()
declare -A TEST_START_UPTIME=()
declare -A TEST_LAST_UPTIME=()
declare -A RESUME_TERMINAL_FAILURE=()

usage() {
    cat <<'USAGE'
Usage:
  easy_miner_test.sh [options]

Target selection:
  --target IP                 Test one IP. Repeat for multiple miners.
  --sticker-ths IP=THS        Sticker hashrate for one explicit target.
                              Repeat for multiple miners.
  --scan-cidr CIDR            Discovery subnet. Default: 192.0.2.220/22.

Preparation:
  --firmware-version VERSION  MegaMiner VNish version or latest. Default: latest.
  --execute                   Perform pool and firmware/settings changes.
                              Without this flag, Windows stages are dry-run and
                              sampling does not start.
  --skip-preparation          Recovery mode for an already prepared explicit
                              target. Skip Windows writes and proceed directly
                              to full ASIC.rs/VNish stabilization validation.
  --settings-only             Apply and verify only the VNish 1.3.3
                              ignore_broken_sensors setting, then pause and
                              verify every explicit target. Requires --execute.

Test timing:
  --test-minutes N            Data window, minimum 30. Default: 30.
  --poll-seconds N            ASIC.rs sample interval, 60-300. Default: 180.
  --stabilize-timeout N       Stabilization timeout seconds, 300-1800. Default: 1200.
  --stabilize-poll N          Stabilization poll seconds, 30-300. Default: 60.

Closeout and output:
  --leave-running             Do not pause miners after the test.
  --output-dir PATH           Explicit artifact directory.
  --notify-session ID|KEY     Inject test-start and terminal updates directly
                              into an existing OpenClaw chat session. A UUID
                              session ID or canonical session key is accepted.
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
    FINAL_MESSAGE="$*"
    log ERROR "$*"
    FINAL_EXIT="$code"
    exit "$code"
}

log() {
    local level="$1"
    shift
    printf '[%s] [%s] %s\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$level" "$*"
}

record_notification() {
    local kind="$1" status="$2" detail="$3"
    [[ -n "${NOTIFICATION_FILE:-}" ]] || return 0
    jq -nc \
      --arg timestamp_utc "$(date -u +%Y-%m-%dT%H:%M:%SZ)" \
      --arg kind "$kind" \
      --arg status "$status" \
      --arg session_key "${NOTIFY_SESSION_KEY:-}" \
      --arg detail "$detail" \
      '{timestamp_utc:$timestamp_utc,kind:$kind,status:$status,session_key:$session_key,detail:$detail}' \
      >>"$NOTIFICATION_FILE" 2>/dev/null || true
}

notify_session_sync() {
    local kind="$1" message="$2" attempts="${3:-1}"
    local output
    [[ -n "${NOTIFY_SESSION_KEY:-}" ]] || return 0
    if output="$(python3 "$SESSION_NOTIFY_HELPER" inject \
      --session-key "$NOTIFY_SESSION_KEY" \
      --message "$message" \
      --attempts "$attempts" 2>&1)"; then
        record_notification "$kind" delivered "$output"
        log NOTIFY "Injected $kind update into OpenClaw session $NOTIFY_SESSION_KEY."
        return 0
    fi
    record_notification "$kind" failed "$output"
    log WARNING "Could not inject $kind update into OpenClaw session: $output"
    return 1
}

notify_session_async() {
    local kind="$1" message="$2"
    [[ -n "${NOTIFY_SESSION_KEY:-}" ]] || return 0
    (notify_session_sync "$kind" "$message" 1 || true) &
    NOTIFY_PIDS+=("$!")
}

wait_for_async_notifications() {
    local pid
    for pid in "${NOTIFY_PIDS[@]:-}"; do
        [[ "$pid" =~ ^[0-9]+$ ]] || continue
        wait "$pid" 2>/dev/null || true
    done
    NOTIFY_PIDS=()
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
    if [[ -n "${NOTIFY_SESSION_KEY:-}" && "$TERMINAL_NOTIFICATION_SENT" == 0 ]]; then
        wait_for_async_notifications
        local terminal_message=''
        terminal_message="$(python3 "$SESSION_NOTIFY_HELPER" terminal \
          --output-dir "${OUTPUT_DIR:-$WORKSPACE}" \
          --exit-code "$recorded_exit" \
          --blocker "${FINAL_MESSAGE:-}" 2>/dev/null || true)"
        if [[ -n "$terminal_message" ]]; then
            notify_session_sync terminal "$terminal_message" 3 || true
        fi
        TERMINAL_NOTIFICATION_SENT=1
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
    FINAL_MESSAGE='Interrupted. Partial logs and samples are preserved in the run directory.'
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
        --sticker-ths)
            (($# >= 2)) || { usage >&2; exit 10; }
            sticker_spec="$2"
            sticker_ip="${sticker_spec%%=*}"
            sticker_ths="${sticker_spec#*=}"
            [[ "$sticker_spec" == *=* ]] || { printf 'Invalid --sticker-ths value: %s\n' "$sticker_spec" >&2; exit 10; }
            STICKER_THS_BY_IP["$sticker_ip"]="$sticker_ths"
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
        --skip-preparation)
            SKIP_PREPARATION=1
            shift
            ;;
        --settings-only)
            SETTINGS_ONLY=1
            SKIP_PREPARATION=1
            PRINT_REPORTS=0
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
        --notify-session)
            NOTIFY_SESSION_INPUT="${2:-}"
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
[[ -z "$NOTIFY_SESSION_INPUT" || "$NOTIFY_SESSION_INPUT" =~ ^agent:|^[0-9a-fA-F-]{36}$ ]] || {
    printf 'Invalid OpenClaw notification session id/key: %s\n' "$NOTIFY_SESSION_INPUT" >&2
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
for sticker_ip in "${!STICKER_THS_BY_IP[@]}"; do
    validate_ip "$sticker_ip" || { printf 'Invalid sticker target IP: %s\n' "$sticker_ip" >&2; exit 10; }
    sticker_ths="${STICKER_THS_BY_IP[$sticker_ip]}"
    is_uint "$sticker_ths" && (( sticker_ths >= 1 && sticker_ths <= 1000 )) || {
        printf 'Invalid sticker hashrate for %s: %s\n' "$sticker_ip" "$sticker_ths" >&2
        exit 10
    }
    sticker_target_found=0
    for ip in "${EXPLICIT_TARGETS[@]}"; do
        [[ "$ip" == "$sticker_ip" ]] && sticker_target_found=1
    done
    (( sticker_target_found == 1 )) || {
        printf '%s\n' "--sticker-ths $sticker_ip=$sticker_ths requires the same explicit --target." >&2
        exit 10
    }
done
if (( SKIP_PREPARATION == 1 )); then
    (( EXECUTE == 1 )) || { printf '%s\n' '--skip-preparation requires --execute.' >&2; exit 10; }
    ((${#EXPLICIT_TARGETS[@]} > 0)) || { printf '%s\n' '--skip-preparation requires at least one explicit --target.' >&2; exit 10; }
fi
if (( SETTINGS_ONLY == 1 )); then
    (( EXECUTE == 1 )) || { printf '%s\n' '--settings-only requires --execute.' >&2; exit 10; }
    ((${#EXPLICIT_TARGETS[@]} > 0)) || { printf '%s\n' '--settings-only requires at least one explicit --target.' >&2; exit 10; }
fi

OUTPUT_DIR="${OUTPUT_DIR:-$WORKSPACE/state/miner-tests/easy-test-$RUN_ID}"
mkdir -p "$OUTPUT_DIR"
HUMAN_LOG="$OUTPUT_DIR/easy-test.log"
MCP_STDERR="$OUTPUT_DIR/asic-rs-mcp.stderr.log"
SAMPLES_FILE="$OUTPUT_DIR/samples.ndjson"
VALIDATION_FILE="$OUTPUT_DIR/validation.ndjson"
VNISH_PRETEST_SETTINGS_FILE="$OUTPUT_DIR/vnish-pretest-settings.ndjson"
RESUME_GATE_FILE="$OUTPUT_DIR/resume-gates.ndjson"
TERMINAL_DIAGNOSTICS_FILE="$OUTPUT_DIR/terminal-diagnostics.ndjson"
NOTIFICATION_FILE="$OUTPUT_DIR/session-notifications.ndjson"
MANIFEST_FILE="$OUTPUT_DIR/targets.json"
FINAL_REPORT_FILE="$OUTPUT_DIR/final-report.json"
WINDOWS_DIR="$OUTPUT_DIR/windows"
mkdir -p "$WINDOWS_DIR"
touch "$SAMPLES_FILE" "$VALIDATION_FILE" "$VNISH_PRETEST_SETTINGS_FILE" "$MCP_STDERR"
touch "$NOTIFICATION_FILE" "$RESUME_GATE_FILE" "$TERMINAL_DIAGNOSTICS_FILE"
exec > >(tee -a "$HUMAN_LOG") 2>&1

log START "Run $RUN_ID. Mode=$([[ $EXECUTE == 1 ]] && echo EXECUTE || echo DRY_RUN); output=$OUTPUT_DIR."

for command in jq curl ssh sshpass timeout iconv base64 sed tr python3 node; do
    command -v "$command" >/dev/null 2>&1 || die 10 "Required command is missing: $command"
done
if [[ -n "$NOTIFY_SESSION_INPUT" ]]; then
    command -v openclaw >/dev/null 2>&1 || die 10 'OpenClaw CLI is required by --notify-session.'
    [[ -x "$SESSION_NOTIFY_HELPER" ]] || die 10 "Session notification helper is missing: $SESSION_NOTIFY_HELPER"
    NOTIFY_SESSION_KEY="$(python3 "$SESSION_NOTIFY_HELPER" resolve --session "$NOTIFY_SESSION_INPUT")" || \
      die 10 "OpenClaw notification session could not be resolved: $NOTIFY_SESSION_INPUT"
    log NOTIFY "Resolved notification target to $NOTIFY_SESSION_KEY."
fi
[[ -x "$ASIC_RS_MCP_BIN" ]] || die 10 "ASIC.rs MCP binary is missing: $ASIC_RS_MCP_BIN"
[[ -r "$ASIC_RS_MCP_CONFIG" ]] || die 10 "ASIC.rs MCP config is missing: $ASIC_RS_MCP_CONFIG"
[[ -f "$VNISH_STICKER_MAP" ]] || die 10 "VNish sticker-hashrate mapper is missing: $VNISH_STICKER_MAP"
[[ -f "$VNISH_LOG_CAPTURE_HELPER" ]] || die 10 "VNish miner-log capture helper is missing: $VNISH_LOG_CAPTURE_HELPER"
if (( SETTINGS_ONLY == 0 )); then
    [[ -f "$REPORT_FINALIZER" ]] || die 10 "Report finalizer is missing: $REPORT_FINALIZER"
fi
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

# Pool, firmware/default-reset, and VNish settings writes can leave a miner in
# its persisted paused state. Resume every exact manifest target before each
# mutable stage and again before stabilization. A gate passes only after the
# command is accepted and readback proves the same MAC reached either active
# mining or an explicit terminal startup failure. The latter is allowed to
# proceed so the normal failure-report path can preserve the hardware evidence.
vnish_resume_fallback() {
    local ip="$1"
    local stage="$2"
    local body token response_file http_status
    body="$(jq -nc --arg pw "$VNISH_PASSWORD" '{pw:$pw}')"
    token="$(curl --silent --show-error --fail --connect-timeout 5 --max-time 15 \
      --request POST --header 'Content-Type: application/json' --data-binary @- \
      "http://$ip/api/v1/unlock" <<<"$body" | jq -er '.token | select(type == "string" and length > 0)')" || return 1
    response_file="$OUTPUT_DIR/vnish-resume-${stage}-${ip//./_}.response"
    http_status="$(curl --silent --show-error --connect-timeout 5 --max-time 20 \
      --output "$response_file" --write-out '%{http_code}' --request POST \
      --header "Authorization: Bearer $token" \
      "http://$ip/api/v1/mining/start")" || return 1
    [[ "$http_status" =~ ^2[0-9][0-9]$ ]]
}

resume_targets_for_stage() {
    local stage="$1"
    local ip expected_mac source_firmware args command_result command_success
    local ips fleet_args fleet data actual_mac is_mining hashrate outcome messages
    local deadline all_resolved
    declare -A mcp_accepted=()
    declare -A fallback_attempted=()
    declare -A resume_skipped=()

    (( EXECUTE == 1 )) || return 0
    log RESUME "Resuming every exact target before stage=$stage."

    while IFS= read -r ip; do
        expected_mac="<REDACTED_IDENTITY>"$ip" '.[] | select(.ip == $ip) | .mac' "$MANIFEST_FILE")"
        source_firmware="$(jq -r --arg ip "$ip" '.[] | select(.ip == $ip) | .source_firmware' "$MANIFEST_FILE")"
        if [[ "$stage" == configuration && "$source_firmware" != vnish ]]; then
            mcp_accepted["$ip"]=true
            fallback_attempted["$ip"]=1
            resume_skipped["$ip"]=1
            jq -nc \
              --arg schema_version '1.0' \
              --arg timestamp_utc "$(date -u +%Y-%m-%dT%H:%M:%SZ)" \
              --arg stage "$stage" \
              --arg ip "$ip" \
              --arg expected_mac "$expected_mac" \
              --arg source_firmware "$source_firmware" \
              '{schema_version:$schema_version,timestamp_utc:$timestamp_utc,stage:$stage,event:"resume-not-applicable",ip:$ip,expected_mac:$expected_mac,source_firmware:$source_firmware,outcome:"install-vnish-first"}' \
              >>"$RESUME_GATE_FILE"
            log RESUME "$ip is running $source_firmware; skipping unsupported pre-configuration resume so MegaMiner VNish can be installed first."
            continue
        fi
        resume_skipped["$ip"]=0
        args="$(jq -nc --arg ip "$ip" '{ip:$ip,delay_secs:0}')"
        if mcp_call resume_mining "$args"; then
            command_result="$MCP_RESULT"
            command_success="$(jq -r '.success // false' <<<"$command_result")"
        else
            command_result='null'
            command_success=false
        fi
        jq -nc \
          --arg schema_version '1.0' \
          --arg timestamp_utc "$(date -u +%Y-%m-%dT%H:%M:%SZ)" \
          --arg stage "$stage" \
          --arg ip "$ip" \
          --arg expected_mac "$expected_mac" \
          --argjson command_success "$command_success" \
          --argjson command_result "$command_result" \
          '{schema_version:$schema_version,timestamp_utc:$timestamp_utc,stage:$stage,event:"resume-command",ip:$ip,expected_mac:$expected_mac,command_success:$command_success,command_result:$command_result}' \
          >>"$RESUME_GATE_FILE"
        mcp_accepted["$ip"]="$command_success"
        fallback_attempted["$ip"]=0
        if [[ "$command_success" != true ]]; then
            log WARNING "$ip ASIC.rs resume returned success=false before stage=$stage; readback will determine whether the command took effect before a narrow VNish fallback is attempted."
        fi
    done < <(jq -r '.[].ip' "$MANIFEST_FILE")

    ips="$(jq '[.[].ip]' "$MANIFEST_FILE")"
    fleet_args="$(jq -nc --argjson ips "$ips" '{ips:$ips,per_miner_timeout_secs:35}')"
    deadline=$((SECONDS + RESUME_GATE_TIMEOUT_SECONDS))
    while (( SECONDS < deadline )); do
        if ! mcp_call get_fleet_data "$fleet_args"; then
            sleep "$RESUME_GATE_POLL_SECONDS"
            continue
        fi
        fleet="$MCP_RESULT"
        all_resolved=1
        while IFS= read -r ip; do
            expected_mac="<REDACTED_IDENTITY>"$ip" '.[] | select(.ip == $ip) | .mac' "$MANIFEST_FILE")"
            data="$(jq -c --arg ip "$ip" '.results[$ip] // {}' <<<"$fleet")"
            actual_mac="<REDACTED_IDENTITY>"" | ascii_downcase | gsub("[^0-9a-f]";"")' <<<"$data")"
            is_mining="$(jq -r '.is_mining // false' <<<"$data")"
            hashrate="$(jq -r 'if (.hashrate|type)=="object" then (.hashrate.value // 0) elif (.hashrate|type)=="number" then .hashrate else 0 end' <<<"$data")"
            messages="$(jq -c '[.messages[]? | {severity:(.severity // ""),code:(.code // 0),message:(.message // "")}]' <<<"$data")"
            outcome=pending
            if [[ "$actual_mac" != "$expected_mac" ]]; then
                outcome=identity-mismatch
            elif [[ "${resume_skipped[$ip]:-0}" == 1 ]]; then
                outcome=install-vnish-first
            elif [[ "$is_mining" == true ]] && jq -e 'tonumber > 0' >/dev/null 2>&1 <<<"$hashrate"; then
                outcome=mining
            elif jq -e 'any(.messages[]?; ((.severity // "") == "Error") and ((.message // "") | test("(?i)miner state: failure|fan|hashboard|hash board|chain|chip|overheat|temperature.*critical")))' >/dev/null <<<"$data"; then
                outcome=terminal-startup-failure
                if [[ "$stage" == testing ]]; then
                    RESUME_TERMINAL_FAILURE["$ip"]=1
                fi
            else
                all_resolved=0
                if [[ "${mcp_accepted[$ip]}" != true && "${fallback_attempted[$ip]}" == 0 ]]; then
                    fallback_attempted["$ip"]=1
                    if vnish_resume_fallback "$ip" "$stage"; then
                        log RESUME "$ip received the narrow authenticated VNish mining/start fallback after ASIC.rs returned success=false and readback remained stopped."
                        jq -nc \
                          --arg schema_version '1.0' \
                          --arg timestamp_utc "$(date -u +%Y-%m-%dT%H:%M:%SZ)" \
                          --arg stage "$stage" \
                          --arg ip "$ip" \
                          '{schema_version:$schema_version,timestamp_utc:$timestamp_utc,stage:$stage,event:"vnish-resume-fallback",ip:$ip,success:true}' \
                          >>"$RESUME_GATE_FILE"
                    else
                        log WARNING "$ip narrow VNish mining/start fallback failed before stage=$stage; bounded state readback will continue."
                        jq -nc \
                          --arg schema_version '1.0' \
                          --arg timestamp_utc "$(date -u +%Y-%m-%dT%H:%M:%SZ)" \
                          --arg stage "$stage" \
                          --arg ip "$ip" \
                          '{schema_version:$schema_version,timestamp_utc:$timestamp_utc,stage:$stage,event:"vnish-resume-fallback",ip:$ip,success:false}' \
                          >>"$RESUME_GATE_FILE"
                    fi
                fi
            fi
            jq -nc \
              --arg schema_version '1.0' \
              --arg timestamp_utc "$(date -u +%Y-%m-%dT%H:%M:%SZ)" \
              --arg stage "$stage" \
              --arg ip "$ip" \
              --arg expected_mac "$expected_mac" \
              --arg actual_mac "$actual_mac" \
              --arg outcome "$outcome" \
              --argjson is_mining "$is_mining" \
              --argjson hashrate_ths "$hashrate" \
              --argjson messages "$messages" \
              '{schema_version:$schema_version,timestamp_utc:$timestamp_utc,stage:$stage,event:"resume-readback",ip:$ip,expected_mac:$expected_mac,actual_mac:$actual_mac,outcome:$outcome,is_mining:$is_mining,hashrate_ths:$hashrate_ths,messages:$messages}' \
              >>"$RESUME_GATE_FILE"
        done < <(jq -r '.[].ip' "$MANIFEST_FILE")

        if (( all_resolved == 1 )); then
            log VERIFIED "Resume gate passed before stage=$stage; every exact target is mining or exposed a terminal startup failure for reporting."
            return 0
        fi
        sleep "$RESUME_GATE_POLL_SECONDS"
    done

    log ERROR "Resume gate timed out before stage=$stage after ${RESUME_GATE_TIMEOUT_SECONDS}s. Proof: $RESUME_GATE_FILE"
    return 1
}

# Preserve the firmware's exact terminal startup evidence before the normal
# validation/report layer sees only a stopped miner at 0 TH/s. Prefer the
# structured VNish failure description. If VNish exposes no description, use
# its miner log to identify the failed chain and final chip-detection pass.
capture_terminal_diagnostic() {
    local ip="$1"
    local safe_ip summary_file log_file description failure_code error_text
    local failed_chain failed_chain_description chain_summary
    local result_reason boards_summary fans_text source
    local fault_line fault_chain attempt_line attempt_count chain_lines
    local chain_id line detected expected
    safe_ip="${ip//./_}"
    summary_file="$OUTPUT_DIR/terminal-summary-$safe_ip.json"
    log_file="$OUTPUT_DIR/terminal-miner-$safe_ip.log"
    description=''
    failure_code=''
    failed_chain=''
    failed_chain_description=''
    chain_summary=''
    error_text=''
    result_reason=''
    boards_summary='not available from firmware'
    fans_text='not available from firmware'
    source='vnish-summary'

    if curl --silent --show-error --fail --connect-timeout 5 --max-time 15 \
      "http://$ip/api/v1/summary" --output "$summary_file"; then
        description="$(jq -r '.miner.miner_status.description // empty' "$summary_file")"
        failure_code="$(jq -r '.miner.miner_status.failure_code // empty' "$summary_file")"
        failed_chain="$(jq -r '[.miner.chains[]? | select((.status.state // "") == "failure")][0].id // empty' "$summary_file")"
        failed_chain_description="$(jq -r '[.miner.chains[]? | select((.status.state // "") == "failure")][0].status.description // empty' "$summary_file")"
        chain_summary="$(jq -r '
          [.miner.chains[]? |
            "HB\(.id): \(.status.state // "unknown")" +
            (if (.status.description // "") == "" then "" else " (\(.status.description))" end)] |
          if length == 0 then "not available from firmware" else join("; ") end
        ' "$summary_file")"
        fans_text="$(jq -r '
          [.miner.cooling.fans[]? | "Fan \((.id // 0) + 1) \(.status // "unknown")"] |
          if length == 0 then "not available from firmware" else join("; ") end
        ' "$summary_file")"
    fi

    if [[ -n "$failed_chain_description" ]]; then
        error_text="HB$failed_chain / chain $failed_chain $failed_chain_description"
        if [[ -n "$failure_code" && -n "$description" ]]; then
            result_reason="$error_text (VNish failure code $failure_code: $description)"
        else
            result_reason="$error_text"
        fi
        boards_summary="$chain_summary"
    elif [[ -n "$description" && "$description" != 'Resume mining failed' ]]; then
        if [[ -n "$failure_code" ]]; then
            error_text="VNish failure code $failure_code: $description"
        else
            error_text="VNish startup failure: $description"
        fi
        result_reason="$error_text"
        if [[ "$description" =~ [Ff]an ]]; then
            boards_summary='Hashboards not evaluated because fan safety stopped startup'
        fi
    else
        source='vnish-miner-log'
        if node "$VNISH_LOG_CAPTURE_HELPER" "ws://$ip/api/v1/logs-ws/miner" 1500 >"$log_file"; then
            fault_line="$(grep -E 'ERROR: chain#[0-9]+ - failed to detect ASIC chips' "$log_file" | tail -n1 || true)"
            if [[ -n "$fault_line" ]]; then
                fault_chain="$(sed -nE 's/.*chain#([0-9]+) - failed to detect ASIC chips.*/\1/p' <<<"$fault_line")"
                attempt_line="$(grep -E "chain#$fault_chain - [0-9]+ of [0-9]+ chips detected, attempt [0-9]+" "$log_file" | tail -n1 || true)"
                attempt_count="$(sed -nE 's/.*attempt ([0-9]+).*/\1/p' <<<"$attempt_line")"
                [[ -n "$attempt_count" ]] || attempt_count='multiple'
                error_text="HB$fault_chain / chain $fault_chain failed to detect ASIC chips after $attempt_count attempts"
                result_reason="$error_text"
                chain_lines=''
                for chain_id in 1 2 3; do
                    line="$(grep -E "chain#$chain_id - ([0-9]+ chips detected|[0-9]+ of [0-9]+ chips detected, attempt [0-9]+)" "$log_file" | tail -n1 || true)"
                    if [[ -n "$line" ]]; then
                        detected="$(sed -nE 's/.*chain#[0-9]+ - ([0-9]+)( of ([0-9]+))? chips detected.*/\1/p' <<<"$line")"
                        expected="$(sed -nE 's/.*chain#[0-9]+ - [0-9]+ of ([0-9]+) chips detected.*/\1/p' <<<"$line")"
                        [[ -n "$expected" ]] || expected="$detected"
                        chain_lines+="${chain_lines:+; }HB$chain_id detected $detected/$expected chips"
                    fi
                done
                boards_summary="${chain_lines:-Hashboard chip counts not available from firmware log}"
                if [[ "$(grep -E 'INFO: fan#[1-4] - ok' "$log_file" | tail -n4 | wc -l | tr -d ' ')" == 4 ]]; then
                    fans_text='All 4 fans passed firmware startup check'
                fi
            fi
        fi
    fi

    [[ -n "$result_reason" ]] || result_reason='Terminal startup failure; exact firmware fault unavailable'
    [[ -n "$error_text" ]] || error_text="$result_reason"
    jq -nc \
      --arg schema_version '1.0' \
      --arg timestamp_utc "$(date -u +%Y-%m-%dT%H:%M:%SZ)" \
      --arg ip "$ip" \
      --arg source "$source" \
      --arg result_reason "$result_reason" \
      --arg errors "$error_text" \
      --arg boards_summary "$boards_summary" \
      --arg fans_text "$fans_text" \
      --arg summary_file "$(basename "$summary_file")" \
      --arg log_file "$(if [[ -s "$log_file" ]]; then basename "$log_file"; else printf 'NOT_AVAILABLE'; fi)" \
      '{schema_version:$schema_version,timestamp_utc:$timestamp_utc,ip:$ip,source:$source,result_reason:$result_reason,errors:$errors,boards_summary:$boards_summary,fans_text:$fans_text,summary_file:$summary_file,log_file:$log_file}' \
      >>"$TERMINAL_DIAGNOSTICS_FILE"
    log DIAGNOSTIC "$ip terminal evidence: $result_reason"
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
    serial_number="<REDACTED_IDENTITY>""' <<<"$data")"
    [[ -n "$serial_number" ]] || serial_number='<REDACTED_IDENTITY>'

    explicit_sticker_ths="${STICKER_THS_BY_IP[$ip]:-}"
    registered_sticker_ths=''
    if [[ -f "$STICKER_RATING_REGISTRY" ]]; then
        registered_sticker_ths="$(jq -r --arg mac "$mac" '.[$mac].sticker_ths // empty' "$STICKER_RATING_REGISTRY")" || die 20 "Could not read sticker rating registry: $STICKER_RATING_REGISTRY"
    fi
    theory_ths="$(jq -r 'if (.expected_hashrate.unit // "") == "TeraHash" and (.expected_hashrate.value | type) == "number" then .expected_hashrate.value else empty end' <<<"$data")"
    firmware_family="$(jq -r '.device_info.firmware // "" | ascii_downcase' <<<"$data")"
    sticker_resolution='null'
    mapped_sticker_ths=''
    if [[ "$model" == 's21' && "$firmware_family" == 'vnish' && -n "$theory_ths" ]] && jq -e 'tonumber > 0' >/dev/null 2>&1 <<<"$theory_ths"; then
        sticker_resolution="$(python3 "$VNISH_STICKER_MAP" --model "$model" --theory-ths "$theory_ths")" || die 20 "$ip VNish stock-hashrate mapping failed."
        mapped_sticker_ths="$(jq -r '.sticker_ths // empty' <<<"$sticker_resolution")"
    fi
    if [[ -n "$explicit_sticker_ths" ]]; then
        sticker_ths="$explicit_sticker_ths"
        sticker_source='operator-sticker-override'
    elif [[ -n "$registered_sticker_ths" ]]; then
        sticker_ths="$registered_sticker_ths"
        sticker_source='verified-mac-registry'
        sticker_resolution="$(jq -nc --arg registry "$STICKER_RATING_REGISTRY" --arg mac "$mac" --argjson sticker_ths "$registered_sticker_ths" '{matched:true,source:"verified-mac-registry",registry:$registry,mac:$mac,sticker_ths:$sticker_ths}')"
    elif [[ -n "$mapped_sticker_ths" ]]; then
        sticker_ths="$mapped_sticker_ths"
        sticker_source='vnish-stock-theory-map'
    else
        sticker_ths=''
        sticker_source='not-available'
    fi
    jq -nc --arg ip "$ip" --arg mac "$mac" --arg model "$model" --arg board "$board" --arg serial_number "$serial_number" --arg source_firmware "$firmware_family" --arg sticker_ths "$sticker_ths" --arg sticker_source "$sticker_source" --arg theory_ths "$theory_ths" --argjson sticker_resolution "$sticker_resolution" \
      '{ip:$ip,mac:$mac,serial_number:$serial_number,model:$model,control_board:$board,source_firmware:$source_firmware,vnish_stock_theory_ths:(if $theory_ths=="" then null else ($theory_ths|tonumber) end),sticker_hashrate_ths:(if $sticker_ths=="" then null else ($sticker_ths|tonumber) end),sticker_hashrate_source:$sticker_source,sticker_hashrate_resolution:$sticker_resolution,identity_source:"asic-rs-get_fleet_data"}' >>"$manifest_lines"
    log VERIFIED "$ip model=$model board=$board theory_ths=${theory_ths:-NA} sticker_ths=${sticker_ths:-NA} sticker_source=$sticker_source MAC=$mac serial=$serial_number accepted into the write manifest."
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
          qm guest exec "$WINDOWS_VMID" --timeout 0 -- powershell.exe -NoLogo -NoProfile -NonInteractive -ExecutionPolicy Bypass -EncodedCommand "$encoded" 2>&1)"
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

windows_sync_script() {
    local local_script="$1" windows_script="$2" stage="$3" label="$4"
    local payload_b64 expected_sha remote_b64 ps_command observed_sha chunk index offset
    [[ -f "$local_script" ]] || {
        log ERROR "Canonical Windows script is missing: $local_script"
        return 1
    }

    expected_sha="$(sha256sum "$local_script" | awk '{print $1}')"
    ps_command="\$ErrorActionPreference='Stop'; if (Test-Path -LiteralPath '$windows_script' -PathType Leaf) { \$hash=(Get-FileHash -LiteralPath '$windows_script' -Algorithm SHA256).Hash.ToLowerInvariant(); Write-Output ('SCRIPT_SHA256=' + \$hash) } else { Write-Output 'SCRIPT_SHA256=missing' }; exit 0"
    qga_powershell "check-$stage-hash" "$ps_command" || return 1
    observed_sha="$(grep '^SCRIPT_SHA256=' <<<"$QGA_STDOUT" | tail -n1 | cut -d= -f2 | tr '[:upper:]' '[:lower:]' | tr -d '\r\n')"
    if [[ "$observed_sha" == "$expected_sha" ]]; then
        log WINDOWS "$label is already deployed with verified SHA256 $expected_sha."
        return 0
    fi

    payload_b64="$(base64 -w0 "$local_script")"
    remote_b64="$WINDOWS_AUTOMATION_DIR\\$stage-$RUN_ID.b64"

    log WINDOWS "Synchronizing $label to Windows in bounded QGA chunks and verifying its hash."
    ps_command="\$ErrorActionPreference='Stop'; New-Item -ItemType Directory -Path '$WINDOWS_AUTOMATION_DIR' -Force | Out-Null; [IO.File]::WriteAllText('$remote_b64','',[Text.Encoding]::ASCII); exit 0"
    qga_powershell "sync-$stage-init" "$ps_command" || return 1

    index=0
    for ((offset=0; offset<${#payload_b64}; offset+=3000)); do
        chunk="${payload_b64:offset:3000}"
        ps_command="\$ErrorActionPreference='Stop'; \$stream=[IO.File]::Open('$remote_b64',[IO.FileMode]::OpenOrCreate,[IO.FileAccess]::Write,[IO.FileShare]::None); try { \$stream.Position=$offset; \$bytes=[Text.Encoding]::ASCII.GetBytes('$chunk'); \$stream.Write(\$bytes,0,\$bytes.Length); exit 0 } finally { \$stream.Dispose() }"
        qga_powershell "sync-$stage-chunk-$index" "$ps_command" || return 1
        index=$((index + 1))
    done

    ps_command="\$ErrorActionPreference='Stop'; try { \$encoded=[IO.File]::ReadAllText('$remote_b64',[Text.Encoding]::ASCII); \$bytes=[Convert]::FromBase64String(\$encoded); [IO.File]::WriteAllBytes('$windows_script',\$bytes); \$hash=(Get-FileHash -LiteralPath '$windows_script' -Algorithm SHA256).Hash.ToLowerInvariant(); Write-Output ('SCRIPT_SHA256=' + \$hash); exit 0 } finally { Remove-Item -LiteralPath '$remote_b64' -Force -ErrorAction SilentlyContinue }"
    qga_powershell "sync-$stage-finalize" "$ps_command" || return 1
    observed_sha="$(grep '^SCRIPT_SHA256=' <<<"$QGA_STDOUT" | tail -n1 | cut -d= -f2 | tr '[:upper:]' '[:lower:]' | tr -d '\r\n')"
    [[ "$observed_sha" == "$expected_sha" ]] || {
        log ERROR "$label hash mismatch: expected=$expected_sha observed=${observed_sha:-missing}."
        return 1
    }
}

windows_sync_scripts() {
    windows_sync_script "$LOCAL_WINDOWS_PREP_SCRIPT" "$WINDOWS_PREP_SCRIPT" 'prep-wrapper' 'Canonical multi-miner preparation wrapper' || return 1
    windows_sync_script "$LOCAL_WINDOWS_POOL_SCRIPT" "$WINDOWS_POOL_SCRIPT" 'pool-setter' 'Canonical MegaMiner pool setter' || return 1
    windows_sync_script "$LOCAL_WINDOWS_S21_SCRIPT" "$WINDOWS_S21_SCRIPT" 's21-enforcer' 'Canonical S21 MegaMiner VNish orchestrator' || return 1
    windows_sync_script "$LOCAL_WINDOWS_HASHCORE_HELPER" "$WINDOWS_HASHCORE_HELPER" 'hashcore-helper' 'Canonical Hashcore install helper' || return 1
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
    if [[ -z "$summary_line" ]]; then
        # QGA occasionally reports exited=1/exitcode=0 but omits out-data even
        # though the PowerShell batch completed and wrote its authoritative
        # result file. Read back the newest stage result in a second, small
        # guest-exec call instead of rerunning an already completed write.
        local fallback_command
        log RETRY "Windows stage $operation returned no stdout marker; reading back its persisted result JSON."
        fallback_command="\$latest=Get-ChildItem -LiteralPath '$WINDOWS_AUTOMATION_DIR' -Filter 'prep-$lower-*.json' | Sort-Object LastWriteTime -Descending | Select-Object -First 1; if (\$null -eq \$latest) { Write-Error 'No persisted stage result exists.'; exit 44 }; \$json=(Get-Content -LiteralPath \$latest.FullName -Raw | ConvertFrom-Json | ConvertTo-Json -Depth 8 -Compress); Write-Output ('MM_PREP_RESULT_JSON=' + \$json); exit 0"
        qga_powershell "prep-$lower-result-readback" "$fallback_command" || return 1
        summary_line="$(grep '^MM_PREP_RESULT_JSON=' <<<"$QGA_STDOUT" | tail -n1 || true)"
    fi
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

# Stock Bitmain may reboot asynchronously after a pool save. A successful
# Pools batch therefore does not prove that the web/API services will still be
# available when the VNish orchestrator starts. Require every exact manifest
# identity to be readable twice, 15 seconds apart, before beginning firmware
# preparation. The consecutive checks catch the delayed-reboot window observed
# on S21 stock firmware while keeping the wait bounded.
wait_targets_stable_after_pools() {
    local ips args data ip expected_mac actual_mac firmware
    local deadline consecutive=0

    (( EXECUTE == 1 )) || return 0
    ips="$(jq '[.[].ip]' "$MANIFEST_FILE")"
    args="$(jq -nc --argjson ips "$ips" '{ips:$ips,per_miner_timeout_secs:20}')"
    deadline=$((SECONDS + 300))
    log WINDOWS 'Waiting for all exact targets to remain ASIC.rs-readable across two post-pool checks before VNish preparation.'

    while (( SECONDS < deadline )); do
        if mcp_call get_fleet_data "$args"; then
            data="$MCP_RESULT"
            local all_ready=1
            while IFS= read -r ip; do
                expected_mac="<REDACTED_IDENTITY>"$ip" '.[] | select(.ip == $ip) | .mac' "$MANIFEST_FILE")"
                actual_mac="<REDACTED_IDENTITY>"$ip" '.results[$ip].mac // "" | ascii_downcase | gsub("[^0-9a-f]";"")' <<<"$data")"
                firmware="$(jq -r --arg ip "$ip" '.results[$ip].device_info.firmware // ""' <<<"$data")"
                if [[ "$actual_mac" != "$expected_mac" || -z "$firmware" ]]; then
                    all_ready=0
                    break
                fi
            done < <(jq -r '.[].ip' "$MANIFEST_FILE")

            if (( all_ready == 1 )); then
                consecutive=$((consecutive + 1))
                log WINDOWS "Post-pool readiness check $consecutive/2 passed for all exact target identities."
                if (( consecutive >= 2 )); then
                    log VERIFIED 'All exact targets remained readable after the pool-write reboot window.'
                    return 0
                fi
            else
                consecutive=0
            fi
        else
            consecutive=0
        fi
        sleep 15
    done

    log ERROR 'One or more exact targets did not remain readable after the pool-write reboot window.'
    return 1
}

# The Windows VNish stage can finish its writes and pool readback while VNish
# is still completing an asynchronous service restart. Do not hand the target
# directly to the Linux settings gate. Require the exact expected VNish brand,
# version, and model to be readable twice before any settings write or sticker
# theory lookup is attempted.
wait_targets_vnish_api_ready() {
    local deadline consecutive=0 all_ready ip target_model target_model_norm
    local info fw_name build_name version actual_model actual_model_norm

    (( EXECUTE == 1 )) || return 0
    deadline=$((SECONDS + 300))
    log WINDOWS 'Waiting for every target VNish API to remain ready across two checks before Linux settings and sticker-theory readback.'

    while (( SECONDS < deadline )); do
        all_ready=1
        while IFS= read -r ip; do
            target_model="$(jq -r --arg ip "$ip" '.[] | select(.ip == $ip) | .model' "$MANIFEST_FILE")"
            target_model_norm="$(normalize_model "$target_model")"
            info="$(curl --silent --show-error --fail --connect-timeout 5 --max-time 15 "http://$ip/api/v1/info" 2>/dev/null || true)"
            if ! jq -e . >/dev/null 2>&1 <<<"$info"; then
                all_ready=0
                break
            fi
            fw_name="$(jq -r '.fw_name // "" | ascii_downcase' <<<"$info")"
            build_name="$(jq -r '.build_name // "" | ascii_downcase' <<<"$info")"
            version="$(jq -r '.fw_version // ""' <<<"$info")"
            actual_model="$(jq -r '.model // ""' <<<"$info")"
            actual_model_norm="$(normalize_model "$actual_model")"
            if [[ "$fw_name" != vnish || "$build_name" != megaminer || "$version" != "$FIRMWARE_VERSION" || "$actual_model_norm" != "$target_model_norm" ]]; then
                all_ready=0
                break
            fi
        done < <(jq -r '.[].ip' "$MANIFEST_FILE")

        if (( all_ready == 1 )); then
            consecutive=$((consecutive + 1))
            log WINDOWS "Post-VNish API readiness check $consecutive/2 passed for all targets."
            if (( consecutive >= 2 )); then
                log VERIFIED 'All target VNish APIs remained ready for Linux settings and sticker-theory readback.'
                return 0
            fi
        else
            consecutive=0
        fi
        sleep 10
    done

    log ERROR 'One or more target VNish APIs did not become stably readable after firmware preparation.'
    return 1
}

# Old or third-party firmware can expose a tuned/current theoretical hashrate
# that does not match the verified VNish stock-theory table. After the
# MegaMiner VNish stage, retry only unresolved S21 sticker ratings from the
# freshly installed firmware. Explicit operator sticker values remain
# authoritative and already-resolved targets are never changed.
refresh_unresolved_sticker_hashrates() {
    local unresolved_count refresh_ips refresh_args refresh_data updated_file
    local ip expected_mac actual_mac model theory_ths resolution sticker_ths

    unresolved_count="$(jq '[.[] | select(.model == "s21" and .sticker_hashrate_ths == null)] | length' "$MANIFEST_FILE")"
    (( unresolved_count > 0 )) || return 0

    refresh_ips="$(jq '[.[] | select(.model == "s21" and .sticker_hashrate_ths == null) | .ip]' "$MANIFEST_FILE")"
    refresh_args="$(jq -nc --argjson ips "$refresh_ips" '{ips:$ips,per_miner_timeout_secs:35}')"
    mcp_call get_fleet_data "$refresh_args" || {
        log WARNING "Post-VNish sticker-hashrate refresh could not read ASIC.rs fleet data; unresolved ratings remain unavailable."
        return 0
    }
    refresh_data="$MCP_RESULT"
    updated_file="$OUTPUT_DIR/targets-sticker-refresh.json"
    cp "$MANIFEST_FILE" "$updated_file"

    while IFS= read -r ip; do
        expected_mac="<REDACTED_IDENTITY>"$ip" '.[] | select(.ip == $ip) | .mac' "$updated_file")"
        actual_mac="<REDACTED_IDENTITY>"$ip" '.results[$ip].mac // "" | ascii_downcase | gsub("[^0-9a-f]";"")' <<<"$refresh_data")"
        [[ "$actual_mac" == "$expected_mac" ]] || {
            log WARNING "$ip post-VNish sticker refresh refused because ASIC.rs MAC=$actual_mac did not match manifest MAC=$expected_mac."
            continue
        }
        model="$(jq -r --arg ip "$ip" '.results[$ip].device_info.model // ""' <<<"$refresh_data")"
        theory_ths="$(jq -r --arg ip "$ip" 'if (.results[$ip].expected_hashrate.unit // "") == "TeraHash" and (.results[$ip].expected_hashrate.value | type) == "number" then .results[$ip].expected_hashrate.value else empty end' <<<"$refresh_data")"
        [[ -n "$theory_ths" ]] || continue
        resolution="$(python3 "$VNISH_STICKER_MAP" --model "$model" --theory-ths "$theory_ths")" || continue
        sticker_ths="$(jq -r '.sticker_ths // empty' <<<"$resolution")"
        [[ -n "$sticker_ths" ]] || {
            log WARNING "$ip post-VNish theory_ths=$theory_ths remains outside the verified sticker map."
            continue
        }
        jq --arg ip "$ip" --argjson theory "$theory_ths" --argjson sticker "$sticker_ths" --argjson resolution "$resolution" \
          'map(if .ip == $ip then .vnish_stock_theory_ths=$theory | .sticker_hashrate_ths=$sticker | .sticker_hashrate_source="post-vnish-stock-theory-map" | .sticker_hashrate_resolution=$resolution else . end)' \
          "$updated_file" >"$updated_file.next"
        mv "$updated_file.next" "$updated_file"
        log VERIFIED "$ip post-VNish theory_ths=$theory_ths mapped to sticker_ths=$sticker_ths."
    done < <(jq -r '.[]' <<<"$refresh_ips")

    mv "$updated_file" "$MANIFEST_FILE"
}

if (( SKIP_PREPARATION == 0 )); then
    ensure_windows_ready
    windows_sync_scripts || die 30 'WINDOWS_SCRIPT_SYNC_ERROR: one or more canonical miner preparation scripts were not deployed and verified.'
    windows_script_preflight || die 30 'WINDOWS_SCRIPT_PREFLIGHT_ERROR: one or more required PowerShell files are missing or unreadable.'
    resume_targets_for_stage configuration || die 40 'PRE_CONFIGURATION_RESUME_ERROR: one or more targets did not leave paused state.'
    run_windows_stage VNish || die 41 'VNISH_PREPARATION_ERROR: Windows batch firmware stage failed.'
    wait_targets_vnish_api_ready || die 42 'POST_VNISH_READINESS_ERROR: VNish API did not stabilize before Linux settings.'
    wait_targets_stable_after_pools || die 41 'POST_POOL_READINESS_ERROR: target availability did not stabilize after the VNish orchestrator applied final pools.'
    (( EXECUTE == 0 )) || refresh_unresolved_sticker_hashrates
else
    log RECOVERY 'Skipping Windows preparation by explicit request. Full firmware, model, MAC, board, mining, pool, and message validation remains mandatory before sampling.'
    # Recovery is used after an interrupted Windows/QGA handoff when the exact
    # targets already finished installing MegaMiner VNish. Re-read the VNish
    # stock theory here too so unresolved S21 sticker ratings are not carried
    # into settings, testing, or printed reports as unavailable.
    refresh_unresolved_sticker_hashrates
fi

if (( EXECUTE == 0 )); then
    log DRY_RUN 'Windows pool and VNish batch previews completed. Sampling was not started because --execute was not supplied.'
    jq -n --arg schema_version '1.0' --arg run_id "$RUN_ID" --arg status 'DRY_RUN' --slurpfile targets "$MANIFEST_FILE" \
      '{schema_version:$schema_version,run_id:$run_id,status:$status,targets:$targets[0]}' >"$FINAL_REPORT_FILE"
    log COMPLETE "Dry-run report: $FINAL_REPORT_FILE"
    exit 0
fi

# Read-only VNish endpoints supply brand and detailed chain evidence that
# ASIC.rs does not currently expose. They never replace ASIC.rs identity,
# fleet polling, or generic miner controls. The separately labeled Linux
# settings gate below uses the VNish API only for the requested 1.3.3 setting.
vnish_json() {
    local ip="$1"
    local endpoint="$2"
    local result
    result="$(curl --silent --show-error --fail --connect-timeout 5 --max-time 15 "http://$ip/api/v1/$endpoint" 2>/dev/null || true)"
    if jq -e . >/dev/null 2>&1 <<<"$result"; then printf '%s\n' "$result"; else printf 'null\n'; fi
}

# VNish 1.3.3 exposes the Mining > Advanced > Danger zone setting
# "Ignore non-functional temperature sensors" as miner.misc.ignore_broken_sensors.
# Apply it directly from Linux with the authenticated VNish HTTP API. This step
# deliberately does not call Hashcore or Windows. Preserve every other misc
# setting, apply the requested restart only when the value changed, and require
# exact readback before stabilization or the timed test can begin.
vnish_unlock_token() {
    local ip="$1"
    local body response
    body="$(jq -nc --arg pw "$VNISH_PASSWORD" '{pw:$pw}')"
    response="$(curl --silent --show-error --fail --connect-timeout 5 --max-time 15 \
      --request POST --header 'Content-Type: application/json' --data-binary @- \
      "http://$ip/api/v1/unlock" <<<"$body")" || return 1
    jq -er '.token | select(type == "string" and length > 0)' <<<"$response"
}

vnish_authenticated_request() {
    local ip="$1"
    local method="$2"
    local endpoint="$3"
    local token="<REDACTED_SECRET>"
    local body="${5:-}"
    local args=(
      --silent --show-error --fail
      --connect-timeout 5 --max-time 20
      --request "$method"
      --header "Authorization: Bearer $token"
    )
    if [[ -n "$body" ]]; then
        args+=(--header 'Content-Type: application/json' --data-binary @-)
        curl "${args[@]}" "http://$ip/api/v1/$endpoint" <<<"$body"
    else
        curl "${args[@]}" "http://$ip/api/v1/$endpoint"
    fi
}

record_vnish_pretest_setting() {
    local ip="$1"
    local model="$2"
    local version="$3"
    local prior="$4"
    local result="$5"
    local apply_action="$6"
    jq -nc \
      --arg schema_version '1.0' \
      --arg timestamp_utc "$(date -u +%Y-%m-%dT%H:%M:%SZ)" \
      --arg ip "$ip" \
      --arg model "$model" \
      --arg firmware_version "$version" \
      --argjson prior_value "$prior" \
      --arg result "$result" \
      --arg apply_action "$apply_action" \
      '{schema_version:$schema_version,timestamp_utc:$timestamp_utc,ip:$ip,model:$model,firmware_version:$firmware_version,setting:"ignore_broken_sensors",prior_value:$prior_value,verified_value:true,result:$result,apply_action:$apply_action,transport:"linux-bash-vnish-api"}' \
      >>"$VNISH_PRETEST_SETTINGS_FILE"
}

configure_vnish_pretest_setting() {
    local target="$1"
    local ip target_model target_model_norm info actual_model actual_model_norm version fw_name build_name
    local token settings misc prior_value original_other payload write_response restart_required reboot_required apply_action
    local deadline readback after_other

    ip="$(jq -r '.ip' <<<"$target")"
    target_model="$(jq -r '.model' <<<"$target")"
    target_model_norm="$(normalize_model "$target_model")"
    case "$target_model_norm" in
        s21*|s19*) ;;
        *)
            log SETTINGS "$ip model=$target_model is outside the VNish 1.3.3 S21/S19 setting scope; skipping."
            return 0
            ;;
    esac

    info="$(vnish_json "$ip" info)"
    [[ "$info" != null ]] || {
        log ERROR "$ip VNish info endpoint was unavailable before the Linux settings step."
        return 1
    }
    version="$(jq -r '.fw_version // ""' <<<"$info")"
    fw_name="$(jq -r '.fw_name // "" | ascii_downcase' <<<"$info")"
    build_name="$(jq -r '.build_name // "" | ascii_downcase' <<<"$info")"
    actual_model="$(jq -r '.model // ""' <<<"$info")"
    actual_model_norm="$(normalize_model "$actual_model")"

    [[ "$fw_name" == vnish ]] || {
        log ERROR "$ip did not identify as VNish before the Linux settings step."
        return 1
    }
    [[ "$build_name" == megaminer ]] || {
        log ERROR "$ip is not a MegaMiner-branded VNish build; refusing the settings write."
        return 1
    }
    [[ "$actual_model_norm" == "$target_model_norm" ]] || {
        log ERROR "$ip VNish model=$actual_model does not match manifest model=$target_model."
        return 1
    }
    if [[ "$version" != 1.3.3 ]]; then
        if [[ "$FIRMWARE_VERSION" == 1.3.3 ]]; then
            log ERROR "$ip expected VNish 1.3.3 but reported version=${version:-UNKNOWN}."
            return 1
        fi
        log SETTINGS "$ip MegaMiner VNish version=${version:-UNKNOWN} is outside the 1.3.3 setting rule; skipping."
        return 0
    fi

    token="<REDACTED_SECRET>"$ip")" || {
        log ERROR "$ip VNish authentication failed before the Linux settings step."
        return 1
    }
    settings="$(vnish_authenticated_request "$ip" GET settings "$token")" || {
        log ERROR "$ip VNish settings read failed before the Linux settings step."
        return 1
    }
    jq -e '.miner.misc | type == "object" and has("ignore_broken_sensors")' >/dev/null <<<"$settings" || {
        log ERROR "$ip VNish 1.3.3 settings did not expose miner.misc.ignore_broken_sensors."
        return 1
    }
    misc="$(jq -c '.miner.misc' <<<"$settings")"
    prior_value="$(jq -r '.ignore_broken_sensors' <<<"$misc")"
    if [[ "$prior_value" == true ]]; then
        record_vnish_pretest_setting "$ip" "$actual_model" "$version" "$prior_value" ALREADY_ENABLED none
        log SETTINGS "$ip verified ignore_broken_sensors=true; no restart needed."
        return 0
    fi
    [[ "$prior_value" == false ]] || {
        log ERROR "$ip ignore_broken_sensors readback was not boolean: $prior_value"
        return 1
    }

    original_other="$(jq -cS 'del(.ignore_broken_sensors)' <<<"$misc")"
    payload="$(jq -nc --argjson misc "$misc" '{miner:{misc:($misc + {ignore_broken_sensors:true})}}')"
    write_response="$(vnish_authenticated_request "$ip" POST settings "$token" "$payload")" || {
        log ERROR "$ip refused the VNish ignore_broken_sensors settings write."
        return 1
    }
    jq -e 'type == "object"' >/dev/null <<<"$write_response" || {
        log ERROR "$ip returned malformed JSON after the VNish settings write."
        return 1
    }
    restart_required="$(jq -r '.restart_required // false' <<<"$write_response")"
    reboot_required="$(jq -r '.reboot_required // false' <<<"$write_response")"
    apply_action=none
    if [[ "$reboot_required" == true ]]; then
        vnish_authenticated_request "$ip" POST system/reboot "$token" >/dev/null || {
            log ERROR "$ip saved the setting but refused the required system reboot."
            return 1
        }
        apply_action=system-reboot
    elif [[ "$restart_required" == true ]]; then
        vnish_authenticated_request "$ip" POST mining/restart "$token" >/dev/null || {
            log ERROR "$ip saved the setting but refused the required mining restart."
            return 1
        }
        apply_action=mining-restart
    fi

    deadline=$((SECONDS + VNISH_PRETEST_SETTINGS_TIMEOUT_SECONDS))
    while (( SECONDS < deadline )); do
        sleep 5
        token="<REDACTED_SECRET>"$ip" 2>/dev/null)" || continue
        readback="$(vnish_authenticated_request "$ip" GET settings "$token" 2>/dev/null)" || continue
        jq -e '.miner.misc.ignore_broken_sensors == true' >/dev/null <<<"$readback" || continue
        after_other="$(jq -cS '.miner.misc | del(.ignore_broken_sensors)' <<<"$readback")"
        [[ "$after_other" == "$original_other" ]] || {
            log ERROR "$ip changed unrelated miner.misc values during the VNish settings write."
            return 1
        }
        record_vnish_pretest_setting "$ip" "$actual_model" "$version" "$prior_value" ENABLED "$apply_action"
        log SETTINGS "$ip enabled and verified ignore_broken_sensors=true via Linux VNish API; apply_action=$apply_action."
        return 0
    done

    log ERROR "$ip did not verify ignore_broken_sensors=true within ${VNISH_PRETEST_SETTINGS_TIMEOUT_SECONDS}s."
    return 1
}

resume_targets_for_stage settings || die 42 'PRE_SETTINGS_RESUME_ERROR: one or more targets did not leave paused state.'
log SETTINGS 'Applying the VNish 1.3.3 S21/S19 temperature-sensor setting from Linux before stabilization and timed testing; Hashcore is not used.'
settings_failures=0
while IFS= read -r target; do
    if ! configure_vnish_pretest_setting "$target"; then
        settings_failures=$((settings_failures + 1))
    fi
done < <(jq -c '.[]' "$MANIFEST_FILE")
(( settings_failures == 0 )) || die 42 "VNISH_PRETEST_SETTINGS_ERROR: $settings_failures target(s) failed the Linux settings gate."

if (( SETTINGS_ONLY == 1 )); then
    log SETTINGS 'Settings-only write/readback passed. Pausing every target and verifying through ASIC.rs.'
    settings_pause_failures=0
    while IFS= read -r ip; do
        pause_args="$(jq -nc --arg ip "$ip" '{ip:$ip,delay_secs:0}')"
        if ! mcp_call pause_mining "$pause_args"; then
            log ERROR "$ip pause command failed after the settings-only run."
            settings_pause_failures=$((settings_pause_failures + 1))
        fi
    done < <(jq -r '.[].ip' "$MANIFEST_FILE")
    sleep 15
    settings_ips_json="$(jq '[.[].ip]' "$MANIFEST_FILE")"
    settings_fleet_args="$(jq -nc --argjson ips "$settings_ips_json" '{ips:$ips,per_miner_timeout_secs:35}')"
    mcp_call get_fleet_data "$settings_fleet_args" || die 61 'ASIC.rs settings-only pause readback failed.'
    settings_post_fleet="$MCP_RESULT"
    jq -s --argjson fleet "$settings_post_fleet" '
      map(. as $s | ($fleet.results[$s.ip] // {}) as $p |
        $s + {post_test_state:{
          is_mining:(if ($p|has("is_mining")) then $p.is_mining else "UNKNOWN" end),
          hashrate:($p.hashrate // "NOT_AVAILABLE"),
          verified_paused:(
            ($p.is_mining == false) and
            ((if ($p.hashrate|type)=="object" then ($p.hashrate.value // 1) elif ($p.hashrate|type)=="number" then $p.hashrate else 1 end) == 0)
          )
        }})' "$VNISH_PRETEST_SETTINGS_FILE" >"$FINAL_REPORT_FILE"
    printf '\n===MEGAMINER_VNISH_SETTINGS_RESULT_BEGIN===\n'
    jq -c '.[]' "$FINAL_REPORT_FILE"
    printf '===MEGAMINER_VNISH_SETTINGS_RESULT_END===\n'
    log COMPLETE "Settings-only proof: $VNISH_PRETEST_SETTINGS_FILE"
    log COMPLETE "Settings-only result: $FINAL_REPORT_FILE"
    if (( settings_pause_failures != 0 )) || jq -e 'any(.post_test_state.verified_paused != true)' "$FINAL_REPORT_FILE" >/dev/null; then
        die 61 'The setting verified, but one or more targets did not verify paused at 0 TH/s.'
    fi
    FINAL_EXIT=0
    exit 0
fi

resume_targets_for_stage testing || die 50 'PRE_TEST_RESUME_ERROR: one or more targets did not leave paused state.'

for ip in $(jq -r '.[].ip' "$MANIFEST_FILE"); do
    if [[ "${RESUME_TERMINAL_FAILURE[$ip]:-0}" == 1 ]]; then
        capture_terminal_diagnostic "$ip"
    fi
done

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
      ([$boards[] | select(.active == true)] | length) as $active_hashboards |
      [range(0;($boards|length)) as $i |
        $boards[$i] |
        select(
          (($data.is_mining // false) == true or $active_hashboards > 0) and
          ((.active == false) or ((.active == null) and (((.hashrate // 0)|hval) <= 0)))
        ) |
        ((.position // $i) + (if $zero_based then 1 else 0 end))
      ] as $bad_hashboards |
      [
        (if (($data.device_info.model // "")|norm) != ($target.model|norm) then "MODEL_MISMATCH" else empty end),
        (if (($data.mac // "")|norm) != ($target.mac|norm) then "MAC_MISMATCH" else empty end),
        (if $info == null then "VNISH_INFO_UNAVAILABLE" else empty end),
        (if (($info.build_name // "")|ascii_downcase) != "megaminer" then "NOT_MEGAMINER_BUILD" else empty end),
        (if (($info.fw_name // "")|ascii_downcase) != "vnish" then "NOT_VNISH" else empty end),
        (if ($requested_version != "latest" and ($info.fw_version // "") != $requested_version) then "FIRMWARE_VERSION_MISMATCH" else empty end),
        (if (($info.model // "")|norm) != ($target.model|norm) then "VNISH_MODEL_MISMATCH" else empty end),
        (if $expected <= 0 then "EXPECTED_BOARD_COUNT_UNKNOWN" else empty end),
        (if ($boards|length) != $expected then "HASHBOARD_COUNT_MISMATCH" else empty end),
        (if ($bad_hashboards|length) > 0 then "BAD_OR_INACTIVE_HASHBOARD:" + ($bad_hashboards|map("HB" + tostring)|join(",")) else empty end),
        (if ($data.is_mining == true) and ($boards|length) == $expected and $expected > 0 and $active_hashboards == 0 then "ALL_HASHBOARDS_STOPPED" else empty end),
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
            if [[ "${RESUME_TERMINAL_FAILURE[$ip]:-0}" == 1 ]]; then
                STAB_STATUS["$ip"]='FAIL'
                STAB_REASON["$ip"]="TERMINAL_STARTUP_FAILURE:$reason"
                TEST_STATUS["$ip"]='FAIL'
                TEST_REASON["$ip"]="${STAB_REASON[$ip]}"
                log STABILIZE "$ip terminal startup failure after the verified testing resume: $reason"
            else
                log STABILIZE "$ip FAIL: $reason"
            fi
        fi
    done
    pending=0
    for ip in $(jq -r '.[].ip' "$MANIFEST_FILE"); do
        [[ "${STAB_STATUS[$ip]}" == PENDING ]] && pending=$((pending + 1))
    done
    (( pending == 0 )) && break
    sleep "$STABILIZE_POLL_SECONDS"
done

ready_ips=()
for ip in $(jq -r '.[].ip' "$MANIFEST_FILE"); do
    if [[ "${STAB_STATUS[$ip]}" == PASS ]]; then
        ready_ips+=("$ip")
    elif [[ "${STAB_STATUS[$ip]}" == PENDING ]]; then
        STAB_STATUS["$ip"]='FAIL'
        STAB_REASON["$ip"]="STABILIZATION_TIMEOUT:${STAB_REASON[$ip]}"
        TEST_STATUS["$ip"]='FAIL'
        TEST_REASON["$ip"]="${STAB_REASON[$ip]}"
        log STABILIZE "$ip did not stabilize: ${STAB_REASON[$ip]}"
    else
        log STABILIZE "$ip stopped stabilization after a terminal startup failure: ${STAB_REASON[$ip]}"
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
    notify_targets="$(jq -r '[.[] | select(.ip as $ip | $ready[] == $ip) | (if (.sticker_hashrate_ths|type)=="number" then (.ip + " " + (.model|ascii_upcase) + " " + (.sticker_hashrate_ths|tostring) + "T") else (.ip + " " + (.model|ascii_upcase)) end)] | join(", ")' \
      --argjson ready "$ready_ips_json" "$MANIFEST_FILE")"
    expected_finish_utc="$(date -u -d "@$test_end_epoch" +%Y-%m-%dT%H:%M:%SZ)"
    notify_session_async test-start "Easy miner test started the ${TEST_MINUTES}-minute collection window for $notify_targets. Earliest finish: $expected_finish_utc. Final reporting, SQLite readback, printing, and pause verification will run automatically."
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

        hashrate="$(jq -r 'if .hashrate == null then "NOT_AVAILABLE" elif (.hashrate|type)=="object" then (.hashrate.value // "NOT_AVAILABLE") else .hashrate end' <<<"$data")"
        wattage="$(jq -r 'if .wattage == null then "NOT_AVAILABLE" elif (.wattage|type)=="object" then (.wattage.value // "NOT_AVAILABLE") else .wattage end' <<<"$data")"
        uptime="$(jq -r 'if .uptime == null then "NOT_AVAILABLE" elif (.uptime|type)=="object" then (.uptime.secs // "NOT_AVAILABLE") else .uptime end' <<<"$data")"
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
    safe_ip="${ip//./_}"
    records_file="$OUTPUT_DIR/.final-records-$safe_ip.json"
    validation_records_file="$OUTPUT_DIR/.final-validations-$safe_ip.json"
    jq -sc --arg ip "$ip" '[.[]|select(.ip==$ip)]' "$SAMPLES_FILE" >"$records_file"
    jq -sc --arg ip "$ip" '[.[]|select(.ip==$ip)]' "$VALIDATION_FILE" >"$validation_records_file"
    status="${TEST_STATUS[$ip]}"
    reason="${TEST_REASON[$ip]}"
    jq -nc \
      --arg schema_version '1.0' --arg run_id "$RUN_ID" --arg ip "$ip" \
      --arg status "$status" --arg reason "$reason" \
      --arg stabilization_status "${STAB_STATUS[$ip]}" --arg stabilization_reason "${STAB_REASON[$ip]}" \
      --argjson requested_duration_seconds "$test_seconds" --argjson actual_duration_seconds "$actual_duration" \
      --arg start_machine_uptime "${TEST_START_UPTIME[$ip]}" --arg last_machine_uptime "${TEST_LAST_UPTIME[$ip]}" \
      --argjson target "$target" --slurpfile records_input "$records_file" --slurpfile validations_input "$validation_records_file" --slurpfile diagnostics_input "$TERMINAL_DIAGNOSTICS_FILE" '
      ($records_input[0] // []) as $records |
      ($validations_input[0] // []) as $validations |
      ([$diagnostics_input[] | select(.ip == $ip)] | last // null) as $terminal_diagnostic |
      def nums($path): [$records[] | getpath($path) | select(type=="number")];
      def metric($a): if ($a|length)==0 then "NOT_AVAILABLE" else {min:($a|min),max:($a|max),avg:($a|add/length),last:$a[-1]} end;
      def number_value:
        if . == null then empty
        elif type=="number" then .
        elif type=="object" then (.value // empty)
        else empty end;
      def uptime_value:
        if . == null then empty
        elif type=="number" then .
        elif type=="object" then (.secs // empty)
        else empty end;
      def hvalues: [$records[] | .asic.hashrate | number_value | select(type=="number")];
      def wattvalues: [$records[] | .asic.wattage | number_value | select(type=="number" and .>0)];
      def efficiencyvalues: [$records[] | .asic.efficiency | number_value | select(type=="number" and .>0)];
      def uptimes: [$records[] | .asic.uptime | uptime_value | select(type=="number")];
      ($records[-1] // {}) as $last |
      ($validations[-1] // {}) as $last_validation |
      {
        schema_version:$schema_version,
        run_id:$run_id,
        ip:$ip,
        mac:$target.mac,
        serial_number:$target.serial_number,
        model:$target.model,
        sticker_hashrate_ths:($target.sticker_hashrate_ths // "NOT_AVAILABLE"),
        control_board:$target.control_board,
        status:(if $status=="PASS" then "PASS" elif $status=="FAIL" then "FAIL" else "ERROR" end),
        result_reason:(if $reason=="" then "UNKNOWN" else $reason end),
        terminal_diagnostic:$terminal_diagnostic,
        stabilization_status:$stabilization_status,
        stabilization_reason:$stabilization_reason,
        firmware_family:($last.asic.device_info.firmware // $last_validation.observed.firmware_family // "UNKNOWN"),
        firmware_brand:($last.vnish_info.build_name // $last_validation.observed.build_name // "UNKNOWN"),
        firmware_version:($last.vnish_info.fw_version // $last.asic.firmware_version // $last_validation.observed.firmware_version // "UNKNOWN"),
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
        expected_hashboards:($last.asic.expected_hashboards // $last_validation.observed.expected_hashboards // "UNKNOWN"),
        final_hashboards:($last.asic.hashboards // "NOT_AVAILABLE"),
        final_board_validation:($last.validation.observed // $last_validation.observed // "NOT_AVAILABLE"),
        temperatures:($last.asic.temperatures // $last.vnish_summary.miner.chains // "NOT_AVAILABLE"),
        fans:($last.asic.fans // "NOT_AVAILABLE"),
        pools:($last.asic.pools // "NOT_AVAILABLE"),
        messages:($last.asic.messages // []),
        errors:([$records[].asic.messages[]? | select((.severity // "") == "Error")] | unique),
        warnings:([$records[].asic.messages[]? | select((.severity // "") == "Warning")] | unique),
        raw_samples_file:"samples.ndjson",
        sqlite_ready_fields:{
          date:($records[-1].timestamp_utc // "NOT_AVAILABLE"),
          unit:(if ($target.sticker_hashrate_ths|type)=="number" then ("Bitmain Antminer " + ($target.model|ascii_upcase) + " " + ($target.sticker_hashrate_ths|tostring) + "T") else ("Bitmain Antminer " + ($target.model|ascii_upcase)) end),
          ip:$ip,
          mac:$target.mac,
          serial_number:$target.serial_number,
          firmware:($last.vnish_info.fw_version // $last.asic.firmware_version // $last_validation.observed.firmware_version // "UNKNOWN"),
          control:$target.control_board,
          worker_suffix:$target.mac,
          runtime_minutes:($actual_duration_seconds/60|floor),
          runtime_display:(($actual_duration_seconds/60|floor|tostring) + " min"),
          runtime_mode:"show",
          status:(if $status=="PASS" then "PASS" else "FAIL" end),
          hashrate_current_ths:(hvalues[-1] // "NOT_AVAILABLE"),
          hashrate_target_ths:($target.sticker_hashrate_ths // (if ($last.asic.expected_hashrate|type)=="object" then ($last.asic.expected_hashrate.value // "NOT_AVAILABLE") elif ($last.asic.expected_hashrate|type)=="number" then $last.asic.expected_hashrate else "NOT_AVAILABLE" end)),
          power_w:(wattvalues[-1] // "NOT_AVAILABLE"),
          efficiency_j_th:(efficiencyvalues[-1] // "NOT_AVAILABLE"),
          boards_summary:($last.validation.observed // $last_validation.observed // "NOT_AVAILABLE"),
          board_hashes:($last.asic.hashboards // "NOT_AVAILABLE"),
          temps:($last.asic.temperatures // "NOT_AVAILABLE"),
          fans_rpm:($last.asic.fans // "NOT_AVAILABLE"),
          errors:([$records[].asic.messages[]? | select((.severity // "") == "Error")] | unique),
          fault_light:($last.asic.light_flashing // "UNKNOWN"),
          result:(if $reason=="" then "UNKNOWN" else $reason end)
        }
      }' >>"$OUTPUT_DIR/final-report.ndjson"
    rm -f -- "$records_file" "$validation_records_file"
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
          verified_paused:(
            ($p.is_mining == false) or
            ((if ($p.hashrate|type)=="object" then ($p.hashrate.value // 1) elif ($p.hashrate|type)=="number" then $p.hashrate else 1 end) == 0)
          )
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
