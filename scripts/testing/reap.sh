#!/usr/bin/env bash
set -Eeuo pipefail
registry=${1:?owned project registry required}
status=0
while IFS= read -r project; do
  [[ "$project" =~ ^test-[a-z0-9-]+-[a-f0-9]{12}$ ]] || { echo 'Refusing an invalid cleanup project' >&2; status=1; continue; }
  result="${CI_ARTIFACT_ROOT:-$PWD/artifacts}/testing/$project/result.json"
  if [[ ! -f "$result" ]]; then
    result="${CI_ARTIFACT_ROOT:-$PWD/artifacts}/containers/$project/result.json"
  fi
  if [[ -n ${SOURCE_REVISION:-} && -f "$result" ]] \
    && grep -Fq '"revision":"'"$SOURCE_REVISION"'"' "$result" \
    && grep -q '"cleanup_exit_code":0[,}]' "$result"; then
    printf 'Canonical cleanup already verified owned project %s at %s\n' "$project" "$SOURCE_REVISION"
    continue
  fi
  for kind in container network volume; do
    options=(-q); [[ "$kind" != container ]] || options=(-a -q)
    printf 'Checking %s resources for owned project %s\n' "$kind" "$project"
    resources=$(docker "$kind" ls "${options[@]}" --filter "label=com.docker.compose.project=$project") || { status=1; continue; }
    if [[ -n "$resources" ]]; then
      mapfile -t ids <<< "$resources"
      remove=(); [[ "$kind" != container ]] || remove=(-f)
      docker "$kind" rm "${remove[@]}" "${ids[@]}" >/dev/null || status=1
      remaining=$(docker "$kind" ls "${options[@]}" --filter "label=com.docker.compose.project=$project") || status=1
      [[ -z "$remaining" ]] || { echo "Cleanup retained $kind for $project" >&2; status=1; }
    fi
  done
  printf 'Checking images for owned project %s\n' "$project"
  images=$(docker image ls --format '{{.Repository}}:{{.Tag}}' --filter "reference=$project-*") || { status=1; continue; }
  if [[ -n "$images" ]]; then
    mapfile -t ids <<< "$images"
    docker image rm --no-prune "${ids[@]}" >/dev/null || status=1
    remaining=$(docker image ls --format '{{.Repository}}:{{.Tag}}' --filter "reference=$project-*") || status=1
    [[ -z "$remaining" ]] || { echo "Cleanup retained images for $project" >&2; status=1; }
  fi
done < "$registry"
exit "$status"
