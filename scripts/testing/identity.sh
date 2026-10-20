#!/usr/bin/env bash

set_ci_identity() {
  local prefix=$1 token=$2
  local repository=${GITHUB_REPOSITORY:-local/asic-testbench}
  local run=${GITHUB_RUN_ID:-local} attempt=${GITHUB_RUN_ATTEMPT:-1}
  local task=${CI_FLEET_TASK:-local}
  local shard="${CI_FLEET_SHARD_INDEX:-1}/${CI_FLEET_SHARD_TOTAL:-1}"
  local repo_component name digest
  repo_component=$(printf '%s' "${repository##*/}" | tr '[:upper:]' '[:lower:]' | tr -cs 'a-z0-9-' '-' | cut -c1-12)
  name="$prefix-$repo_component-$run-$attempt-${task:0:10}-${shard/\//of}-$token"
  name=$(printf '%s' "$name" | tr '[:upper:]' '[:lower:]' | tr -cs 'a-z0-9-' '-')
  if (( ${#name} > 63 )); then
    # Labels retain the full values when the readable name exceeds our name budget.
    digest=$(printf '%s\0' "$repository" "$run" "$attempt" "$task" "$shard" | sha256sum)
    name="$prefix-$repo_component-${digest:0:16}-$token"
  fi
  export COMPOSE_PROJECT_NAME=$name
  # Used by the scripts that source this helper.
  # shellcheck disable=SC2034
  CI_DOCKER_LABELS=(
    --label "io.randomdevelopment.ci-fleet.repository=$repository"
    --label "io.randomdevelopment.ci-fleet.run-id=$run"
    --label "io.randomdevelopment.ci-fleet.run-attempt=$attempt"
    --label "io.randomdevelopment.ci-fleet.task=$task"
    --label "io.randomdevelopment.ci-fleet.shard=$shard"
  )
}
