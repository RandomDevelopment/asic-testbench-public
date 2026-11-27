#!/usr/bin/env bash
set -Eeuo pipefail
cd "$(dirname "$0")/../.."
task=${1:-test}
shift || true
case "$task" in
  unit|health|test|application|database|quality|format|analyse|syntax|policy|security|browser) ;;
  *) echo 'usage: scripts/testing/run.sh <unit|health|test|application|database|quality|format|analyse|syntax|policy|security|browser> [PHPUnit arguments]' >&2; exit 64;;
esac
source ./scripts/testing/source-inputs.sh
source ./scripts/testing/identity.sh
source ./scripts/testing/cleanup-timing.sh
tested_revision=$(git rev-parse HEAD)
if [[ -n ${SOURCE_REVISION:-} && "$SOURCE_REVISION" != "$tested_revision" ]]; then
  echo 'SOURCE_REVISION does not match the checkout' >&2
  exit 64
fi
run_token=$(od -An -N6 -tx1 /dev/urandom | tr -d ' \n')
export TEST_RUN_TOKEN=$run_token
export DB_DATABASE="tbtest${run_token}" DB_USERNAME="tbtest${run_token}"
export DB_PASSWORD=$(od -An -N24 -tx1 /dev/urandom | tr -d ' \n')
export MARIADB_ROOT_PASSWORD=$(od -An -N24 -tx1 /dev/urandom | tr -d ' \n')
export APP_KEY="base64:$(head -c32 /dev/urandom | base64 -w0)"
export CI_FLEET_TASK="${CI_FLEET_TASK:-$task}"
set_ci_identity test "$run_token"
export TEST_ARTIFACT_DIR="${CI_ARTIFACT_ROOT:-$PWD/artifacts}/testing/$COMPOSE_PROJECT_NAME"
mkdir -p "$TEST_ARTIFACT_DIR"
printf '%q ' "$0" "$task" "$@" > "$TEST_ARTIFACT_DIR/invocation.txt"
printf '\n' >> "$TEST_ARTIFACT_DIR/invocation.txt"
chmod 0700 "$TEST_ARTIFACT_DIR"
started=$(date +%s)
source_dirty=null
if command -v git >/dev/null && git rev-parse --is-inside-work-tree >/dev/null 2>&1; then
  if source_status=$(git status --porcelain --untracked-files=normal) && source_ignored=$(ignored_source_inputs); then
    source_dirty=false
    if [[ -n "$source_status$source_ignored" ]]; then source_dirty=true; fi
  fi
