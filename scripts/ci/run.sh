#!/usr/bin/env bash
set -Eeuo pipefail

usage() {
  echo "usage: $0 <fast|full|repository-contract> [--shard INDEX/TOTAL]" >&2
  exit 64
}

task="${1:-}"
shift || true

case "$task" in
  fast|full)
    [[ $# -eq 0 ]] || usage
    exec "$0" repository-contract --shard 1/1
    ;;
  repository-contract) ;;
  *) usage ;;
esac

if [[ "${1:-}" != "--shard" || ! "${2:-}" =~ ^([1-9][0-9]*)/([1-9][0-9]*)$ || -n "${3:-}" ]]; then
  usage
fi
shard_index="${BASH_REMATCH[1]}"
shard_total="${BASH_REMATCH[2]}"
if (( shard_index > shard_total )); then
  echo "shard index cannot exceed shard total" >&2
  exit 64
fi

# This planning-stage plan declares one repository-contract shard. The
# regression test keeps this adapter synchronized with plan.json without
# requiring a project runtime on the runner host.
expected_shards=1
if (( shard_total != expected_shards )); then
  echo "shard total ($shard_total) does not match plan ($expected_shards)" >&2
  exit 64
fi

repository="${GITHUB_REPOSITORY:-local/asic-testbench}"
repo_component="$(printf '%s' "${repository#*/}" | tr '[:upper:]' '[:lower:]' | tr -cs 'a-z0-9_-' '-' | cut -c1-12)"
task_component="$(printf '%s' "$task" | tr '[:upper:]' '[:lower:]' | tr -cs 'a-z0-9_-' '-' | cut -c1-12)"
shard_component="${shard_index}of${shard_total}"
raw_name="ci-${repo_component}-${GITHUB_RUN_ID:-local}-${GITHUB_RUN_ATTEMPT:-1}-${task_component}-${shard_component}"
COMPOSE_PROJECT_NAME="$(printf '%s' "$raw_name" | tr '[:upper:]' '[:lower:]' | tr -cs 'a-z0-9_-' '-' | cut -c1-63)"
export COMPOSE_PROJECT_NAME

compose=(docker compose -f compose.ci.yaml)
cleanup() {
  local status=$?
  trap - EXIT INT TERM
  "${compose[@]}" down --remove-orphans --volumes || true
  exit "$status"
}
trap cleanup EXIT INT TERM

printf 'Running repository-contract shard %s/%s in project %s\n' "$shard_index" "$shard_total" "$COMPOSE_PROJECT_NAME"
"${compose[@]}" build --pull test
"${compose[@]}" run --rm test
