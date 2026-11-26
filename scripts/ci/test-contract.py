#!/usr/bin/env python3
import contextlib
import io
import json
import os
import re
import runpy
import subprocess
import sys
import tempfile
from pathlib import Path
from unittest.mock import patch

ROOT = Path(__file__).resolve().parents[2]
WORKFLOW = ROOT / ".github/workflows/ci-fleet-experimental.yml"
PIN = "02b7f53cf2197c6162aa29cc2eed13677d12b459"
CHECKOUT = "9c091bb21b7c1c1d1991bb908d89e4e9dddfe3e0"

workflow = WORKFLOW.read_text()
assert f"RandomDevelopment/ci-fleet/.github/actions/plan@{PIN}" in workflow
assert f"actions/checkout@{CHECKOUT}" in workflow
assert "runs-on: ubuntu-latest" not in workflow
assert "matrix: ${{ fromJSON(needs.plan.outputs.matrix) }}" in workflow
assert [line.strip() for line in workflow.splitlines() if line.strip().startswith("runs-on:")] == [
    "runs-on: docker-ci", "runs-on: docker-ci", "runs-on: docker-ci",
    "runs-on: ${{ github.event_name == 'pull_request' && "
    "github.event.pull_request.head.repo.full_name != github.repository && "
    "'ubuntu-latest' || 'docker-ci' }}",
], "scale-set routing must request docker-ci alone"
assert "runs-on: [self-hosted, linux, x64, ci-fleet-experimental]" not in workflow
assert "nickfost/ci-fleet-plan-action" not in workflow
assert "actions/upload-artifact" not in workflow
assert "actions/download-artifact" not in workflow
assert "pull_request:" in workflow and "\n  push:\n    branches: [main]\n" in workflow
assert "'Full CI gate'" in workflow
assert "needs: [plan, test]" in workflow
assert "if: ${{ !cancelled() &&" in workflow
assert "if: ${{ always() &&" in workflow
assert "needs: [verify]" in workflow
assert workflow.count("ref: ${{ github.event.pull_request.head.sha || github.sha }}") == 3
assert 'BASE_REVISION: ${{ github.event.pull_request.base.sha || github.sha }}' in workflow
bootstrap_pins = re.findall(r'^\s+approved_revisions="\$approved_revisions ([a-f0-9]{40})"$', workflow, re.M)
assert len(bootstrap_pins) == 3, 'producer and verifier bootstraps must be immutable commits'
gate_guidance = (ROOT / 'docs/development/ci-gate.md').read_text()
assert all(f'`{revision}`' in gate_guidance for revision in bootstrap_pins), 'document actual trust pins'
assert 'git show "$trusted_revision:scripts/ci/gate.py"' in workflow
assert 'git show "$trusted_revision:scripts/ci/plan.json"' in workflow
assert 'cd "$trusted_root"' in workflow
assert workflow.count('git show "$BASE_REVISION:.github/ci-trusted-producers"') == 3
assert (ROOT / '.github/ci-trusted-producers').is_file()
assert workflow.count('proposed_revisions=$(git show "$TESTED_REVISION:.github/ci-trusted-producers")') == 3
assert workflow.count('scripts/ci scripts/testing scripts/validate-adrs.py Dockerfile') == 3
assert '!.github/ci-trusted-producers' in (ROOT / '.dockerignore').read_text().splitlines()

plan = json.loads((ROOT / "scripts/ci/plan.json").read_text())
assert plan["target_wall_clock_minutes"] == 5
assert plan["max_job_minutes"] == 5
assert plan["shard_target_minutes"] <= 4
assert {t['id']: t['shards'] for t in plan['tasks']} == {'repository-contract': 8, 'application': 1, 'database': 30, 'quality': 1, 'analyse': 1, 'security': 1, 'browser': 5, 'containers': 4, 'lifecycle': 3}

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
assert "COPY .github /workspace/.github" in Dockerfile
assert "COPY scripts/ci /workspace/scripts/ci" in Dockerfile
assert "COPY tests /workspace/tests" in Dockerfile
image_contract_files = ("CONTRIBUTING.md", "Dockerfile.ci", "SECURITY.md", "SUPPORT.md")
missing_image_files = [
    path for path in image_contract_files
    if not (ROOT / path).is_file()
]
assert not missing_image_files, f"Dockerfile omits image contract files: {missing_image_files}"

