#!/usr/bin/env python3
import contextlib
import io
import json
import os
import re
import runpy
import subprocess
import tempfile
from pathlib import Path
from unittest.mock import patch

ROOT = Path(__file__).resolve().parents[2]
WORKFLOW = ROOT / ".github/workflows/ci-fleet-experimental.yml"
PIN = "d0398a831126594bd305a2cce39f1ce99841a84d"
CHECKOUT = "9c091bb21b7c1c1d1991bb908d89e4e9dddfe3e0"

workflow = WORKFLOW.read_text()
assert f"RandomDevelopment/ci-fleet/.github/actions/plan@{PIN}" in workflow
assert f"actions/checkout@{CHECKOUT}" in workflow
assert "runs-on: ubuntu-latest" in workflow
assert "matrix: ${{ fromJSON(needs.plan.outputs.matrix) }}" in workflow
assert [line.strip() for line in workflow.splitlines() if line.strip().startswith("runs-on:")] == [
    "runs-on: ubuntu-latest", "runs-on: docker-ci",
], "scale-set routing must request docker-ci alone"
assert "runs-on: [self-hosted, linux, x64, ci-fleet-experimental]" not in workflow
assert "nickfost/ci-fleet-plan-action" not in workflow
assert "upload-artifact" not in workflow
assert "download-artifact" not in workflow
assert "pull_request:" not in workflow and "push:" not in workflow

plan = json.loads((ROOT / "scripts/ci/plan.json").read_text())
assert plan["target_wall_clock_minutes"] == 5
assert plan["max_job_minutes"] == 5
assert plan["shard_target_minutes"] <= 4
assert plan["tasks"] == [{
    "id": "repository-contract",
    "groups": ["fast", "full"],
    "shards": 2,
    "estimated_minutes_per_shard": 2,
}]

schema = json.loads((ROOT / "scripts/ci/plan.schema.json").read_text())
assert schema["additionalProperties"] is False
assert schema["properties"]["target_wall_clock_minutes"] == {"const": 5}
assert schema["properties"]["max_job_minutes"] == {"const": 5}
assert schema["properties"]["shard_target_minutes"]["maximum"] == 4
assert schema["properties"]["tasks"]["items"]["additionalProperties"] is False

Dockerfile = (ROOT / "Dockerfile.ci").read_text()
adr_inputs = {
    "ADR validator COPY": "COPY scripts/validate-adrs.py /workspace/scripts/validate-adrs.py" in Dockerfile.splitlines(),
    "ADR validator build context": "!scripts/validate-adrs.py" in (ROOT / ".dockerignore").read_text().splitlines(),
}
missing_adr_inputs = [name for name, present in adr_inputs.items() if not present]
assert not missing_adr_inputs, f"CI image cannot run ADR regressions: {missing_adr_inputs}"

assert "COPY docs /workspace/docs" in Dockerfile
assert "COPY .github/workflows/ci-fleet-experimental.yml" in Dockerfile
assert "COPY scripts/ci/test-contract.py" in Dockerfile
assert "COPY tests /workspace/tests" in Dockerfile
assert "COPY README.md REPORT.md" in Dockerfile

validator = (ROOT / "scripts/ci/check-repository.py").read_text()
assert "scripts/ci/test-contract.py" in validator
assert "tests/scripts/validate-fixtures.py" in validator
assert "tests/test_fixture_corpus.py" in validator
assert "tests/test_validate_fixtures.py" not in validator
assert "scripts/ci/run-tests.py" in validator
assert "loader.discover" in (ROOT / "scripts/ci/run-tests.py").read_text()
assert "subprocess.run" in validator
for unsafe in [
    "pull_request_target:", "schedule:", "repository_dispatch:", "workflow_call:",
    "privileged:", "devices:", "cap_add:", "/var/run/docker.sock", "pid: host", "ipc: host",
]:
    assert unsafe in validator, f"validator must reject {unsafe}"
assert "@sha256:" in Dockerfile

