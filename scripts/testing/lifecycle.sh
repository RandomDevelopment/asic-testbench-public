#!/usr/bin/env bash
set -Eeuo pipefail
cd "$(dirname "$0")/../.."
shard=${1:-all}
case "$shard" in all|1/3|2/3|3/3) ;; *) echo 'usage: lifecycle.sh [1/3|2/3|3/3]' >&2; exit 64;; esac
if [[ "$shard" == all || "$shard" == 1/3 ]]; then
# A failing test must propagate its status and still clean its unique project.
log=$(mktemp)
trap 'rm -f "$log"' EXIT
set +e
./scripts/testing/run.sh unit tests/Fixtures/FailureProbe.php > "$log" 2>&1
status=$?
set -e
cat "$log"
[[ $status -eq 1 ]] || { echo "Expected fixture failure exit 1, received $status" >&2; exit 1; }
project=$(sed -n 's/^Task unit uses disposable project //p' "$log")
[[ "$project" =~ ^test-[a-z0-9-]+-[a-f0-9]{12}$ ]] || exit 1
artifact="${CI_ARTIFACT_ROOT:-$PWD/artifacts}/testing/$project"
grep -q '"cleanup_exit_code":0[,}]' "$artifact/result.json" || { echo 'Failure probe cleanup did not pass' >&2; exit 1; }
grep -q 'name="test_controlled_failure"' "$artifact/container/junit.xml"
grep -q 'Expected lifecycle failure probe\.' "$artifact/container/junit.xml"
rm "$log"
trap - EXIT
fi
if [[ "$shard" == all || "$shard" == 2/3 ]]; then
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
if [[ $first_status -ne 0 ]]; then exit "$first_status"; fi
if [[ $second_status -ne 0 ]]; then exit "$second_status"; fi
fi
if [[ "$shard" == all || "$shard" == 3/3 ]]; then
./scripts/testing/cancellation.sh
fi
echo 'Failure cleanup and concurrent disposable database checks passed.'