validator = (ROOT / "scripts/ci/check-repository.py").read_text()
assert "scripts/ci/test-contract.py" in validator
assert "tests/scripts/validate-fixtures.py" in validator
assert "tests/test_fixture_corpus.py" in validator
assert "tests/test_validate_fixtures.py" not in validator
assert "scripts/ci/run-tests.py" in validator and "args.shard" in validator
assert "subprocess.run" in validator
for unsafe in [
    "pull_request_target:", "repository_dispatch:", "workflow_call:",
    "privileged:", "devices:", "cap_add:", "/var/run/docker.sock", "pid: host", "ipc: host",
]:
    assert unsafe in validator, f"validator must reject {unsafe}"
assert "@sha256:" in Dockerfile

# GitHub matches every requested label; the scale set advertises only docker-ci.
read_text = Path.read_text
invalid_workflows = [
    workflow.replace("runs-on: docker-ci", f"runs-on: {labels}")
    for labels in (
        "[self-hosted, linux, x64, docker-ci]",
        "[docker-ci, linux]",
        "[docker-ci, x64]",
        "[docker-ci, self-hosted]",
        "[docker-ci, unexpected]",
    )
] + [
    workflow.replace("'ubuntu-latest' || 'docker-ci'", "'docker-ci' || 'ubuntu-latest'"),
    workflow.replace("head.repo.full_name != github.repository", "head.repo.full_name == github.repository"),
]
for invalid_workflow in invalid_workflows:
    def read_with_invalid_routing(path, *args, **kwargs):
        return invalid_workflow if path == WORKFLOW else read_text(path, *args, **kwargs)

    output = io.StringIO()
    with patch.object(Path, "read_text", read_with_invalid_routing), \
            patch("subprocess.run", side_effect=AssertionError("extra labels reached task execution")) as run, contextlib.redirect_stderr(output):
        try:
            with patch.object(sys, 'argv', ['check-repository.py']):
                runpy.run_path(str(ROOT / "scripts/ci/check-repository.py"))
        except SystemExit as exc:
            assert exc.code == 1
        else:
            raise AssertionError("validator accepted invalid runner routing")
        run.assert_not_called()
    assert "workflow runners must request docker-ci alone" in output.getvalue()

dockerignore = (ROOT / ".dockerignore").read_text()
assert dockerignore.splitlines()[0].strip() == "*", "Docker context must deny by default"
assert "previous-work" not in dockerignore, "Archived content must remain denied by the default rule"
assert "!scripts/ci/**" in dockerignore
assert "!tests/**" in dockerignore
assert "!.github/workflows/ci-fleet-experimental.yml" in dockerignore
assert "!.github/ISSUE_TEMPLATE/" in dockerignore
assert "!.github/ISSUE_TEMPLATE/bug_report.md" in dockerignore
assert "!.github/ISSUE_TEMPLATE/compatibility_request.md" in dockerignore
assert "!.github/ISSUE_TEMPLATE/config.yml" in dockerignore
assert "!.github/ISSUE_TEMPLATE/documentation_request.md" in dockerignore
assert "!.github/ISSUE_TEMPLATE/support_request.md" in dockerignore
assert "!.github/pull_request_template.md" in dockerignore
assert "!FEATURES.md" in dockerignore
assert "!REPORT.md" in dockerignore
missing_context_files = [
    path for path in image_contract_files
    if f"!{path}" not in dockerignore.splitlines()
]
assert not missing_context_files, f".dockerignore omits image contract files: {missing_context_files}"

readme = (ROOT / "README.md").read_text()
assert "git revert -m 1 <integration-merge-commit>" in readme
assert "git rm .dockerignore" not in readme
ci_guidance = readme.split("### Local execution", 1)[1].split("### Rollback", 1)[0]
for required_ci_guidance in (
    "current `main` deployment contract",
    "`docker-ci` alone in the `trusted-ci` pool",
    "`rd-delivery-config` authorization",
    "`trusted-private-ci` selected-repository access",
    "separate operator approval",
):
    assert required_ci_guidance in ci_guidance, required_ci_guidance
assert "targets `ci-fleet-experimental`" not in ci_guidance
assert "This historical branch" not in ci_guidance

report = (ROOT / "REPORT.md").read_text()
assert "python3 -m unittest discover -s tests -v" in report
assert "tests.test_validate_fixtures" not in report