# GitHub matches every requested label; the scale set advertises only docker-ci.
read_text = Path.read_text
for labels in (
    "[self-hosted, linux, x64, docker-ci]",
    "[docker-ci, linux]",
    "[docker-ci, x64]",
    "[docker-ci, self-hosted]",
    "[docker-ci, unexpected]",
):
    invalid_workflow = workflow.replace("runs-on: docker-ci", f"runs-on: {labels}")
    def read_with_invalid_routing(path, *args, **kwargs):
        return invalid_workflow if path == WORKFLOW else read_text(path, *args, **kwargs)

    output = io.StringIO()
    with patch.object(Path, "read_text", read_with_invalid_routing), \
            patch("subprocess.run", side_effect=AssertionError("extra labels reached task execution")) as run, contextlib.redirect_stderr(output):
        try:
            runpy.run_path(str(ROOT / "scripts/ci/check-repository.py"))
        except SystemExit as exc:
            assert exc.code == 1
        else:
            raise AssertionError(f"validator accepted extra scale-set labels: {labels}")
        run.assert_not_called()
    assert "workflow runners must be exactly ubuntu-latest and docker-ci" in output.getvalue()

dockerignore = (ROOT / ".dockerignore").read_text()
assert dockerignore.splitlines()[0].strip() == "*", "Docker context must deny by default"
assert "previous-work" not in dockerignore, "Archived content must remain denied by the default rule"
assert "!scripts/ci/**" in dockerignore
assert "!tests/**" in dockerignore
assert "!.github/workflows/ci-fleet-experimental.yml" in dockerignore
assert "!FEATURES.md" in dockerignore
assert "!REPORT.md" in dockerignore

readme = (ROOT / "README.md").read_text()
assert "git revert <merge-commit-for-this-pr>" in readme
assert "git rm .dockerignore" not in readme

report = (ROOT / "REPORT.md").read_text()
assert "python3 -m unittest discover -s tests -v" in report
assert "tests.test_validate_fixtures" not in report

runner = (ROOT / "scripts/ci/run.sh").read_text()
assert "python3" not in runner, "run.sh must not require a host project runtime"

with tempfile.TemporaryDirectory() as tmp:
    tmpdir = Path(tmp)
    fake = tmpdir / "docker"
    log = tmpdir / "docker.log"
    argv_log = tmpdir / "docker-argv.log"
    fake.write_text("#!/bin/sh\nprintf '%s\n' \"$COMPOSE_PROJECT_NAME\" >> \"$CI_FAKE_DOCKER_LOG\"\nprintf '%s\n' \"$*\" >> \"$CI_FAKE_DOCKER_ARGV_LOG\"\nexit 0\n")
    fake.chmod(0o755)
    env = os.environ.copy()
    env.update({
        "PATH": f"{tmpdir}:{env['PATH']}",
        "CI_FAKE_DOCKER_LOG": str(log),
        "CI_FAKE_DOCKER_ARGV_LOG": str(argv_log),
        "GITHUB_REPOSITORY": "RandomDevelopment/asic-testbench",
        "GITHUB_RUN_ID": "123456789012345678901234567890",
        "GITHUB_RUN_ATTEMPT": "12",
    })
    for args in (
        ["fast"],
        ["full"],
        ["repository-contract", "--shard", "1/2"],
    ):
        subprocess.run(
            [str(ROOT / "scripts/ci/run.sh"), *args],
            cwd=ROOT,
            env=env,
            check=True,
            stdout=subprocess.PIPE,
            stderr=subprocess.PIPE,
            text=True,
        )
    invocations = argv_log.read_text().splitlines()
    runs = [line for line in invocations if "run --rm test" in line]
    assert len(runs) == 5, runs
    assert sum(line.endswith("--shard 1/2") for line in runs) == 3, runs
    assert sum(line.endswith("--shard 2/2") for line in runs) == 2, runs
    assert sum("down --remove-orphans --volumes" in line for line in invocations) == 5
    names = [line for line in log.read_text().splitlines() if line]
    assert names
    assert len(set(names)) == 2, "each shard must have its own Compose project"
    for name in names:
        assert len(name) <= 63
        assert re.fullmatch(r"[a-z0-9][a-z0-9_-]*", name), name
        assert name.endswith(("1of2", "2of2")), name
    for args in (
        ["repository-contract", "--shard", "1/1"],
        ["repository-contract", "--shard", "3/2"],
        ["repository-contract", "--shard", "1/3"],
        ["repository-contract", "--shard", "0/2"],
        ["repository-contract", "--shard", "1/2", "extra"],
        ["unknown"],
    ):
        before = log.read_text()
        invalid = subprocess.run([str(ROOT / "scripts/ci/run.sh"), *args],
                                 cwd=ROOT, env=env, capture_output=True)
        assert invalid.returncode == 64, args
        assert log.read_text() == before, "invalid arguments must not invoke Docker"

print("asic-ci-contract-regression-test: all assertions passed")
