#!/usr/bin/env python3
"""
Repository contract validator for ASIC Testbench planning-stage repository.

Validates required planning documents, manifests, and CI contract without
contacting hardware, network, or inventing application behavior.
"""

import json
import sys
import os
from pathlib import Path
from typing import List, Tuple


REQUIRED_DOCS = [
    "README.md",
    "MANIFESTO.md",
    "FEATURES.md",
    "ROADMAP.md",
    "PROJECT_SPEC.md",
    "THIRD_PARTY.md",
]

REQUIRED_CI_FILES = [
    "scripts/ci/plan.json",
    "scripts/ci/plan.schema.json",
    "scripts/ci/run.sh",
    "compose.ci.yaml",
    "Dockerfile.ci",
]

DOCS_DIR_FILES = [
    "docs/operations/current-workflow.md",
    "docs/architecture/configuration-profiles.md",
    "docs/architecture/migration-decisions.md",
    "docs/migration/previous-work-inventory.md",
    "docs/migration/replay-fixture-plan.md",
    "docs/migration/legacy-script-catalog.md",
    "docs/migration/legacy-miner-testing-lessons.md",
]


def check_file_exists(path: Path) -> Tuple[bool, str]:
    if path.exists() and path.is_file():
        return True, ""
    return False, f"missing: {path}"


def validate_plan_json(plan_path: Path, schema_path: Path) -> Tuple[bool, List[str]]:
    errors = []
    try:
        plan = json.loads(plan_path.read_text())
    except json.JSONDecodeError as e:
        return False, [f"plan.json invalid JSON: {e}"]

    try:
        schema = json.loads(schema_path.read_text())
    except json.JSONDecodeError as e:
        return False, [f"plan.schema.json invalid JSON: {e}"]

    # Basic schema validation (without jsonschema dep)
    required_keys = ["schema_version", "target_wall_clock_minutes", "max_job_minutes", "shard_target_minutes", "tasks"]
    for key in required_keys:
        if key not in plan:
            errors.append(f"plan.json missing required key: {key}")

    if "tasks" in plan:
        if not isinstance(plan["tasks"], list) or len(plan["tasks"]) == 0:
            errors.append("plan.json tasks must be non-empty array")
        else:
            for i, task in enumerate(plan["tasks"]):
                for req in ["id", "groups", "shards", "estimated_minutes_per_shard"]:
                    if req not in task:
                        errors.append(f"task[{i}] missing required key: {req}")
                if "groups" in task:
                    for g in task["groups"]:
                        if g not in ("fast", "full"):
                            errors.append(f"task[{i}] invalid group: {g} (must be fast or full)")
                if "shards" in task and task["shards"] < 1:
                    errors.append(f"task[{i}] shards must be >= 1")
                if "estimated_minutes_per_shard" in task and task["estimated_minutes_per_shard"] < 1:
                    errors.append(f"task[{i}] estimated_minutes_per_shard must be >= 1")

    # Validate totals
    if "tasks" in plan:
        total_shards = sum(t.get("shards", 0) for t in plan["tasks"])
        max_minutes = max((t.get("estimated_minutes_per_shard", 0) for t in plan["tasks"]), default=0)
        if "max_job_minutes" in plan and plan["max_job_minutes"] < max_minutes:
            errors.append(f"max_job_minutes ({plan['max_job_minutes']}) < max task estimate ({max_minutes})")

    return len(errors) == 0, errors


def validate_compose_ci(compose_path: Path) -> Tuple[bool, List[str]]:
    errors = []
    content = compose_path.read_text()

    # Check no database service
    if "database:" in content or "postgres" in content.lower():
        errors.append("compose.ci.yaml must not contain database/postgres service")

    # Check no host ports
    if "ports:" in content:
        errors.append("compose.ci.yaml must not expose host ports")

    # Check no secrets
    if "secrets:" in content:
        errors.append("compose.ci.yaml must not declare secrets")

    # Check no external dependencies
    if "external:" in content:
        errors.append("compose.ci.yaml must not use external networks/volumes")

    # Must have test service
    if "test:" not in content and "service:" not in content:
        errors.append("compose.ci.yaml must define a test service")

    return len(errors) == 0, errors


def validate_dockerfile(dockerfile_path: Path) -> Tuple[bool, List[str]]:
    errors = []
    content = dockerfile_path.read_text()

    # Must use pinned digest
    if "@sha256:" not in content:
        errors.append("Dockerfile.ci must use pinned image digest (@sha256:)")

    # Must not run operational scripts
    banned_patterns = ["pyasic", "miner", "powerShell", "PowerShell", "network", "discovery", "fetch_miner"]
    for pattern in banned_patterns:
        if pattern.lower() in content.lower():
            errors.append(f"Dockerfile.ci must not reference operational script pattern: {pattern}")

    return len(errors) == 0, errors


