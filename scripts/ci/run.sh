#!/usr/bin/env bash
set -Eeuo pipefail

task="${1:-}"
shift || true

if [[ "${1:-}" != "--shard" || ! "${2:-}" =~ ^([1-9][0-9]*)/([1-9][0-9]*)$ || -n "${3:-}" ]]; then
  echo "usage: $0 <task> --shard INDEX/TOTAL" >&2
  exit 64
fi

shard_index="${BASH_REMATCH[1]}"
shard_total="${BASH_REMATCH[2]}"

if (( shard_index > shard_total )); then
  echo "shard index cannot exceed shard total" >&2
  exit 64
fi

case "$task" in
  validate-fixtures)
    scripts/test-validate-fixtures.sh "$shard_index" "$shard_total"
    ;;
  unit-tests)
    scripts/test-unit.sh "$shard_index" "$shard_total"
    ;;
  integration-tests)
    scripts/test-integration.sh "$shard_index" "$shard_total"
    ;;
  *)
    echo "usage: $0 <fast|full|task> [--shard INDEX/TOTAL]" >&2
    exit 64
    ;;
esac