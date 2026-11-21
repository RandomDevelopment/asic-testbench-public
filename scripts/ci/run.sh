#!/usr/bin/env bash
set -Eeuo pipefail
cd "$(dirname "$0")/../.."
source ./scripts/testing/source-inputs.sh
source ./scripts/testing/identity.sh
revision=$(git rev-parse HEAD)
if [[ -n ${SOURCE_REVISION:-} && "$SOURCE_REVISION" != "$revision" ]]; then
  echo 'SOURCE_REVISION does not match the checkout' >&2
  exit 64
fi
usage() { echo 'usage: scripts/ci/run.sh <fast|full|TASK> [--shard INDEX/TOTAL]' >&2; exit 64; }
task=${1:-}
shift || true
case "$task" in
  fast|full)
    [[ $# -eq 0 ]] || usage
    # JSON inventory is interpreted inside the pinned project container.
    plan_token=$(od -An -N6 -tx1 /dev/urandom | tr -d ' \n')
    export CI_FLEET_TASK="plan-$task"
    set_ci_identity ci "$plan_token"
    plan_image="${COMPOSE_PROJECT_NAME}-plan:local"
    plan_inventory=$(mktemp)
    trap 'docker image rm --no-prune "$plan_image" >/dev/null 2>&1 || true; rm "$plan_inventory"' EXIT
    docker build --label "asic.project=$plan_image" "${CI_DOCKER_LABELS[@]}" -f Dockerfile.ci -t "$plan_image" . >&2
    docker run --rm --name "${COMPOSE_PROJECT_NAME}-plan" --network none "${CI_DOCKER_LABELS[@]}" --entrypoint python3 "$plan_image" -c 'import json,sys; p=json.load(open("scripts/ci/plan.json")); print("\n".join(t["id"]+" "+str(i)+"/"+str(t["shards"]) for t in p["tasks"] if sys.argv[1] in t["groups"] for i in range(1,t["shards"]+1)))' "$task" > "$plan_inventory"
    mapfile -t entries < "$plan_inventory"
    [[ ${#entries[@]} -gt 0 ]] || { echo "Plan selected no task shards" >&2; exit 1; }
    for entry in "${entries[@]}"; do read -r name shard <<< "$entry"; "$0" "$name" --shard "$shard"; done
    exit 0
    ;;
  repository-contract) expected=8;;
  lifecycle) expected=3;;
  containers) expected=4;;
  database) expected=30;;
  browser) expected=5;;
  application|quality|format|analyse|syntax|policy|security) expected=1;;
  *) usage;;