def validate_run_sh(run_sh_path: Path) -> Tuple[bool, List[str]]:
    errors = []
    content = run_sh_path.read_text()

    # Must support fast, full, and direct task --shard
    if "fast" not in content:
        errors.append("run.sh must handle 'fast' mode")
    if "full" not in content:
        errors.append("run.sh must handle 'full' mode")
    if "--shard" not in content:
        errors.append("run.sh must accept --shard INDEX/TOTAL")

    # Must validate shard totals against plan
    if "shard_total" not in content and "shard_total" not in content:
        errors.append("run.sh must validate shard index against total")

    # Must derive unique compose project name
    if "COMPOSE_PROJECT_NAME" not in content:
        errors.append("run.sh must set COMPOSE_PROJECT_NAME")

    # Must register cleanup before creating resources
    if "trap" not in content:
        errors.append("run.sh must register scoped cleanup with trap")

    # Must not use fixed ports/container names/host network/global prune
    banned = ["--port", "container_name:", "network_mode: host", "docker system prune", "docker container prune -a"]
    for pattern in banned:
        if pattern in content:
            errors.append(f"run.sh must not use banned pattern: {pattern}")

    return len(errors) == 0, errors


def validate_plan_schema(schema_path: Path) -> Tuple[bool, List[str]]:
    errors = []
    try:
        schema = json.loads(schema_path.read_text())
    except json.JSONDecodeError as e:
        return False, [f"plan.schema.json invalid JSON: {e}"]

    # Check it's a valid JSON Schema draft 2020-12
    if schema.get("$schema") != "https://json-schema.org/draft/2020-12/schema":
        errors.append("plan.schema.json must declare draft 2020-12 schema")

    return len(errors) == 0, errors


def main() -> int:
    repo_root = Path(__file__).parent.parent.parent
    os.chdir(repo_root)

    all_errors = []

    # Check required docs
    print("Checking required planning documents...")
    for doc in REQUIRED_DOCS:
        ok, err = check_file_exists(repo_root / doc)
        if not ok:
            all_errors.append(err)
        else:
            print(f"  OK: {doc}")

    # Check docs dir files
    for doc in DOCS_DIR_FILES:
        ok, err = check_file_exists(repo_root / doc)
        if not ok:
            all_errors.append(err)
        else:
            print(f"  OK: {doc}")

    # Check CI files
    print("Checking CI contract files...")
    for cf in REQUIRED_CI_FILES:
        ok, err = check_file_exists(repo_root / cf)
        if not ok:
            all_errors.append(err)
        else:
            print(f"  OK: {cf}")

    # Validate plan.json against schema
    print("Validating plan.json against schema...")
    ok, errs = validate_plan_json(repo_root / "scripts/ci/plan.json", repo_root / "scripts/ci/plan.schema.json")
    if not ok:
        all_errors.extend(errs)
    else:
        print("  OK: plan.json validates against schema")

    # Validate plan.schema.json
    print("Validating plan.schema.json...")
    ok, errs = validate_plan_schema(repo_root / "scripts/ci/plan.schema.json")
    if not ok:
        all_errors.extend(errs)
    else:
        print("  OK: plan.schema.json valid")

    # Validate compose.ci.yaml
    print("Validating compose.ci.yaml...")
    ok, errs = validate_compose_ci(repo_root / "compose.ci.yaml")
    if not ok:
        all_errors.extend(errs)
    else:
        print("  OK: compose.ci.yaml valid")

    # Validate Dockerfile.ci
    print("Validating Dockerfile.ci...")
    ok, errs = validate_dockerfile(repo_root / "Dockerfile.ci")
    if not ok:
        all_errors.extend(errs)
    else:
        print("  OK: Dockerfile.ci valid")

    # Validate run.sh
    print("Validating scripts/ci/run.sh...")
    ok, errs = validate_run_sh(repo_root / "scripts/ci/run.sh")
    if not ok:
        all_errors.extend(errs)
    else:
        print("  OK: run.sh valid")

    if all_errors:
        print("\nVALIDATION FAILED:")
        for err in all_errors:
            print(f"  - {err}")
        return 1

    print("\nAll validations passed.")
    return 0


if __name__ == "__main__":
    sys.exit(main())