#!/usr/bin/env bash

# Keep diagnostics outside command-output captures used by cleanup verification.
exec {cleanup_timing_fd}>&2

cleanup_step() {
  local operation=$1 resource=$2 started=$SECONDS command_status
  shift 2
  printf 'cleanup-start time=%(%Y-%m-%dT%H:%M:%S%z)T operation=%s resource=%s\n' \
    -1 "$operation" "$resource" >&"$cleanup_timing_fd" || :
  if "$@"; then command_status=0; else command_status=$?; fi
  printf 'cleanup-finish time=%(%Y-%m-%dT%H:%M:%S%z)T operation=%s resource=%s elapsed_seconds=%s exit_code=%s\n' \
    -1 "$operation" "$resource" "$((SECONDS - started))" "$command_status" >&"$cleanup_timing_fd" || :
  return "$command_status"
}
