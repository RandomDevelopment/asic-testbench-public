#!/usr/bin/env bash
set -Eeuo pipefail
registry=${1:?owned project registry required}
status=0
while IFS= read -r project; do
  [[ "$project" =~ ^test-[a-z0-9-]+-[a-f0-9]{12}$ ]] || { echo 'Refusing an invalid cleanup project' >&2; status=1; continue; }
  for kind in container network volume; do
    options=(-q); [[ "$kind" != container ]] || options=(-a -q)
    resources=$(docker "$kind" ls "${options[@]}" --filter "label=com.docker.compose.project=$project") || { status=1; continue; }
    if [[ -n "$resources" ]]; then
      mapfile -t ids <<< "$resources"
      remove=(); [[ "$kind" != container ]] || remove=(-f)
      docker "$kind" rm "${remove[@]}" "${ids[@]}" >/dev/null || status=1
    fi
    remaining=$(docker "$kind" ls "${options[@]}" --filter "label=com.docker.compose.project=$project") || status=1
    [[ -z "$remaining" ]] || { echo "Cleanup retained $kind for $project" >&2; status=1; }
  done
  images=$(docker image ls --format '{{.Repository}}:{{.Tag}}' --filter "reference=$project-*") || { status=1; continue; }
  if [[ -n "$images" ]]; then
    mapfile -t ids <<< "$images"
    docker image rm "${ids[@]}" >/dev/null || status=1
  fi
  remaining=$(docker image ls --format '{{.Repository}}:{{.Tag}}' --filter "reference=$project-*") || status=1
  [[ -z "$remaining" ]] || { echo "Cleanup retained images for $project" >&2; status=1; }
done < "$registry"
exit "$status"
