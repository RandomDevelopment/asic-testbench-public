#!/usr/bin/env bash
set -Eeuo pipefail
cd "$(dirname "$0")/../.."
shard=${1:-all}
case "$shard" in all|1/3|2/3|3/3) ;; *) echo 'usage: lifecycle.sh [1/3|2/3|3/3]' >&2; exit 64;; esac
if [[ "$shard" == all || "$shard" == 1/3 ]]; then
# A failing test must propagate its status and still clean its unique project.
set +e
./scripts/testing/run.sh unit tests/Fixtures/FailureProbe.php
status=$?
set -e
[[ $status -eq 1 ]] || { echo "Expected fixture failure exit 1, received $status" >&2; exit 1; }
fi
if [[ "$shard" == all || "$shard" == 2/3 ]]; then
./scripts/testing/run.sh database --filter DatabaseLifecycleTest &
first=$!
./scripts/testing/run.sh database --filter CoordinationTest &
second=$!
set +e
wait "$first"
first_status=$?
if [[ $first_status -ne 0 ]] && kill -0 "$second" 2>/dev/null; then
  kill "$second" 2>/dev/null || true
fi
wait "$second"
second_status=$?
set -e
if [[ $first_status -ne 0 ]]; then exit "$first_status"; fi
if [[ $second_status -ne 0 ]]; then exit "$second_status"; fi
fi
if [[ "$shard" == all || "$shard" == 3/3 ]]; then
./scripts/testing/cancellation.sh
fi
echo 'Failure cleanup and concurrent disposable database checks passed.'
