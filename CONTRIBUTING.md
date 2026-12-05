# Contributing to ASIC Testbench

This document defines the contribution workflow, commit conventions, versioning policy, and the public compatibility contract for ASIC Testbench. Read the [support guide](SUPPORT.md), [security policy](SECURITY.md), and [hardware-in-the-loop procedure](docs/operations/hardware-in-the-loop.md) before submitting operational evidence.

## Developer setup

The repository contains a Laravel and Livewire application with replay-only miner and firmware adapters. Use Bash, Docker Engine and the Docker Compose plugin for the [canonical application checks](docs/development/application.md). Direct repository checks use Python 3 and its standard library. The offline [release tools](docs/development/releases.md) also require OpenSSL with Ed25519 support. No live miner, vendor tool, printer or deployed appliance is needed for ordinary checks.

Work from a source checkout on a feature branch based on `main`. Read `PROJECT_SPEC.md`, `FEATURES.md`, `docs/architecture/migration-decisions.md`, and `docs/architecture/configuration-profiles.md` before changing behavior. Read `docs/operations/current-workflow.md` for the approved Phase 0 workflow and `tests/fixtures/docs.md` before changing fixtures.

Do not run files under `previous-work/` as current tooling. They are migration evidence, and several are unsafe prototypes.

## Architecture boundaries

Keep Laravel responsible for product state, authorization, orchestration, and audit history. Put ASIC.rs access and vendor firmware tools behind typed internal operations. Keep the firmware worker separate from the general miner agent. For every mutation, require an exact target, an owned live per-miner lease and an owned live per-slot lease, immediate identity readback, and post-operation verification. Validate lease fencing tokens and reject stale executors after a lease is replaced. Verify approved artifact provenance, hashes, and policy-required signatures before use. Discovery ranges are read-only and never become write target lists.

Keep raw evidence separate from normalized facts. Evaluation must remain deterministic and profile-versioned. Reports render frozen results, printing has its own state, and final pause remains independent of report or print success. Customer data, credentials, private firmware, and operational network details do not belong in the public tree.

These boundaries come from the existing architecture documents. Do not override them silently in code or invent a parallel architecture document.

## Conventional Commits 1.0.0

