#!/usr/bin/env python3
import argparse
import json
import subprocess
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
parser = argparse.ArgumentParser()
parser.add_argument('--shard')
args = parser.parse_args()
PIN = "02b7f53cf2197c6162aa29cc2eed13677d12b459"
CHECKOUT = "9c091bb21b7c1c1d1991bb908d89e4e9dddfe3e0"
REQUIRED = [
    "README.md", "MANIFESTO.md", "FEATURES.md", "ROADMAP.md", "PROJECT_SPEC.md", "THIRD_PARTY.md",
    "docs/operations/current-workflow.md",
    "docs/architecture/configuration-profiles.md",
    "docs/architecture/migration-decisions.md",
    "docs/migration/previous-work-inventory.md",
    "docs/migration/replay-fixture-plan.md",
    "docs/migration/legacy-script-catalog.md",
    "docs/migration/legacy-miner-testing-lessons.md",
    "scripts/ci/plan.json", "scripts/ci/plan.schema.json", "scripts/ci/run.sh",
    "scripts/ci/test-contract.py", "scripts/ci/gate.py", "scripts/ci/selection.py", "scripts/ci/cleanup-repository.sh",
    "tests/scripts/validate-fixtures.py",
    "tests/fixtures/scripts/validate-fixtures.py",
    "tests/fixtures/schema.json",
    "tests/fixtures/manifest.json",
    "tests/test_fixture_corpus.py",
    "compose.ci.yaml", ".dockerignore",
    "Dockerfile.ci", ".github/workflows/ci-fleet-experimental.yml",
]

errors = []

def top_level_block(text: str, header: str) -> list[str]:
    lines = text.splitlines()
    try:
        start = lines.index(header)
    except ValueError:
        return []
    block = [header]
    for line in lines[start + 1:]:
        if line and not line.startswith(" "):
            break
        if line.strip():
            block.append(line.rstrip())
    return block

for rel in REQUIRED:
    if not (ROOT / rel).is_file():
        errors.append(f"missing required file: {rel}")

try:
    plan = json.loads((ROOT / "scripts/ci/plan.json").read_text())
    expected_counts = {'repository-contract': 8, 'application': 1, 'database': 30, 'quality': 1, 'analyse': 1, 'security': 1, 'browser': 5, 'containers': 4, 'lifecycle': 3}
    if plan.get("schema_version") != 1 or plan.get("target_wall_clock_minutes") != 5 or plan.get("max_job_minutes") != 5:
        errors.append("plan must use schema v1 and the five-minute scheduling objective")
    if not 1 <= plan.get("shard_target_minutes", 0) <= 4:
        errors.append("plan shard target must be between one and four minutes")
    if {task['id']: task['shards'] for task in plan.get('tasks', [])} != expected_counts:
        errors.append('plan task counts do not match canonical commands')
except (OSError, json.JSONDecodeError) as exc:
    errors.append(f"invalid plan.json: {exc}")

try:
    schema = json.loads((ROOT / "scripts/ci/plan.schema.json").read_text())
    if schema.get("additionalProperties") is not False:
        errors.append("plan schema must reject additional properties")
    if schema.get("properties", {}).get("target_wall_clock_minutes") != {"const": 5}:
        errors.append("plan schema must require five-minute wall clock")
except (OSError, json.JSONDecodeError) as exc:
    errors.append(f"invalid plan.schema.json: {exc}")

dockerignore = (ROOT / ".dockerignore").read_text().splitlines()
if not dockerignore or dockerignore[0].strip() != "*":
    errors.append(".dockerignore must deny the build context by default")
for required in [
    "!scripts/ci/**",
    "!tests/**",
    "!docs/**",
    "!FEATURES.md",
    "!.github/workflows/ci-fleet-experimental.yml",
]:
    if required not in dockerignore:
        errors.append(f".dockerignore missing: {required}")

workflow = (ROOT / ".github/workflows/ci-fleet-experimental.yml").read_text()
if [line.strip() for line in workflow.splitlines() if line.strip().startswith("runs-on:")] != [
    "runs-on: docker-ci", "runs-on: docker-ci", "runs-on: docker-ci",
    "runs-on: ${{ github.event_name == 'pull_request' && "
    "github.event.pull_request.head.repo.full_name != github.repository && "
    "'ubuntu-latest' || 'docker-ci' }}",
]:
    errors.append("workflow runners must request docker-ci alone except hosted fork rejection")
if top_level_block(workflow, "on:") != ["on:", "  workflow_dispatch:", "  schedule:", "    - cron: '17 5 * * 1'", "  pull_request:", "    types: [opened, reopened, synchronize, edited]", "  push:", "    branches: [main]"]:
    errors.append("workflow must validate dispatched runs, eligible PR heads and exact main pushes")
