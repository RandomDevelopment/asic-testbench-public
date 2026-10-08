#!/usr/bin/env bash
set -Eeuo pipefail
cd "$(dirname "$0")/../.."
task=${1:-test}
shift || true
case "$task" in
  unit|health|test|database|format|analyse|syntax|policy|security) ;;
  *) echo 'usage: scripts/testing/run.sh <unit|health|test|database|format|analyse|syntax|policy|security> [PHPUnit arguments]' >&2; exit 64;;
esac
run_token=$(od -An -N6 -tx1 /dev/urandom | tr -d ' \n')
export TEST_RUN_TOKEN=$run_token
export DB_DATABASE="tbtest${run_token}" DB_USERNAME="tbtest${run_token}"
export DB_PASSWORD=$(od -An -N24 -tx1 /dev/urandom | tr -d ' \n')
export MARIADB_ROOT_PASSWORD=$(od -An -N24 -tx1 /dev/urandom | tr -d ' \n')
export APP_KEY="base64:$(head -c32 /dev/urandom | base64 -w0)"
identity="${GITHUB_REPOSITORY:-local/asic-testbench}-${GITHUB_RUN_ID:-local}-${GITHUB_RUN_ATTEMPT:-1}-${task}"
identity=$(printf '%s' "$identity" | tr '[:upper:]' '[:lower:]' | tr -cs 'a-z0-9-' '-' | cut -c1-42)
export COMPOSE_PROJECT_NAME="test-${identity}-${run_token}"
compose=(docker compose --env-file /dev/null -f compose.test.yaml)
cleanup() {
  local status=$?
  trap - EXIT INT TERM
  if ! "${compose[@]}" down --remove-orphans --volumes --rmi local --timeout 10; then status=1; fi
  local resources
  for kind in container network volume; do
    list_options=(-q)
    if [[ "$kind" == container ]]; then list_options=(-a -q); fi
    resources=$(docker "$kind" ls "${list_options[@]}" --filter "label=com.docker.compose.project=${COMPOSE_PROJECT_NAME}") || status=1
    if [[ -n "$resources" ]]; then echo "Cleanup failed: project $COMPOSE_PROJECT_NAME retains $kind resources" >&2; status=1; fi
  done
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
printf 'Source revision %s\n' "$(git rev-parse HEAD)"
printf 'Task %s uses disposable project %s\n' "$task" "$COMPOSE_PROJECT_NAME"
"${compose[@]}" build test
case "$task" in
  database|test)
    # Guards must pass without a database before provisioning any service.
    "${compose[@]}" run --rm --no-deps -T test vendor/bin/phpunit --testsuite Unit
    "${compose[@]}" up -d --wait --wait-timeout 60 database
    ;;
esac
case "$task" in
  unit) command=(vendor/bin/phpunit --testsuite Unit);;
  health) command=(vendor/bin/phpunit --filter HealthTest);;
  test) command=(vendor/bin/phpunit);;
  database) command=(vendor/bin/phpunit --testsuite Database);;
  format) command=(vendor/bin/pint --test);;
  analyse) command=(vendor/bin/phpstan analyse --no-progress);;
  syntax) command=(scripts/testing/syntax.php);;
  policy) command=(scripts/testing/policy.php);;
  security) command=(/usr/local/bin/composer audit --locked --format=json);;
esac
service=test
if [[ "$task" == security ]]; then service=audit; fi
"${compose[@]}" run --rm --no-deps -T "$service" "${command[@]}" "$@"