All commits must follow the [Conventional Commits 1.0.0](https://www.conventionalcommits.org/en/v1.0.0/) specification.

### Commit Message Format

```
<type>[optional scope][!]: <description>

[optional body]

[optional footer(s)]
```

### Allowed Types

| Type | Purpose | SemVer Impact |
|------|---------|---------------|
| `build` | Build system, dependencies, packaging | PATCH |
| `chore` | Maintenance, tooling, non-code changes | PATCH |
| `ci` | CI/CD configuration, workflows | PATCH |
| `docs` | Documentation only | PATCH |
| `feat` | New functionality | MINOR |
| `fix` | Bug fixes | PATCH |
| `perf` | Performance improvements | PATCH |
| `refactor` | Code restructuring without behavior change | PATCH |
| `revert` | Reverting a previous commit | PATCH |
| `style` | Formatting, whitespace, no logic change | PATCH |
| `test` | Adding or modifying tests | PATCH |

### Scope (Optional)

Scope is a lowercase alphanumeric identifier with hyphens: `feat(parser): ...`, `fix(ci): ...`

### Breaking Changes

Indicate a breaking change in two ways:

1. **Exclamation mark** after type/scope: `feat(api)!: new endpoint structure`
2. **BREAKING CHANGE footer** in body:
   ```
   feat: add new feature

   BREAKING CHANGE: this changes the public API contract
   ```

Breaking changes trigger a MAJOR version bump.

### Examples

```bash
# Feature
git commit -m "feat: add firmware transition driver"

# Feature with scope
git commit -m "feat(parser): add VNish response parser"

# Bug fix
git commit -m "fix: handle missing fan data in telemetry"

# Breaking change via !
git commit -m "feat(api)!: restructure miner status response"

# Breaking change via footer
git commit -m "feat: add new firmware catalog format

BREAKING CHANGE: catalog schema v2 is not compatible with v1"

# With body and footers
git commit -m "fix(ci): resolve workflow timeout

Split fixture validation into bounded jobs while preserving
the five-minute job limit.

Closes: #42
Refs: #38"
```

### PR Titles

Pull request titles must also follow Conventional Commits format (header only, single line). The PR title becomes the squash commit message.

```bash
# Valid PR titles
feat: add firmware transition driver
fix(ci): resolve workflow timeout
feat(api)!: restructure miner status response

# Invalid PR titles
Add new feature
fix bug
WIP: working on parser
```

## Semantic Versioning 2.0.0

This project follows [Semantic Versioning 2.0.0](https://semver.org/).

### Version Format

```
MAJOR.MINOR.PATCH[-PRERELEASE][+BUILD]
```

- **MAJOR**: Incompatible API changes (breaking changes)
- **MINOR**: Backward-compatible functionality (features)
- **PATCH**: Backward-compatible bug fixes
- **PRERELEASE**: Optional prerelease identifiers (e.g., `-alpha.1`, `-rc.2`)
- **BUILD**: Optional build metadata (e.g., `+build.123`, `+sha.abc123`)

### Version Rules

- Leading zeros are prohibited: `1.01.0` ❌, `1.1.0` ✅
- Numeric prerelease identifiers must not have leading zeros: `1.0.0-01` ❌, `1.0.0-1` ✅
- Version `0.y.z` indicates initial development; anything may change at any time
- A version tag may optionally use a `v` prefix: `v1.0.0` or `1.0.0`

### Release Process

1. Development occurs on `main` branch
2. When ready to release, create a version tag:
   ```bash
   git tag -a v1.2.0 -m "Release v1.2.0"
   git push origin v1.2.0
   ```
3. The tag triggers the version validation workflow
4. Releases are immutable; any change requires a new version

### Tag Validation Scope and Limits

CI validates tag *format*, not tag *creation*: by the time the workflow runs,
GitHub has already created the ref, so a failed check cannot delete the tag.
The workflow is a guardrail that fails loudly for malformed tags; enforcing the
naming policy at creation time additionally requires a repository ruleset with
tag name patterns (a repository settings change outside CI's reach). Tags on
historical commits that predate this workflow may also skip CI entirely, since
GitHub evaluates tag-push workflows from the tagged revision. Finally, GitHub
does not create push events when more than three tags are pushed at once, so
batch pushes such as `git push --tags` may bypass validation for some tags;
release automation should validate tags explicitly before pushing them.

### Deprecation Policy

- Deprecated APIs are marked in documentation and code
- Deprecation notice included in MINOR release
- Removal occurs in next MAJOR release
- Deprecated features remain functional until removal

## Public API / Compatibility Contract

The following surfaces constitute the public API and are subject to SemVer guarantees:

### 1. CLI / Configuration Inputs

- `scripts/ci/run.sh` entry point and its flags
- `scripts/ci/plan.json` task plan schema (`scripts/ci/plan.schema.json`)
- `compose.ci.yaml` Docker Compose configuration

### 2. Fixture and Result Schemas

- [`tests/fixtures/schema.json`](tests/fixtures/schema.json) is the version `1.0.0` schema
- `tests/fixtures/manifest.json` is a schema-valid fixture inventory instance
- Fixture JSON files under `tests/fixtures/**/*.json`
- Expected result values are defined by the `expectedResult`, `expectedParserOutput.result`, and `normalizedResults.result` enums in [`tests/fixtures/schema.json`](tests/fixtures/schema.json)

### 3. Container / Runtime Contract

- `Dockerfile.ci` build context and exposed interfaces
- `.dockerignore` inclusion rules (deny-by-default)
- Base image and pinned dependencies in `Dockerfile.ci`

### 4. CI Fleet Task-Plan Contract

- `scripts/ci/plan.json` is consumed by `RandomDevelopment/ci-fleet/.github/actions/plan@02b7f53cf2197c6162aa29cc2eed13677d12b459` in `.github/workflows/ci-fleet-experimental.yml`
- The resulting matrix separately invokes `scripts/ci/run.sh` through `.github/workflows/ci-fleet-experimental.yml`
- `scripts/ci/plan.schema.json` is the validation schema
- Task groups: `fast`, `full`
- Sharding contract: `shards`, `estimated_minutes_per_shard`

The task plan includes repository, application, database, quality, static analysis, security, browser, container and lifecycle checks. Read [the consuming-project contract](docs/development/ci-fleet.md) and [merge-enforcement limits](docs/development/ci-gate.md). Full CI runs CI scripts and configuration from the exact head of a same-repository PR. Review changes to those inputs in the implementation PR and require Full CI on that head before merging.

### 5. Validator Tooling

- `scripts/ci/commitlint.py` CLI interface:
  - `python3 scripts/ci/commitlint.py <commit-message-file>`
  - `python3 scripts/ci/commitlint.py --pr-title "<title>"`
  - `python3 scripts/ci/commitlint.py --version-tag "<tag>"`
- Exit codes: `0` = valid, `1` = invalid, `2` = usage error

## Validation

Run the validator locally before committing:

```bash
# Validate a commit message file
python3 scripts/ci/commitlint.py COMMIT_MSG_FILE

# Validate a PR title
python3 scripts/ci/commitlint.py --pr-title "feat: add new feature"

# Validate a version tag
python3 scripts/ci/commitlint.py --version-tag "v1.2.0"
```

The CI workflow (`.github/workflows/conventional-commits.yml`) enforces:
- PR title format
- All commit messages in the PR (excluding merge commits)
- Version tag format on tag pushes

## Repository checks

Run these checks from the repository root before opening a pull request:

```bash
git diff --check
python3 scripts/ci/test-contract.py
python3 scripts/ci/check-repository.py
bash -n scripts/ci/run.sh
./scripts/testing/run.sh quality
./scripts/testing/run.sh analyse
./scripts/testing/run.sh application
```

`scripts/ci/check-repository.py` runs the contract test, fixture validator and complete discovered Python suite. Run a focused failing layer separately when investigating it. Database checks use disposable MariaDB and verify cleanup. The standalone `application` command covers unit and feature tests; use `./scripts/testing/run.sh database` for the database suite or the canonical thirty-shard CI plan.

The Docker Compose CI launcher accepts task groups and explicit task partitions:

```bash
./scripts/ci/run.sh fast
./scripts/ci/run.sh full
./scripts/ci/run.sh repository-contract --shard 1/8
```

The launcher builds and runs the same project-owned validation image for each command. It does not authorize hardware or network access.

## Fixture contributions

Follow `tests/fixtures/docs.md` and `docs/migration/replay-fixture-plan.md`.

1. Put the fixture under the matching `tests/fixtures/<category>/` path.
2. Use the current `tests/fixtures/schema.json` contract and update the `fixtureInventory` in `tests/fixtures/manifest.json`.
3. Label the source as `synthetic` or `sanitized-capture`. Preserve event order, data types, relative timing, fault codes, expected normalized output, and non-sensitive provenance.
4. Remove credentials, customer data, pool and worker values, serial numbers, MAC addresses, real addresses, private firmware URLs, tokens, and private infrastructure evidence.
5. After redaction is complete, print the complete canonical source hash, then store that value in the fixture and manifest:
   ```bash
   python3 tests/scripts/validate-fixtures.py --source-hash tests/fixtures/<category>/<fixture>.json
   ```
   Recalculate and update both hashes after any further fixture edit. Do not hand-wave a mismatch or weaken the schema.
6. Run the fixture validator and full unittest discovery shown above.
7. Get the required second redaction review before the pull request is ready. Record the fixture names, provenance class, and reviewer result in the pull request.

A private source hash proves provenance, not publication safety. Do not commit the raw capture.

## Architecture decisions

Start with `PROJECT_SPEC.md`, its "Open decisions" section, `docs/architecture/migration-decisions.md`, and `docs/architecture/configuration-profiles.md`. Current `main` contains the initial ADR set merged in PR #73, with operator acceptance recorded in `docs/adr/acceptance-2026-10-03.json`. That is existing approval, not a new acceptance. Read [the ADR index](docs/adr/index.md) and applicable accepted records before adding a proposal.

For a concrete proposal that changes a binding boundary, explain the problem, options, safety effect, compatibility effect, and proposed result in the pull request. Check existing ADRs, then reuse `docs/adr/template.md` and `docs/adr/index.md` with the existing `ADR-NNNN` numbering and status vocabulary. New concrete proposals remain `Proposed` until explicit operator approval with recorded provenance and merge. Do not infer acceptance from writing a record, passing tests, or existing approval of a different decision. Reconcile conflicting planning text without presenting the proposal as effective. Do not add speculative templates, a new numbering scheme, or a duplicate ADR set.

## Documentation changes

Reuse repository vocabulary and exact commands. Keep planning, implemented behavior, and future support claims distinct. Manually open every repository-relative link you add, verify every linked heading anchor, and run every documented command against the same candidate tree. Do not add a link-check dependency for a documentation-only change. Record the exact candidate revision, checked commands and links, and any unverified paths in the pull request. Source-only checks do not satisfy application release-candidate acceptance; issue #62 remains incomplete until a release candidate exists and its commands and links are verified.

## Ordinary CI and hardware-in-the-loop

Ordinary local and hosted CI is offline. It uses synthetic or approved sanitized replay fixtures and must never discover or mutate miners.

Hardware-in-the-loop work follows the [separate procedure](docs/operations/hardware-in-the-loop.md). Each run needs separate human authorization with a fixed scope, exact target, time window, evidence rules, recovery owner, and stop conditions. A pull request approval, passing CI run, workflow dispatch, or this document does not authorize hardware, host, account, firmware, or network access.

## Code style

- Python: standard library only, no external dependencies
- Shell: POSIX-compliant where possible
- Line length: 100 characters
- Indentation: 4 spaces for Python and 2 spaces for YAML

## Pull request evidence

Use a Conventional Commit title and include:

- the issue number and a short description of the resolved behavior;
- files changed and the architecture boundary affected, or `none`;
- exact commands run and their pass or fail results;
- compatibility and public-contract changes;
- security, privacy, and redaction review results;
- fixture names, provenance, canonical-hash validation, and second reviewer when fixtures change;
- whether hardware-in-the-loop was not run, or the separate authorization record and redacted result when it was;
- rollback or recovery notes for changes that affect releases, persistence, firmware, or device state.

Do not attach private diagnostic material to a public pull request. Follow [SECURITY.md](SECURITY.md) for sensitive findings.

## Workflow

1. Create a feature branch from `main`.
2. Make focused changes with Conventional Commits.
3. Run the applicable checks and review the diff for secrets and unsupported claims.
4. Push the branch and open a pull request with a Conventional Commit title and the required evidence.
5. Address review feedback without weakening exact-target, evidence, redaction, or final-pause rules.
6. Squash-merge after required CI and review pass.

## Reporting issues

Use [GitHub Issues](https://github.com/RandomDevelopment/asic-testbench/issues) for public bugs, compatibility requests, documentation problems, and support questions. Follow [SUPPORT.md](SUPPORT.md) for diagnostic and recovery guidance. Report vulnerabilities and sensitive safety defects privately under [SECURITY.md](SECURITY.md).

## License

ASIC Testbench is released under The Unlicense. See `UNLICENSE`.