if top_level_block(workflow, "permissions:") != ["permissions:", "  contents: read"]:
    errors.append("workflow permissions must be exactly contents: read")
for required in [
    "workflow_dispatch:", "permissions:", "contents: read", "runs-on: docker-ci",
    f"actions/checkout@{CHECKOUT}", f"RandomDevelopment/ci-fleet/.github/actions/plan@{PIN}",
    "matrix: ${{ fromJSON(needs.plan.outputs.matrix) }}",
]:
    if required not in workflow:
        errors.append(f"workflow missing: {required}")
for forbidden in [
    "nickfost/ci-fleet-plan-action", "max-parallel",
    "actions/upload-artifact", "actions/download-artifact",
    "pull_request_target:", "repository_dispatch:", "workflow_call:",
    "runs-on: [self-hosted, linux, x64, ci-fleet-experimental]",
]:
    if forbidden in workflow:
        errors.append(f"workflow contains forbidden text: {forbidden}")

compose = (ROOT / "compose.ci.yaml").read_text().lower()
for forbidden in [
    "ports:", "container_name:", "network_mode: host", "postgres", "database:", "secrets:", "external:",
    "privileged:", "devices:", "cap_add:", "/var/run/docker.sock", "pid: host", "ipc: host", "volumes:",
]:
    if forbidden in compose:
        errors.append(f"compose contains forbidden text: {forbidden}")

Dockerfile = (ROOT / "Dockerfile.ci").read_text()
for required in [
    "@sha256:",
    "COPY .dockerignore /workspace/.dockerignore",
    "COPY docs /workspace/docs",
    "COPY tests /workspace/tests",
    "COPY .github /workspace/.github",
    "COPY scripts/ci /workspace/scripts/ci",
    "USER 65534:65534",
]:
    if required not in Dockerfile:
        errors.append(f"Dockerfile missing: {required}")

runner = (ROOT / "scripts/ci/run.sh").read_text()
for required in ["fast|full", "COMPOSE_PROJECT_NAME", "trap cleanup EXIT", "./scripts/ci/cleanup-repository.sh", "source ./scripts/testing/identity.sh", "set_ci_identity ci"]:
    if required not in runner:
        errors.append(f"run.sh missing: {required}")
for forbidden in ["docker system prune", "container_name", "network_mode: host"]:
    if forbidden in runner:
        errors.append(f"run.sh contains forbidden text: {forbidden}")
cleanup_path = ROOT / "scripts/ci/cleanup-repository.sh"
if not cleanup_path.is_file() or "down --remove-orphans --volumes" not in cleanup_path.read_text():
    errors.append("repository cleanup helper must tear down owned resources")

if errors:
    print("Repository contract validation failed:", file=sys.stderr)
    for error in errors:
        print(f"- {error}", file=sys.stderr)
    raise SystemExit(1)

if not args.shard or args.shard.startswith('1/'):
    print("repository-contract: running contract regressions", flush=True)
    regression = subprocess.run(
        [sys.executable, str(ROOT / "scripts/ci/test-contract.py")],
        cwd=ROOT,
        text=True,
        stdout=subprocess.PIPE,
        stderr=subprocess.PIPE,
    )
    if regression.returncode != 0:
        sys.stdout.write(regression.stdout)
        sys.stderr.write(regression.stderr)
        raise SystemExit(regression.returncode)
    sys.stdout.write(regression.stdout)
fixture_commands = (
    (
        [sys.executable, str(ROOT / "tests/scripts/validate-fixtures.py")],
        "fixture-validator",
    ),
    (
        [
            sys.executable,
            str(ROOT / 'scripts/ci/run-tests.py'),
            *(['--shard', args.shard] if args.shard else []),
        ],
        "fixture-regression-suite",
    ),
)
for command, label in fixture_commands:
    if label == "fixture-validator" and args.shard and not args.shard.startswith("1/"):
        continue
    print(f"repository-contract: running {label}", flush=True)
    completed = subprocess.run(
        command,
        cwd=ROOT,
        text=True,
        stdout=subprocess.PIPE,
        stderr=subprocess.PIPE,
    )
    sys.stdout.write(completed.stdout)
    # Docker multiplexes streams; keep diagnostics out of the middle of inventory JSON.
    sys.stdout.write(completed.stderr)
    if completed.returncode != 0:
        print(f"{label}: failed", file=sys.stderr)
        raise SystemExit(completed.returncode)
    print(f"{label}: passed")

print("repository-contract: all validations passed")
