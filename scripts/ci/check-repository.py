#!/usr/bin/env python3
import json
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
PIN = "d0398a831126594bd305a2cce39f1ce99841a84d"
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
    "compose.ci.yaml", ".dockerignore",
    "Dockerfile.ci", ".github/workflows/ci-fleet-experimental.yml",
]

errors = []
for rel in REQUIRED:
    if not (ROOT / rel).is_file():
        errors.append(f"missing required file: {rel}")

try:
    plan = json.loads((ROOT / "scripts/ci/plan.json").read_text())
    expected_task = {"id": "repository-contract", "groups": ["fast", "full"], "shards": 1, "estimated_minutes_per_shard": 2}
    if plan.get("schema_version") != 1 or plan.get("target_wall_clock_minutes") != 5 or plan.get("max_job_minutes") != 5:
        errors.append("plan must use schema v1 and the five-minute scheduling objective")
    if not 1 <= plan.get("shard_target_minutes", 0) <= 4:
        errors.append("plan shard target must be between one and four minutes")
    if plan.get("tasks") != [expected_task]:
        errors.append("planning-stage plan must contain only repository-contract 1/1")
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
for required in ["!scripts/ci/**", "!docs/**", "!FEATURES.md", "!.github/workflows/ci-fleet-experimental.yml"]:
    if required not in dockerignore:
        errors.append(f".dockerignore missing: {required}")

workflow = (ROOT / ".github/workflows/ci-fleet-experimental.yml").read_text()
for required in [
    "workflow_dispatch:", "permissions:", "contents: read", "runs-on: ubuntu-latest",
    f"actions/checkout@{CHECKOUT}", f"RandomDevelopment/ci-fleet/.github/actions/plan@{PIN}",
    "matrix: ${{ fromJSON(needs.plan.outputs.matrix) }}", "runs-on: [self-hosted, linux, x64, ci-fleet-experimental]",
]:
    if required not in workflow:
        errors.append(f"workflow missing: {required}")
for forbidden in ["nickfost/ci-fleet-plan-action", "upload-artifact", "download-artifact", "max-parallel", "pull_request:", "push:", "docker-ci"]:
    if forbidden in workflow:
        errors.append(f"workflow contains forbidden text: {forbidden}")

compose = (ROOT / "compose.ci.yaml").read_text().lower()
for forbidden in ["ports:", "container_name:", "network_mode: host", "postgres", "database:", "secrets:", "external:"]:
    if forbidden in compose:
        errors.append(f"compose contains forbidden text: {forbidden}")

Dockerfile = (ROOT / "Dockerfile.ci").read_text()
for required in ["@sha256:", "COPY .dockerignore /workspace/.dockerignore", "COPY docs /workspace/docs", "COPY .github/workflows/ci-fleet-experimental.yml", "USER 65534:65534"]:
    if required not in Dockerfile:
        errors.append(f"Dockerfile missing: {required}")

runner = (ROOT / "scripts/ci/run.sh").read_text()
for required in ["fast|full", "COMPOSE_PROJECT_NAME", "trap cleanup EXIT INT TERM", "down --remove-orphans --volumes", "cut -c1-63", "tr '[:upper:]' '[:lower:]'"]:
    if required not in runner:
        errors.append(f"run.sh missing: {required}")
for forbidden in ["docker system prune", "container_name", "network_mode: host"]:
    if forbidden in runner:
        errors.append(f"run.sh contains forbidden text: {forbidden}")

if errors:
    print("Repository contract validation failed:", file=sys.stderr)
    for error in errors:
        print(f"- {error}", file=sys.stderr)
    raise SystemExit(1)
print("repository-contract: all validations passed")
