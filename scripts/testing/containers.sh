#!/usr/bin/env bash
set -Eeuo pipefail
cd "$(dirname "$0")/../.."
mode=${1:-all}
case "$mode" in all|runtime|persistence|proxy-recovery|--fail-after-start) ;; *) echo 'usage: containers.sh [all|runtime|persistence|proxy-recovery|--fail-after-start]' >&2; exit 64;; esac
run_token=$(od -An -N6 -tx1 /dev/urandom | tr -d ' \n')
identity="${GITHUB_REPOSITORY:-local/asic-testbench}-${GITHUB_RUN_ID:-local}-${GITHUB_RUN_ATTEMPT:-1}-${CI_FLEET_TASK:-containers}-${CI_FLEET_SHARD_INDEX:-1}of${CI_FLEET_SHARD_TOTAL:-1}"
identity=$(printf '%s' "$identity" | tr '[:upper:]' '[:lower:]' | tr -cs 'a-z0-9-' '-' | cut -c1-40)
export COMPOSE_PROJECT_NAME="test-${identity}-${run_token}" TEST_RUN_TOKEN=$run_token APP_ENV=testing
export APP_URL=http://bench.example.invalid SESSION_SECURE_COOKIE=true

export DB_DATABASE="tbtest${run_token}" DB_USERNAME="tbtest${run_token}"
export DB_PASSWORD=$(od -An -N24 -tx1 /dev/urandom | tr -d ' \n')
export MARIADB_ROOT_PASSWORD=$(od -An -N24 -tx1 /dev/urandom | tr -d ' \n')
export APP_KEY="base64:$(head -c32 /dev/urandom | base64 -w0)"
compose=(docker compose --env-file /dev/null -f compose.yaml --profile coordination)
guard_pid=''
reservation=''
tested_revision=$(git rev-parse HEAD 2>/dev/null || true)
container_artifact="${CI_ARTIFACT_ROOT:-$PWD/artifacts}/containers/$COMPOSE_PROJECT_NAME"
mkdir -p "$container_artifact"
chmod 0700 "$container_artifact"
cleanup() {
  local status=$?
  local cleanup_status=0
  trap - EXIT INT TERM
  if [[ -n "$guard_pid" ]]; then
    wait "$guard_pid" || status=1
  fi
  if [[ -n "$reservation" ]]; then docker rm -f "$reservation" >/dev/null || cleanup_status=1; fi
  "${compose[@]}" down --remove-orphans --volumes --timeout 10 || cleanup_status=1
  local images remaining
  images=$(docker image ls --format '{{.Repository}}:{{.Tag}}' --filter "reference=$COMPOSE_PROJECT_NAME-*") || cleanup_status=1
  if [[ -n "$images" ]]; then
    mapfile -t ids <<< "$images"
    docker image rm --no-prune "${ids[@]}" >/dev/null || cleanup_status=1
    remaining=$(docker image ls --format '{{.Repository}}:{{.Tag}}' --filter "reference=$COMPOSE_PROJECT_NAME-*") || cleanup_status=1
    [[ -z "$remaining" ]] || { echo 'Container cleanup retained images' >&2; cleanup_status=1; }
  fi
  for kind in container network volume; do
    list_options=(-q)
    if [[ "$kind" == container ]]; then list_options=(-a -q); fi
    remaining=$(docker "$kind" ls "${list_options[@]}" --filter "label=com.docker.compose.project=$COMPOSE_PROJECT_NAME") || cleanup_status=1
    if [[ -n "$remaining" ]]; then echo "Container cleanup retained $kind resources" >&2; cleanup_status=1; fi
  done
  if [[ "$status" -eq 0 && "$cleanup_status" -ne 0 ]]; then status=1; fi
  printf '{"revision":"%s","task":"containers","exit_code":%s,"cleanup_exit_code":%s}\n' "$tested_revision" "$status" "$cleanup_status" > "$container_artifact/result.json"
  exit "$status"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
for kind in container network volume; do
    list_options=(-q)
    if [[ "$kind" == container ]]; then list_options=(-a -q); fi
  existing=$(docker "$kind" ls "${list_options[@]}" --filter "label=com.docker.compose.project=$COMPOSE_PROJECT_NAME")
  if [[ -n "$existing" ]]; then trap - EXIT INT TERM; echo 'Refusing existing project' >&2; exit 1; fi
done
if [[ -n ${CI_RESOURCE_REGISTRY:-} ]]; then
  printf '%s\n' "$COMPOSE_PROJECT_NAME" >> "$CI_RESOURCE_REGISTRY"
fi
printf 'Source revision %s, container project %s\n' "$(git rev-parse HEAD)" "$COMPOSE_PROJECT_NAME"
./scripts/testing/run.sh unit &
guard_pid=$!
"${compose[@]}" --profile coordination build web proxy
guard_status=0
wait "$guard_pid" || guard_status=$?
guard_pid=''
[[ $guard_status -eq 0 ]] || exit "$guard_status"
"${compose[@]}" --profile coordination up -d --wait --wait-timeout 90 database web proxy
"${compose[@]}" exec -T web php artisan migrate --force --no-ansi
"${compose[@]}" exec -T web php scripts/testing/container-probe.php seed
"${compose[@]}" exec -T web php -r '
if (getenv("SESSION_SECURE_COOKIE") !== "true") { throw new RuntimeException("Secure-cookie override did not reach the application."); }
if (getenv("APP_URL") !== "http://bench.example.invalid") { throw new RuntimeException("Public URL override failed."); }
foreach (["/health" => "{\"status\":\"ok\"}", "/robots.txt" => file_get_contents("public/robots.txt"), "/favicon.ico" => file_get_contents("public/favicon.ico")] as $path => $expected) {
    $actual = file_get_contents("http://proxy:8080".$path);
    if ($actual !== $expected) { throw new RuntimeException("Proxy response failed: ".$path); }
}
$context = stream_context_create(["http" => ["ignore_errors" => true, "follow_location" => 0]]);
$root = file_get_contents("http://proxy:8080/", false, $context);
if (! preg_match("~^HTTP/1\\.[01] (302|404) ~", $http_response_header[0])) { throw new RuntimeException("Proxy root did not reach Laravel."); }
if (str_contains($root, "<?php")) { throw new RuntimeException("Proxy exposed PHP source."); }
echo "Proxy static files, Laravel routing and public URL passed.\n";
' 
if [[ "${1:-}" == '--fail-after-start' ]]; then exit 1; fi
if [[ "$mode" == all || "$mode" == proxy-recovery ]]; then
# Reserve the old address so the replacement must receive a different one.
proxy_id=$("${compose[@]}" ps -q proxy)
old_web=$("${compose[@]}" ps -q web)
old_ip=$(docker inspect -f '{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}' "$old_web")
"${compose[@]}" stop web
"${compose[@]}" rm -f web
reservation=$(docker run -d --network "${COMPOSE_PROJECT_NAME}_application" --label "com.docker.compose.project=$COMPOSE_PROJECT_NAME" --label com.docker.compose.service=recreation-probe --read-only --cap-drop ALL --security-opt no-new-privileges:true --entrypoint php "${COMPOSE_PROJECT_NAME}-web" -r 'sleep(60);')
"${compose[@]}" up -d --no-deps --wait --wait-timeout 30 web
new_web=$("${compose[@]}" ps -q web)
new_ip=$(docker inspect -f '{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}' "$new_web")
[[ "$new_ip" != "$old_ip" ]] || { echo 'Replacement did not change the FPM address' >&2; exit 1; }
[[ "$("${compose[@]}" ps -q proxy)" == "$proxy_id" ]] || { echo 'Proxy was recreated during the recovery proof' >&2; exit 1; }
"${compose[@]}" exec -T web php -r '
for ($attempt = 0; $attempt < 30; $attempt++) {
    if (@file_get_contents("http://proxy:8080/health") === "{\"status\":\"ok\"}") { echo "Proxy recovered after FPM address replacement.\n"; exit(0); }
    usleep(250000);
}
throw new RuntimeException("Proxy retained the removed FPM address.");
'
docker rm -f "$reservation" >/dev/null
reservation=''

fi
if [[ "$mode" == all || "$mode" == runtime ]]; then
"${compose[@]}" --profile replay-agent build miner-agent
"${compose[@]}" --profile replay-agent run --rm --no-deps -T miner-agent php scripts/testing/agent-probe.php
"${compose[@]}" exec -T web php scripts/testing/queue-timeout.php dispatch
set +e
"${compose[@]}" exec -T web php scripts/testing/queue-timeout.php work
queue_status=$?
set -e
[[ $queue_status -eq 1 || $queue_status -eq 137 ]] || { echo "Expected Laravel worker timeout exit 1 or SIGKILL exit 137, received $queue_status" >&2; exit 1; }
"${compose[@]}" exec -T web php scripts/testing/queue-timeout.php check
"${compose[@]}" --profile coordination up -d worker scheduler
"${compose[@]}" exec -T worker php artisan queue:work --once --sleep=0 --timeout=10
"${compose[@]}" exec -T scheduler php artisan schedule:run --no-ansi
fi
if [[ "$mode" == all || "$mode" == persistence ]]; then
"${compose[@]}" --profile coordination up -d worker scheduler
old_database=$("${compose[@]}" ps -q database)
"${compose[@]}" --profile coordination stop --timeout 2
"${compose[@]}" rm -f -v database
"${compose[@]}" --profile coordination up -d --wait --wait-timeout 90 database web proxy
"${compose[@]}" --profile coordination up -d worker scheduler
[[ "$("${compose[@]}" ps -q database)" != "$old_database" ]] || { echo 'Database container was not recreated' >&2; exit 1; }
"${compose[@]}" exec -T web php scripts/testing/container-probe.php check
fi
