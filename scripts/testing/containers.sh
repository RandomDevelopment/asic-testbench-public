#!/usr/bin/env bash
set -Eeuo pipefail
cd "$(dirname "$0")/../.."
source ./scripts/testing/identity.sh
source ./scripts/testing/cleanup-timing.sh
mode=${1:-all}
case "$mode" in all|runtime|persistence|proxy-recovery|backup-restore|--fail-after-start) ;; *) echo 'usage: containers.sh [all|runtime|persistence|proxy-recovery|backup-restore|--fail-after-start]' >&2; exit 64;; esac
run_token=$(od -An -N6 -tx1 /dev/urandom | tr -d ' \n')
export CI_FLEET_TASK="${CI_FLEET_TASK:-containers}"
set_ci_identity test "$run_token"
export TEST_RUN_TOKEN=$run_token APP_ENV=testing
export APP_URL=http://bench.example.invalid SESSION_SECURE_COOKIE=true

export DB_DATABASE="tbtest${run_token}" DB_USERNAME="tbtest${run_token}"
export DB_PASSWORD=$(od -An -N24 -tx1 /dev/urandom | tr -d ' \n')
export MARIADB_ROOT_PASSWORD=$(od -An -N24 -tx1 /dev/urandom | tr -d ' \n')
export APP_KEY="base64:$(head -c32 /dev/urandom | base64 -w0)"
compose=(docker compose --env-file /dev/null -f compose.yaml)
if [[ "$mode" == runtime || "$mode" == proxy-recovery || "$mode" == backup-restore ]]; then
  compose+=(-f compose.runtime-test.yaml)
