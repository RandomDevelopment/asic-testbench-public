#!/usr/bin/env bash
set -uo pipefail
project=${1:?owned project required}
[[ "$project" =~ ^(test|ci)-[a-z0-9-]+-[a-f0-9]{12}$ ]] || {
  echo 'Refusing an invalid image cleanup project' >&2
  exit 1
}
source "$(dirname "$0")/cleanup-timing.sh"
status=0
inspect_tag() {
  local message code
  message=$(cleanup_step image-inspect "$1" docker image inspect --format '{{.Id}}' "$1" 2>&1) && return 0
  code=$?
  while [[ "$message" == $'\n'* ]]; do message=${message#$'\n'}; done
  if [[ "$code" -eq 1 && "$message" == "Error response from daemon: No such image: $1" ]]; then
    return 1
  fi
  printf 'Cannot verify owned image %s: %s\n' "$1" "$message" >&2
  return 2
}
# Keep this list aligned with built image names in the three Compose files.
for service in test web browser proxy miner-agent; do
  tag="$project-$service:latest"
  inspect_tag "$tag"
  code=$?
  if [[ "$code" -eq 1 ]]; then continue; fi
  if [[ "$code" -ne 0 ]]; then status=1; continue; fi
  printf 'Removing owned image tag %s\n' "$tag"
  cleanup_step image-remove "$tag" docker image rm --no-prune "$tag" >/dev/null || status=1
  inspect_tag "$tag"
  code=$?
  if [[ "$code" -ne 1 ]]; then
    echo "Cleanup could not verify removal of $tag" >&2
    status=1
  fi
done
exit "$status"
