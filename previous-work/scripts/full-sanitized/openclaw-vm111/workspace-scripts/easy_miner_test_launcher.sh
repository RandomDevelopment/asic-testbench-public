#!/usr/bin/env bash
set -u

EASY_TEST_SCRIPT="/home/user/.openclaw/workspace/scripts/easy_miner_test.sh"
DEFAULT_FIRMWARE="1.3.3"
DEFAULT_SESSION="00000000-0000-4000-8000-000000000000"

pause_before_close() {
    printf '\nPress Enter to close this window.'
    read -r _ || true
}

if [[ ! -x "$EASY_TEST_SCRIPT" ]]; then
    printf 'ERROR: Easy-test script is missing or not executable:\n%s\n' "$EASY_TEST_SCRIPT" >&2
    pause_before_close
    exit 1
fi

clear
printf '%s\n' 'MegaMiner Easy Miner Test'
printf '%s\n' '-------------------------'
printf '%s\n\n' 'This prepares the miner, runs the 30-minute test, prints the report, and pauses the miner.'

printf 'Miner IP address(es), separated by spaces: '
read -r target_line
read -r -a targets <<<"$target_line"
if (( ${#targets[@]} == 0 )); then
    printf '\nNo miner IP was entered. Nothing was changed.\n'
    pause_before_close
    exit 2
fi

args=()
for ip in "${targets[@]}"; do
    args+=(--target "$ip")
done

printf '\nSticker hashrate is optional. Leave it blank only when VNish can resolve it from the verified theory table.\n'
for ip in "${targets[@]}"; do
    printf 'Sticker TH/s for %s, for example 188 or 200 [blank to auto-resolve]: ' "$ip"
    read -r sticker_ths
    if [[ -n "$sticker_ths" ]]; then
        args+=(--sticker-ths "$ip=$sticker_ths")
    fi
done

printf '\nMegaMiner VNish version [%s]: ' "$DEFAULT_FIRMWARE"
read -r firmware_version
firmware_version="${firmware_version:-$DEFAULT_FIRMWARE}"

printf 'OpenClaw chat session [%s; type none for no chat updates]: ' "$DEFAULT_SESSION"
read -r notify_session
notify_session="${notify_session:-$DEFAULT_SESSION}"

printf 'Print the final report? [Y/n]: '
read -r print_answer

args+=(--firmware-version "$firmware_version" --execute)
if [[ "${notify_session,,}" != none ]]; then
    args+=(--notify-session "$notify_session")
fi
if [[ "${print_answer,,}" == n || "${print_answer,,}" == no ]]; then
    args+=(--no-print)
fi

printf '\nThe following verified workflow will run:\n'
printf '  %q' "$EASY_TEST_SCRIPT" "${args[@]}"
printf '\n\nIt can change pools and firmware, run for at least 30 minutes, print when enabled, and pause each miner afterward.\n'
printf 'Type RUN to begin: '
read -r confirmation
if [[ "$confirmation" != RUN ]]; then
    printf '\nCancelled. Nothing was changed.\n'
    pause_before_close
    exit 2
fi

printf '\nStarting easy miner test...\n\n'
"$EASY_TEST_SCRIPT" "${args[@]}"
exit_code=$?

printf '\nEasy miner test exited with code %d.\n' "$exit_code"
pause_before_close
exit "$exit_code"