fi
compose=(docker compose --env-file /dev/null -f compose.test.yaml)
cleanup() {
  local status=$?
  local cleanup_status=0
  trap - EXIT INT TERM
  if [[ -n ${browser_build_pid:-} ]]; then wait "$browser_build_pid" || true; fi
  if [[ -n ${web_up_pid:-} ]]; then wait "$web_up_pid" || true; fi
  if [[ -n ${inventory_pid:-} ]]; then wait "$inventory_pid" || true; fi
  if [[ "$status" -ne 0 ]]; then
    cleanup_step service-logs "$COMPOSE_PROJECT_NAME" "${compose[@]}" logs --no-color 2>&1 |
      while IFS= read -r line || [[ -n "$line" ]]; do
        for secret in "$DB_PASSWORD" "$MARIADB_ROOT_PASSWORD" "$APP_KEY" "$DB_USERNAME" "$DB_DATABASE"; do
          line=${line//"$secret"/[REDACTED]}
        done
        printf '%s\n' "$line"
      done | tee "$TEST_ARTIFACT_DIR/services.log" >&2 || true
  fi
  local artifact_volume="${COMPOSE_PROJECT_NAME}_artifacts"
  if cleanup_step artifact-volume-inspect "$artifact_volume" docker volume inspect "$artifact_volume" >/dev/null 2>&1; then
    local helper="${COMPOSE_PROJECT_NAME}-artifact-export"
    if cleanup_step artifact-export-create "$helper" docker create --name "$helper" --label "com.docker.compose.project=$COMPOSE_PROJECT_NAME" "${CI_DOCKER_LABELS[@]}" \
      --mount "type=volume,source=$artifact_volume,target=/artifacts" \
      --entrypoint /bin/true "${COMPOSE_PROJECT_NAME}-test" >/dev/null; then
      mkdir -p "$TEST_ARTIFACT_DIR/container"
      cleanup_step artifact-copy "$helper" docker cp "$helper:/artifacts/." "$TEST_ARTIFACT_DIR/container/" || cleanup_status=1
      cleanup_step artifact-helper-remove "$helper" docker container rm "$helper" >/dev/null || cleanup_status=1
    else cleanup_status=1; fi
  fi
  if ! cleanup_step compose-down "$COMPOSE_PROJECT_NAME" "${compose[@]}" down --remove-orphans --volumes --timeout 10; then cleanup_status=1; fi
  ./scripts/testing/remove-images.sh "$COMPOSE_PROJECT_NAME" || cleanup_status=1
  local resources
  for kind in container network volume; do
    list_options=(-q)
    if [[ "$kind" == container ]]; then list_options=(-a -q); fi
    resources=$(cleanup_step resource-list "$COMPOSE_PROJECT_NAME/$kind" docker "$kind" ls "${list_options[@]}" --filter "label=com.docker.compose.project=${COMPOSE_PROJECT_NAME}") || cleanup_status=1
    if [[ -n "$resources" ]]; then echo "Cleanup failed: project $COMPOSE_PROJECT_NAME retains $kind resources" >&2; cleanup_status=1; fi
  done
  if [[ "$status" -eq 0 && "$cleanup_status" -ne 0 ]]; then status=1; fi
  if [[ "$source_dirty" == false ]]; then
    if source_status=$(git status --porcelain --untracked-files=normal) && source_ignored=$(ignored_source_inputs) && final_revision=$(git rev-parse HEAD); then
      if [[ -n "$source_status$source_ignored" || "$final_revision" != "$tested_revision" ]]; then source_dirty=true; fi
    else source_dirty=null; fi
  fi
  printf '{"revision":"%s","task":"%s","exit_code":%s,"cleanup_exit_code":%s,"duration_seconds":%s,"source_dirty":%s}\n' "$tested_revision" "$task" "$status" "$cleanup_status" "$(($(date +%s) - started))" "$source_dirty" > "$TEST_ARTIFACT_DIR/result.json"
  unset DB_PASSWORD MARIADB_ROOT_PASSWORD APP_KEY
  exit "$status"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
for kind in container network volume; do
    list_options=(-q)
    if [[ "$kind" == container ]]; then list_options=(-a -q); fi
  existing=$(docker "$kind" ls "${list_options[@]}" --filter "label=com.docker.compose.project=${COMPOSE_PROJECT_NAME}")
  if [[ -n "$existing" ]]; then
    trap - EXIT INT TERM
    echo "Refusing to reuse existing project $COMPOSE_PROJECT_NAME" >&2
    exit 1
  fi
done
if [[ -n ${CI_RESOURCE_REGISTRY:-} ]]; then
  printf '%s\n' "$COMPOSE_PROJECT_NAME" >> "$CI_RESOURCE_REGISTRY"
fi
printf 'Source revision %s\n' "$tested_revision"
printf 'Task %s uses disposable project %s\n' "$task" "$COMPOSE_PROJECT_NAME"
"${compose[@]}" build test 2>&1 | tee "$TEST_ARTIFACT_DIR/build.log"
if [[ "$task" == browser ]]; then
  "${compose[@]}" run --rm --no-deps -T test vendor/bin/phpunit tests/Unit/TestDatabaseGuardTest.php --log-junit /artifacts/guard-junit.xml 2>&1 | tee "$TEST_ARTIFACT_DIR/guard.log"
  "${compose[@]}" build browser > "$TEST_ARTIFACT_DIR/browser-build.log" 2>&1 &
  browser_build_pid=$!
  "${compose[@]}" up -d --wait --wait-timeout 60 database
  "${compose[@]}" up -d --wait --wait-timeout 90 web > "$TEST_ARTIFACT_DIR/web-up.log" 2>&1 &
  web_up_pid=$!
  "${compose[@]}" run --rm --no-deps -T test artisan migrate --force
  "${compose[@]}" run --rm --no-deps -T test tests/Fixtures/browser-seed.php --onboarding
  web_up_status=0
  wait "$web_up_pid" || web_up_status=$?
  web_up_pid=
  cat "$TEST_ARTIFACT_DIR/web-up.log" >&2
  (( web_up_status == 0 )) || exit "$web_up_status"
  browser_build_status=0
  wait "$browser_build_pid" || browser_build_status=$?
  browser_build_pid=
  cat "$TEST_ARTIFACT_DIR/browser-build.log" | tee -a "$TEST_ARTIFACT_DIR/build.log"
  (( browser_build_status == 0 )) || exit "$browser_build_status"
  "${compose[@]}" run --rm --no-deps -T browser npm run test:browser -- "$@"
  exit $?
fi
case "$task" in
  database|test|application)
    # Guards must pass without a database before provisioning any service.
    "${compose[@]}" run --rm --no-deps -T test vendor/bin/phpunit tests/Unit/TestDatabaseGuardTest.php --log-junit /artifacts/guard-junit.xml 2>&1 | tee "$TEST_ARTIFACT_DIR/guard.log"
    if [[ "$task" == database && "${CI_FLEET_TASK:-}" == database && "${CI_FLEET_SHARD_TOTAL:-1}" != 1 ]]; then
      (
        "${compose[@]}" run --rm --no-deps -T test vendor/bin/phpunit --testsuite Database --list-tests-xml /artifacts/database-inventory.xml > "$TEST_ARTIFACT_DIR/inventory.log" 2>&1
        "${compose[@]}" run --rm --no-deps -T test scripts/testing/database-shard.php /artifacts/database-inventory.xml "$CI_FLEET_SHARD_INDEX" "$CI_FLEET_SHARD_TOTAL" /artifacts/database-selection.json > "$TEST_ARTIFACT_DIR/selection.filter" 2> "$TEST_ARTIFACT_DIR/selection.stderr.log"
      ) &
      inventory_pid=$!
    fi
    "${compose[@]}" up -d --wait --wait-timeout 60 database
    ;;
esac
if [[ "$task" == quality ]]; then
  for check in format syntax policy; do
    case "$check" in
      format) command=(vendor/bin/pint --test --format=json);;
      syntax) command=(scripts/testing/syntax.php);;
      policy) command=(scripts/testing/policy.php);;
    esac
    status=0
    "${compose[@]}" run --rm --no-deps -T test "${command[@]}" > "$TEST_ARTIFACT_DIR/$check.stdout.log" 2> "$TEST_ARTIFACT_DIR/$check.stderr.log" || status=$?
    tee -a "$TEST_ARTIFACT_DIR/output.log" < "$TEST_ARTIFACT_DIR/$check.stdout.log"
    cat "$TEST_ARTIFACT_DIR/$check.stderr.log" >&2
    printf '{"exit_code":%s}\n' "$status" > "$TEST_ARTIFACT_DIR/$check.result.json"
    (( status == 0 )) || exit "$status"
  done
  exit 0