repository_url = "https://github.com/RandomDevelopment/asic-testbench/"
bug_template = (ROOT / ".github/ISSUE_TEMPLATE/bug_report.md").read_text()
compatibility_template = (ROOT / ".github/ISSUE_TEMPLATE/compatibility_request.md").read_text()
documentation_template = (ROOT / ".github/ISSUE_TEMPLATE/documentation_request.md").read_text()
support_template = (ROOT / ".github/ISSUE_TEMPLATE/support_request.md").read_text()
pr_template = (ROOT / ".github/pull_request_template.md").read_text()
for template in (
    bug_template, compatibility_template, documentation_template, support_template, pr_template
):
    assert "../../" not in template
    assert all(
        link.startswith(repository_url) for link in re.findall(r"]\(([^)]+)\)", template)
    )
bug_front_matter = bug_template.split("---", 2)[1]
compatibility_front_matter = compatibility_template.split("---", 2)[1]
documentation_front_matter = documentation_template.split("---", 2)[1]
support_front_matter = support_template.split("---", 2)[1]
assert "labels: bug, needs-triage" in bug_front_matter
assert "labels: enhancement, needs-triage" in compatibility_front_matter
assert "labels: documentation, needs-triage" in documentation_front_matter
assert "labels: question, needs-triage" in support_front_matter
assert "labels: support" not in support_front_matter
for template in (bug_template, compatibility_template, documentation_template, support_template):
    assert "reproducible, redacted evidence" in template
    assert "private security reports" in template
    assert f"url: {repository_url}blob/main/SECURITY.md" not in template
    assert f"]({repository_url}blob/main/SECURITY.md)" in template
    assert "raw captures" in template
    assert "private source material" in template

for sensitive_category in (
    "customer data", "pool URLs or workers", "serials", "MAC/IP addresses",
    "private firmware URLs", "authentication material", "tokens", "secrets",
    "report identifiers", "private operational details", "raw captures",
    "private source material",
):
    assert sensitive_category in compatibility_template

issue_config = (ROOT / ".github/ISSUE_TEMPLATE/config.yml").read_text()
assert (ROOT / "SECURITY.md").is_file()
assert "blank_issues_enabled: false" in issue_config
assert f"url: {repository_url}blob/main/SECURITY.md" in issue_config
assert "Do not open a public issue" in issue_config
assert "Do not include secrets." in issue_config

for sensitive_evidence in (
    "credentials", "authentication material", "API keys", "tokens", "passwords", "secrets",
    "connection strings", "private firmware URLs", "device identifiers", "customer data",
    "pool and worker values", "addresses", "private infrastructure details",
):
    assert sensitive_evidence in pr_template
for fixture_field in (
    "## Fixture evidence", "Fixture names:", "Provenance class:",
    "Canonical-hash validation command:", "Canonical-hash validation result:",
    "Second redaction reviewer:", "Second redaction review result:",
):
    assert fixture_field in pr_template
assert "Otherwise write NOT APPLICABLE." in pr_template
assert "synthetic or sanitized-capture" in pr_template
assert "Never attach raw captures or private source material." in pr_template
assert "## Hardware-in-the-loop evidence" in pr_template
assert (
    "Result: <!-- PASS, FAIL, BLOCKED, SAFETY_ATTENTION_REQUIRED, or NOT RUN. -->"
    in pr_template
)
assert "Authorization scope:" in pr_template
assert "Authorization evidence:" in pr_template
assert "Keep this separate from local and hosted CI evidence." in pr_template
assert "This section does not authorize hardware, host, or network access." in pr_template
for required_pr_field in (
    "## Architecture and compatibility", "Architecture boundaries:",
    "Public-contract or compatibility changes:", "## Release-candidate verification",
    "Candidate release or exact source revision:", "Unverified commands or links and reasons:",
    "## Rollback or recovery", "Never bypass exact-target checks or final-pause verification.",
):
    assert required_pr_field in pr_template

assert pr_template.index("Local evidence:") < pr_template.index("Hosted evidence:")
assert pr_template.index("Hosted evidence:") < pr_template.index("## Hardware-in-the-loop evidence")

