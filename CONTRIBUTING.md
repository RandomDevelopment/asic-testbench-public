# Contributing to ASIC Testbench

This document defines the contribution workflow, commit conventions, versioning policy, and the public compatibility contract for ASIC Testbench.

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

Increased job timeout from 5 to 10 minutes to accommodate
large fixture downloads.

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
- Environment variables documented in `docs/operations/current-workflow.md`

### 2. Fixture and Result Schemas

- `tests/fixtures/manifest.json` schema (version `1.0.0`)
- Fixture JSON files under `tests/fixtures/**/*.json`
- Expected result values: `PASS`, `FAIL`, `BLOCKED`, `SAFETY_ATTENTION_REQUIRED`, `COMPLETED`, `UNKNOWN`

### 3. Container / Runtime Contract

- `Dockerfile.ci` build context and exposed interfaces
- `.dockerignore` inclusion rules (deny-by-default)
- Base image and pinned dependencies in `Dockerfile.ci`

### 4. CI Fleet Task-Plan Contract (Planned)

- `scripts/ci/plan.json` consumed by ci-fleet operator
- `scripts/ci/plan.schema.json` validation schema
- Task groups: `fast`, `full`
- Sharding contract: `shards`, `estimated_minutes_per_shard`

These surfaces are planned and not yet present in the repository. They will be added when the ci-fleet integration is implemented.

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

## Testing

Run the validator test suite:

```bash
python3 tests/test_commitlint.py
```

All tests must pass before committing.

## Code Style

- Python: standard library only, no external dependencies
- Shell: POSIX-compliant where possible
- Line length: 100 characters
- Indentation: 4 spaces (Python), 2 spaces (YAML)

## Workflow

1. Create a feature branch from `main`
2. Make changes with conventional commits
3. Run tests locally: `python3 tests/test_commitlint.py`
4. Push branch and open PR with conventional commit title
5. CI validates commits and PR title
6. Address any review feedback
7. PR is squash-merged (maintains clean history)

## Reporting Issues

Use GitHub Issues with appropriate labels:
- `bug` for defects
- `enhancement` for new features
- `documentation` for docs improvements

## License

ASIC Testbench is released under The Unlicense. See `UNLICENSE` file.