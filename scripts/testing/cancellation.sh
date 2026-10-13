#!/usr/bin/env bash
set -Eeuo pipefail
cd "$(dirname "$0")/../.."
log=$(mktemp)
./scripts/testing/run.sh unit tests/Fixtures/CancellationProbe.php > "$log" 2>&1 &
runner=$!
project=''
finish() {
  status=$?
  trap - EXIT INT TERM
  if kill -0 "$runner" 2>/dev/null; then
    kill -TERM "$runner" 2>/dev/null || true
    if [[ -n "$project" ]]; then
      containers=$(docker container ls -q --filter "label=com.docker.compose.project=$project")
      if [[ -n "$containers" ]]; then docker stop --time 1 $containers >/dev/null; fi
    fi
    wait "$runner" || true
  fi
  cat "$log"
  rm "$log"
  exit "$status"
}
trap finish EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
for ((attempt=0; attempt<90; attempt++)); do
  project=$(sed -n 's/^Task unit uses disposable project //p' "$log")
  if grep -q 'Cancellation probe ready' "$log"; then break; fi
  kill -0 "$runner" 2>/dev/null || { echo 'Cancellation probe exited before readiness' >&2; exit 1; }
  sleep 1
done
grep -q 'Cancellation probe ready' "$log" || { echo 'Cancellation probe did not become ready' >&2; exit 1; }
[[ "$project" =~ ^test-[a-z0-9-]+-[a-f0-9]{12}$ ]] || exit 1
kill -TERM "$runner"
# Bash defers its signal trap while Compose waits; stop only this probe container.
containers=$(docker container ls -q --filter "label=com.docker.compose.project=$project" --filter 'label=com.docker.compose.service=test')
[[ -n "$containers" ]] || exit 1
docker stop --time 1 $containers >/dev/null
set +e
wait "$runner"
status=$?
set -e
[[ $status -eq 143 ]] || { echo "Expected cancellation exit 143, received $status" >&2; exit 1; }
artifact="${CI_ARTIFACT_ROOT:-$PWD/artifacts}/testing/$project"
grep -q '"cleanup_exit_code":0[,}]' "$artifact/result.json" || { echo 'Cancellation probe cleanup did not pass' >&2; exit 1; }
if grep -q 'Cancellation never arrived\.' "$log"; then
  echo 'Cancellation probe completed its backstop failure' >&2
  exit 1
fi
for kind in container network volume; do
  options=(-q); [[ "$kind" != container ]] || options=(-a -q)
  remaining=$(docker "$kind" ls "${options[@]}" --filter "label=com.docker.compose.project=$project")
  [[ -z "$remaining" ]] || { echo "Cancellation retained $kind resources" >&2; exit 1; }
done
echo 'Cancellation returned exit 143 and removed all project resources.'