fi
compose+=(--profile coordination)
guard_pid=''
tested_revision=$(git rev-parse HEAD 2>/dev/null || true)
container_artifact="${CI_ARTIFACT_ROOT:-$PWD/artifacts}/containers/$COMPOSE_PROJECT_NAME"
mkdir -p "$container_artifact"
chmod 0700 "$container_artifact"
guard_ready="$container_artifact/guard.ready"
guard_done="$container_artifact/guard.done"
cleanup() {
  local status=$?
  local cleanup_status=0
  trap - EXIT INT TERM
  if [[ -n "$guard_pid" ]]; then
    wait "$guard_pid" || status=1
  fi
  rm -f "$guard_ready" "$guard_done"
  cleanup_step compose-down "$COMPOSE_PROJECT_NAME" "${compose[@]}" down --remove-orphans --volumes --timeout 10 || cleanup_status=1
  local remaining
  ./scripts/testing/remove-images.sh "$COMPOSE_PROJECT_NAME" || cleanup_status=1
  for kind in container network volume; do
    list_options=(-q)
    if [[ "$kind" == container ]]; then list_options=(-a -q); fi
    remaining=$(cleanup_step resource-list "$COMPOSE_PROJECT_NAME/$kind" docker "$kind" ls "${list_options[@]}" --filter "label=com.docker.compose.project=$COMPOSE_PROJECT_NAME") || cleanup_status=1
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
(
  status=0
  TEST_READY_MARKER="$guard_ready" ./scripts/testing/run.sh unit tests/Unit/TestDatabaseGuardTest.php || status=$?
  printf '%s\n' "$status" > "$guard_done"
  exit "$status"
) &
guard_pid=$!
if [[ "$mode" == persistence ]]; then
  "${compose[@]}" --profile coordination build web
else
  "${compose[@]}" --profile coordination build web proxy
fi
while [[ ! -f "$guard_ready" && ! -f "$guard_done" ]]; do
  sleep 0.2
done
if [[ -f "$guard_done" ]]; then
  guard_status=0
  wait "$guard_pid" || guard_status=$?
  guard_pid=''
  [[ $guard_status -eq 0 ]] || exit "$guard_status"
fi
if [[ "$mode" == persistence ]]; then
  "${compose[@]}" --profile coordination up -d --wait --wait-timeout 90 database web
else
  "${compose[@]}" --profile coordination up -d --wait --wait-timeout 90 database web proxy
fi
"${compose[@]}" exec -T web php artisan migrate --force --no-ansi
"${compose[@]}" exec -T web php /dev/stdin seed < scripts/testing/container-probe.php
verify_fpm_boundary() {
  "${compose[@]}" exec -T web php -r '
  $socket = "/run/testbench-fpm/php-fpm.sock";
  if (filetype($socket) !== "socket" || fileowner($socket) !== 65534 || filegroup($socket) !== 65534 || (fileperms($socket) & 0777) !== 0660) {
      throw new RuntimeException("FastCGI socket ownership or permissions failed.");
  }
  $connection = @fsockopen("127.0.0.1", 9000, $code, $message, 1);
  if (is_resource($connection)) { fclose($connection); throw new RuntimeException("FastCGI still listens on TCP."); }
  echo "FastCGI socket ownership and disabled TCP listener verified.\n";
  '
  "${compose[@]}" run --rm --no-deps -T worker php -r '
  if (file_exists("/run/testbench-fpm/php-fpm.sock")) { throw new RuntimeException("A peer received the private FastCGI socket."); }
  if (filter_var(gethostbyname("web"), FILTER_VALIDATE_IP) === false) { throw new RuntimeException("Peer could not resolve the owned web service."); }
  $connection = @fsockopen("web", 9000, $code, $message, 1);
  if (is_resource($connection)) { fclose($connection); throw new RuntimeException("A peer reached FastCGI over TCP."); }
  echo "Application peer cannot access the FastCGI socket or TCP listener.\n";
  '
}
if [[ "$mode" != persistence ]]; then
verify_fpm_boundary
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
fi
if [[ "${1:-}" == '--fail-after-start' ]]; then exit 1; fi
if [[ "$mode" == all || "$mode" == proxy-recovery ]]; then
proxy_id=$("${compose[@]}" ps -q proxy)
old_web=$("${compose[@]}" ps -q web)
"${compose[@]}" stop web
"${compose[@]}" rm -f web
"${compose[@]}" up -d --no-deps --wait --wait-timeout 30 web
new_web=$("${compose[@]}" ps -q web)
[[ "$new_web" != "$old_web" ]] || { echo 'FPM container was not replaced' >&2; exit 1; }
[[ "$("${compose[@]}" ps -q proxy)" == "$proxy_id" ]] || { echo 'Proxy was recreated during the recovery proof' >&2; exit 1; }
"${compose[@]}" exec -T web php -r '
for ($attempt = 0; $attempt < 30; $attempt++) {
    if (@file_get_contents("http://proxy:8080/health") === "{\"status\":\"ok\"}") { echo "Proxy recovered after FPM socket replacement.\n"; exit(0); }
    usleep(250000);
}
throw new RuntimeException("Proxy could not use the replacement FPM socket.");
'
verify_fpm_boundary

fi
if [[ "$mode" == all || "$mode" == runtime ]]; then
"${compose[@]}" exec -T web php -r '
foreach (["tests/Unit", "tests/Database", "tests/Feature", "scripts", "docs", ".github", ".env", "vendor/bin/phpunit"] as $path) {
    if (file_exists("/workspace/".$path)) { throw new RuntimeException("Forbidden runtime path: ".$path); }
}
foreach (["/usr/local/bin/composer", "/usr/bin/composer", "/usr/bin/gcc", "/usr/bin/make"] as $path) {
    if (file_exists($path)) { throw new RuntimeException("Forbidden build tool: ".$path); }
}
if (file_exists("/usr/bin/unzip") && realpath("/usr/bin/unzip") !== "/bin/busybox") { throw new RuntimeException("A standalone unzip package entered the runtime image."); }
if (! extension_loaded("pdo_mysql") || ! extension_loaded("pcntl")) { throw new RuntimeException("A required runtime extension is missing."); }
echo "Runtime payload excludes project development files and build tools.\n";
'
"${compose[@]}" --profile replay-agent build miner-agent
"${compose[@]}" --profile replay-agent run --rm --no-deps -T miner-agent php /dev/stdin < scripts/testing/agent-probe.php
"${compose[@]}" exec -T web php /dev/stdin dispatch < scripts/testing/queue-timeout.php
set +e
"${compose[@]}" exec -T web php /dev/stdin work < scripts/testing/queue-timeout.php
queue_status=$?
set -e
[[ $queue_status -eq 1 || $queue_status -eq 137 ]] || { echo "Expected Laravel worker timeout exit 1 or SIGKILL exit 137, received $queue_status" >&2; exit 1; }
"${compose[@]}" exec -T web php /dev/stdin check < scripts/testing/queue-timeout.php
"${compose[@]}" --profile coordination up -d worker scheduler
"${compose[@]}" exec -T worker php artisan queue:work --once --sleep=0 --timeout=10
"${compose[@]}" exec -T scheduler php /dev/stdin schedule < scripts/testing/container-probe.php
fi
if [[ "$mode" == all || "$mode" == backup-restore ]]; then
restore_token=$(od -An -N6 -tx1 /dev/urandom | tr -d ' \n')
# Root access is confined to this freshly created disposable MariaDB container.
"${compose[@]}" exec -T database sh -c 'name="tbtest$1"; mariadb -uroot -p"$MARIADB_ROOT_PASSWORD" -e "CREATE DATABASE ${name}; CREATE USER ${name} IDENTIFIED BY '\''${MARIADB_PASSWORD}'\''; GRANT ALL PRIVILEGES ON ${name}.* TO ${name};"' sh "$restore_token"
"${compose[@]}" exec -T web php /dev/stdin "$restore_token" < scripts/testing/backup-restore-probe.php
fi
if [[ "$mode" == all || "$mode" == persistence ]]; then
"${compose[@]}" --profile coordination up -d worker scheduler
old_database=$("${compose[@]}" ps -q database)
scheduler_id=$("${compose[@]}" ps -q scheduler)
[[ -n "$scheduler_id" && "$(docker inspect --format '{{.State.Running}}' "$scheduler_id")" == true ]] || { echo 'Scheduler was not running before shutdown' >&2; exit 1; }
"${compose[@]}" --profile coordination stop --timeout 2
scheduler_exit=$(docker inspect --format '{{.State.ExitCode}}' "$scheduler_id")
[[ "$scheduler_exit" == 0 || "$scheduler_exit" == 143 ]] || { echo "Scheduler did not stop on SIGTERM: exit $scheduler_exit" >&2; exit 1; }
echo 'Scheduler stopped on SIGTERM without a forced kill.'
"${compose[@]}" rm -f -v database
if [[ "$mode" == persistence ]]; then
  "${compose[@]}" --profile coordination up -d --wait --wait-timeout 90 database web
else
  "${compose[@]}" --profile coordination up -d --wait --wait-timeout 90 database web proxy
fi
"${compose[@]}" --profile coordination up -d worker scheduler
[[ "$("${compose[@]}" ps -q database)" != "$old_database" ]] || { echo 'Database container was not recreated' >&2; exit 1; }
"${compose[@]}" exec -T web php /dev/stdin check < scripts/testing/container-probe.php
fi
if [[ -n "$guard_pid" ]]; then
  guard_status=0
  wait "$guard_pid" || guard_status=$?
  guard_pid=''
  [[ $guard_status -eq 0 ]] || exit "$guard_status"
fi