fi
case "$task" in
  application) command=(vendor/bin/phpunit --testsuite "Unit,Feature" --log-junit /artifacts/junit.xml);;
  unit) command=(vendor/bin/phpunit --testsuite Unit --log-junit /artifacts/junit.xml);;
  health) command=(vendor/bin/phpunit --filter HealthTest --log-junit /artifacts/junit.xml);;
  test) command=(vendor/bin/phpunit --log-junit /artifacts/junit.xml);;
  database) command=(vendor/bin/phpunit --testsuite Database --debug --log-junit /artifacts/junit.xml);;
  format) command=(vendor/bin/pint --test --format=json);;
  analyse) command=(vendor/bin/phpstan analyse --no-progress --error-format=json);;
  syntax) command=(scripts/testing/syntax.php);;
  policy) command=(scripts/testing/policy.php);;
  security) command=(/usr/bin/composer audit --locked --format=json);;
esac
if [[ -n ${inventory_pid:-} ]]; then
  inventory_status=0
  wait "$inventory_pid" || inventory_status=$?
  inventory_pid=
  (( inventory_status == 0 )) || exit "$inventory_status"
  filter=$(cat "$TEST_ARTIFACT_DIR/selection.filter")
  command+=(--filter "$filter")
fi
service=test
if [[ "$task" == security ]]; then service=audit; fi
"${compose[@]}" run --rm --no-deps -T "$service" "${command[@]}" "$@" 2> "$TEST_ARTIFACT_DIR/command.stderr.log" | tee "$TEST_ARTIFACT_DIR/output.log"
if [[ -n ${TEST_READY_MARKER:-} ]]; then
  printf '0\n' > "$TEST_READY_MARKER"
fi
