#!/usr/bin/env bash
set -Eeuo pipefail

# ci-fleet shard runner for repository-contract task
# Supports: fast, full, and direct: repository-contract --shard INDEX/TOTAL

usage() {
  echo "usage: $0 <fast|full|repository-contract> [--shard INDEX/TOTAL]" >&2
  exit 64
}

task="${1:-}"
shift || true

if [[ -z "$task" ]]; then
  usage
fi

# Parse mode
mode=""
shard_index=1
shard_total=1

if [[ "$task" == "fast" || "$task" == "full" ]]; then
  mode="$task"
  # For fast/full, we run the single repository-contract task
  if [[ "${1:-}" == "--shard" ]]; then
    shift
    if [[ ! "${1:-}" =~ ^([1-9][0-9]*)/([1-9][0-9]*)$ || -n "${2:-}" ]]; then
      usage
    fi
    shard_index="${BASH_REMATCH[1]}"
    shard_total="${BASH_REMATCH[2]}"
  fi
elif [[ "$task" == "repository-contract" ]]; then
  mode="direct"
  if [[ "${1:-}" != "--shard" || ! "${2:-}" =~ ^([1-9][0-9]*)/([1-9][0-9]*)$ || -n "${3:-}" ]]; then
    usage
  fi
  shard_index="${BASH_REMATCH[1]}"
  shard_total="${BASH_REMATCH[2]}"
  shift 2
else
  usage
fi

if (( shard_index > shard_total )); then
  echo "shard index cannot exceed shard total" >&2
  exit 64
fi

# Validate shard totals against plan.json
plan_file="scripts/ci/plan.json"
if [[ ! -f "$plan_file" ]]; then
  echo "plan.json not found" >&2
  exit 1
fi

# Extract expected shards for repository-contract task
expected_shards=$(python3 -c "
import json, sys
plan = json.load(open('$plan_file'))
for task in plan.get('tasks', []):
    if task['id'] == 'repository-contract':
        print(task['shards'])
        sys.exit(0)
sys.exit(1)
") || {
  echo "repository-contract task not found in plan.json" >&2
  exit 1
}

if (( shard_total != expected_shards )); then
  echo "shard total ($shard_total) does not match plan ($expected_shards)" >&2
  exit 1
fi

# Derive unique Compose project name from repo/run/attempt/task/shard
# Use GITHUB_REPOSITORY, GITHUB_RUN_ID, GITHUB_RUN_ATTEMPT if available, else fallback
repo="${GITHUB_REPOSITORY:-asic-testbench}"
run_id="${GITHUB_RUN_ID:-local}"
run_attempt="${GITHUB_RUN_ATTEMPT:-1}"
task_name="repository-contract"
project_name="ci-${repo//\//-}-${run_id}-${run_attempt}-${task_name}-${shard_index}-${shard_total}"
# Sanitize: only alphanumeric, dash, underscore
project_name=$(echo "$project_name" | tr -cd 'a-zA-Z0-9_-')
export COMPOSE_PROJECT_NAME="$project_name"

# Register scoped cleanup before creating resources
cleanup() {
  docker compose -f compose.ci.yaml down -v --remove-orphans 2>/dev/null || true
}
trap cleanup EXIT INT TERM

# Run validation in the project image
echo "Running repository-contract shard $shard_index/$shard_total in project $COMPOSE_PROJECT_NAME"
docker compose -f compose.ci.yaml up --build --abort-on-container-exit --exit-code-from test test