esac
[[ ${1:-} == --shard && ${2:-} =~ ^([1-9][0-9]*)/([1-9][0-9]*)$ && $# -eq 2 ]] || usage
index=${BASH_REMATCH[1]}
total=${BASH_REMATCH[2]}
(( total == expected && index <= total )) || usage
export CI_FLEET_TASK=$task CI_FLEET_SHARD_INDEX=$index CI_FLEET_SHARD_TOTAL=$total
run_token=$(od -An -N6 -tx1 /dev/urandom | tr -d ' \n')
run_component="${GITHUB_RUN_ID:-local}"
attempt_component="${GITHUB_RUN_ATTEMPT:-1}"
set_ci_identity ci "$run_token"
artifact="${CI_ARTIFACT_ROOT:-$PWD/artifacts}/ci/$task-$index-$run_token"
mkdir -p "$artifact"
chmod 0700 "$artifact"
export CI_RESOURCE_REGISTRY="$artifact/projects.txt"
: > "$CI_RESOURCE_REGISTRY"
started=$(date +%s)
payload_limit=225
if [[ -v CI_HELPER_STARTED ]]; then
  [[ "$CI_HELPER_STARTED" =~ ^[1-9][0-9]{0,9}$ && "$CI_HELPER_STARTED" -le "$started" ]] || {
    echo 'CI_HELPER_STARTED must be a valid past or current epoch timestamp' >&2
    exit 64
  }
  started=$CI_HELPER_STARTED
  # Failure/timeout uses 205+5+35+5=250s (<300s) and skips CI_PYTHON; success leaves 20s in the 225s helper window.
  payload_limit=205
fi
source_dirty=null
if command -v git >/dev/null && git rev-parse --is-inside-work-tree >/dev/null 2>&1; then
  if source_status=$(git status --porcelain --untracked-files=normal) && source_ignored=$(ignored_source_inputs); then
    source_dirty=false
    if [[ -n "$source_status$source_ignored" ]]; then source_dirty=true; fi
  fi
fi
compose=(docker compose --env-file /dev/null -f compose.ci.yaml)
cleanup() {
  local status=$?
  local cleanup_status=0
  trap - EXIT INT TERM
  if [[ "$task" == repository-contract ]]; then
    timeout --signal=TERM --kill-after=5s 35s ./scripts/ci/cleanup-repository.sh > "$artifact/cleanup.log" 2>&1 || {
      local command_status=$?
      cat "$artifact/cleanup.log" >&2 || true
      printf 'Repository cleanup failed with command exit %s; cleanup deadline is 35 seconds\n' "$command_status" >&2
      cleanup_status=1
    }
  fi
  if [[ -s "$CI_RESOURCE_REGISTRY" ]]; then
    if ! SOURCE_REVISION="$revision" timeout --signal=TERM --kill-after=5s 35s ./scripts/testing/reap.sh "$CI_RESOURCE_REGISTRY" > "$artifact/cleanup.log" 2>&1; then
      cat "$artifact/cleanup.log" >&2
      echo 'Owned project cleanup failed or exceeded its 35-second deadline' >&2
      cleanup_status=1
    fi
  fi
  if [[ "$status" -eq 0 && "$cleanup_status" -ne 0 ]]; then status=1; fi
  if [[ "$source_dirty" == false ]]; then
    if source_status=$(git status --porcelain --untracked-files=normal) && source_ignored=$(ignored_source_inputs) && final_revision=$(git rev-parse HEAD); then
      if [[ -n "$source_status$source_ignored" || "$final_revision" != "$revision" ]]; then source_dirty=true; fi
    else source_dirty=null; fi
  fi
  printf '{"revision":"%s","task":"%s","shard":"%s/%s","exit_code":%s,"cleanup_exit_code":%s,"duration_seconds":%s,"source_dirty":%s,"run_id":"%s","run_attempt":"%s"}\n' "$revision" "$task" "$index" "$total" "$status" "$cleanup_status" "$(($(date +%s)-started))" "$source_dirty" "$run_component" "$attempt_component" > "$artifact/result.json"
  exit "$status"
}
run_bounded() {
  local remaining=$((payload_limit - ($(date +%s) - started)))
  (( remaining > 0 )) || { echo 'Task exhausted its payload budget before cleanup and verification' >&2; return 124; }
  timeout --signal=TERM --kill-after=5s "${remaining}s" "$@"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
case "$task" in
  repository-contract)
    for kind in container network volume; do
      options=(-q); [[ "$kind" != container ]] || options=(-a -q)
      existing=$(docker "$kind" ls "${options[@]}" --filter "label=com.docker.compose.project=$COMPOSE_PROJECT_NAME")
      [[ -z "$existing" ]] || { trap - EXIT; echo 'Refusing existing project' >&2; exit 1; }
    done
    run_bounded "${compose[@]}" build test 2>&1 | tee "$artifact/build.log"
    run_bounded "${compose[@]}" run --rm -T test --shard "$index/$total" 2>&1 | tee "$artifact/output.log"
    ;;
  application) run_bounded ./scripts/testing/run.sh application 2>&1 | tee "$artifact/output.log";;
  browser) run_bounded ./scripts/testing/run.sh browser --fully-parallel --shard "$index/$total" 2>&1 | tee "$artifact/output.log";;
  containers)
    case "$index" in 1) mode=runtime;; 2) mode=persistence;; 3) mode=proxy-recovery;; 4) mode=backup-restore;; esac
    run_bounded ./scripts/testing/containers.sh "$mode" 2>&1 | tee "$artifact/output.log";;
  lifecycle) run_bounded ./scripts/testing/lifecycle.sh "$index/$total" 2>&1 | tee "$artifact/output.log";;
  *) run_bounded ./scripts/testing/run.sh "$task" 2>&1 | tee "$artifact/output.log";;
esac
