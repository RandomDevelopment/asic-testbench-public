#!/usr/bin/env bash
set -uo pipefail
source ./scripts/testing/cleanup-timing.sh
status=0
cleanup_step compose-down "$COMPOSE_PROJECT_NAME" docker compose --env-file /dev/null -f compose.ci.yaml down --remove-orphans --volumes --timeout 10 || status=1
./scripts/testing/remove-images.sh "$COMPOSE_PROJECT_NAME" || status=1
for kind in container network volume; do
  options=(-q); [[ "$kind" != container ]] || options=(-a -q)
  remaining=$(cleanup_step resource-list "$COMPOSE_PROJECT_NAME/$kind" docker "$kind" ls "${options[@]}" --filter "label=com.docker.compose.project=$COMPOSE_PROJECT_NAME") || status=1
  [[ -z "$remaining" ]] || { echo "Cleanup retained $kind resources" >&2; status=1; }
done
exit "$status"
