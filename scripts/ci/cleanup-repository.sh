#!/usr/bin/env bash
set -uo pipefail
status=0
docker compose --env-file /dev/null -f compose.ci.yaml down --remove-orphans --volumes --timeout 10 || status=1
images=$(docker image ls --format '{{.Repository}}:{{.Tag}}' --filter "reference=$COMPOSE_PROJECT_NAME-*") || status=1
if [[ -n "$images" ]]; then
  mapfile -t tags <<< "$images"
  docker image rm --no-prune "${tags[@]}" >/dev/null || status=1
  remaining=$(docker image ls --format '{{.Repository}}:{{.Tag}}' --filter "reference=$COMPOSE_PROJECT_NAME-*") || status=1
  [[ -z "$remaining" ]] || { echo 'Cleanup retained repository test images' >&2; status=1; }
fi
for kind in container network volume; do
  options=(-q); [[ "$kind" != container ]] || options=(-a -q)
  remaining=$(docker "$kind" ls "${options[@]}" --filter "label=com.docker.compose.project=$COMPOSE_PROJECT_NAME") || status=1
  [[ -z "$remaining" ]] || { echo "Cleanup retained $kind resources" >&2; status=1; }
done
exit "$status"
