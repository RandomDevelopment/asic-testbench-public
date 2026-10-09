#!/usr/bin/env bash
set -Eeuo pipefail
cd "$(dirname "$0")/../.."
# A failing test must propagate its status and still clean its unique project.
set +e
./scripts/testing/run.sh test tests/Fixtures/FailureProbe.php
status=$?
set -e
[[ $status -eq 1 ]] || { echo "Expected fixture failure exit 1, received $status" >&2; exit 1; }
./scripts/testing/run.sh database --filter DatabaseLifecycleTest &
first=$!
./scripts/testing/run.sh database --filter CoordinationTest &
second=$!
set +e
wait "$first"
first_status=$?
wait "$second"
second_status=$?
set -e
if [[ $first_status -ne 0 || $second_status -ne 0 ]]; then
  if [[ $first_status -ne 0 ]]; then exit "$first_status"; fi
  exit "$second_status"
fi
./scripts/testing/cancellation.sh
echo 'Failure cleanup and concurrent disposable database checks passed.'