hil = (ROOT / "docs/operations/hardware-in-the-loop.md").read_text()
for required_hil_rule in (
    "dedicated or sacrificial",
    "isolated",
    "owned, live per-miner and per-slot leases",
    "Recheck both leases before each mutation",
    "fencing tokens",
    "required signature verification",
    "authorized final pause",
    "safe-shutdown",
    "SAFETY_ATTENTION_REQUIRED",
):
    assert required_hil_rule in hil

contributing = (ROOT / "CONTRIBUTING.md").read_text()
assert (
    "For every mutation, require an exact target, an owned live per-miner lease and "
    "an owned live per-slot lease, immediate identity readback, and post-operation verification."
) in contributing
assert "--source-hash tests/fixtures/<category>/<fixture>.json" in contributing
adr_guidance = contributing.split("## Architecture decisions", 1)[1].split(
    "## Documentation changes", 1
)[0]
for required_adr_guidance in (
    "reuse `docs/adr/template.md` and `docs/adr/index.md`",
    "existing `ADR-NNNN` numbering and status vocabulary",
    "Read [the ADR index](docs/adr/index.md) and applicable accepted records",
    "New concrete proposals remain `Proposed`",
    "explicit operator approval with recorded provenance and merge",
    "Do not infer acceptance",
    "speculative templates",
    "duplicate ADR set",
):
    assert required_adr_guidance in adr_guidance, required_adr_guidance
assert "This historical branch" not in adr_guidance
assert "Add an ADR only for a concrete decision the project has accepted" not in adr_guidance
assert "Do not create blank ADR directories, templates, numbering schemes" not in adr_guidance

runner = (ROOT / "scripts/ci/run.sh").read_text()
assert '--entrypoint python3' in runner
assert not any(line.startswith('python3 ') for line in runner.splitlines()), 'project Python must run in its container' 

with tempfile.TemporaryDirectory() as tmp:
    tmpdir = Path(tmp)
    fake = tmpdir / "docker"
    log = tmpdir / "docker.log"
    fake.write_text('''#!/bin/sh
printf '%s\\n' "$COMPOSE_PROJECT_NAME" >> "$CI_FAKE_DOCKER_LOG"
case "$*" in
  *"--entrypoint python3"*) printf 'repository-contract 1/8\\nrepository-contract 2/8\\n';;
  "image inspect "*)
    for tag; do :; done
    echo "Error response from daemon: No such image: $tag" >&2
    exit 1;;
esac
exit 0
''')
    fake.chmod(0o755)
    git = tmpdir / 'git'
    git.write_text('#!/bin/sh\nif [ "$1" = rev-parse ] && [ "$2" = HEAD ]; then echo synthetic-mock; fi\nif [ "$1" = ls-files ] && [ "$CI_FAKE_IGNORED" = 1 ]; then case "$*" in *docs*) echo docs/probe.md;; esac; fi\n')
    git.chmod(0o755)
    env = os.environ.copy()
    env.update({
        "PATH": f"{tmpdir}:{env['PATH']}",
        "CI_FAKE_DOCKER_LOG": str(log),
        "CI_ARTIFACT_ROOT": str(tmpdir / "artifacts"),
        "SOURCE_REVISION": "synthetic-mock",
        "GITHUB_REPOSITORY": "RandomDevelopment/asic-testbench",
        "GITHUB_RUN_ID": "123456789012345678901234567890",
        "GITHUB_RUN_ATTEMPT": "12",
    })
    for args in (
        ["fast"],
        ["full"],
        ["repository-contract", "--shard", "1/8"],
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
    previous_results = set((tmpdir / 'artifacts/ci').glob('*/result.json'))
    env['CI_FAKE_IGNORED'] = '1'
    subprocess.run([str(ROOT / 'scripts/ci/run.sh'), 'repository-contract', '--shard', '1/8'], cwd=ROOT, env=env, check=True, capture_output=True, text=True)
    ignored_results = set((tmpdir / 'artifacts/ci').glob('*/result.json')) - previous_results
    assert len(ignored_results) == 1
    assert json.loads(ignored_results.pop().read_text())['source_dirty'] is True, 'ignored Docker documentation input must not produce clean evidence'
    names = [line for line in log.read_text().splitlines() if line]
    assert names
    assert len(set(names)) >= 1
    name = names[0]
    assert len(name) <= 63
    assert re.fullmatch(r"[a-z0-9][a-z0-9_-]*", name), name

print("asic-ci-contract-regression-test: all assertions passed")
