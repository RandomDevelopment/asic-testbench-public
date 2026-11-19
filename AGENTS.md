# Agent instructions

## Agent skills

### Issue tracker

Issues and specifications are tracked in GitHub Issues for `RandomDevelopment/asic-testbench`. Pull requests are not a request surface. Read complete issue bodies because dependencies and phases are recorded there. See `docs/agents/issue-tracker.md`.

### Triage labels

Use the canonical `needs-triage`, `needs-info`, `ready-for-agent`, `ready-for-human`, and `wontfix` vocabulary. See `docs/agents/triage-labels.md`.

### Domain docs

This is a single-context repository. Treat `PROJECT_SPEC.md`, `FEATURES.md`, and `docs/architecture/` as binding. Also read `CONTEXT.md` and applicable ADRs under `docs/adr/` when they exist. See `docs/agents/domain.md`.

### GitHub reviews, assignments, and notifications

- Never request PR reviews from anyone other than Nick or a bot. Do not request reviews from other humans or teams.
- Never assign any GitHub user to anything, including PRs and issues. This includes Nick and bot accounts.
- Do not pester anyone or create unnecessary notifications through mentions, review requests, repeated comments, or other GitHub actions.

### Reviews and CI evidence

- Check a review finding against its reviewed commit and the current tree. Verify cited paths, callers, and documented commands before dismissing it. Fix broken documentation links.
- Read task exit codes, result metadata, and artifacts at the exact PR head. Intentional failure fixtures pass their lifecycle contract only when the expected failure and cleanup are verified. An automated review's all-clear does not prove CI passed.
- Count payload and cleanup deadlines, both termination grace periods, checkout, and artifact upload against the five-minute job limit before changing timeouts.

### Timing and diagnostic records

- When adding or changing tests or repeated internal routines, record elapsed durations for tests, suites, and meaningful job steps where practical to help future debugging.
- Preserve context that helps explain measurements, such as the command or operation, date/time, code revision, relevant environment and input or workload, outcome, and failures or retries. Keep secrets and sensitive payloads out of records.
- Prefer existing test-runner reports, CI artifacts, or structured logs, or another discoverable project-appropriate destination with useful retention. Document where the records live.
- Treat this as an engineering habit, not a gate. Use judgment about detail and overhead, and improve coverage as work is touched. Missing timings must not block good work or require timing thresholds, extra test runs, a new logging system, blanket instrumentation, or a retroactive instrumentation sweep.


## Documentation impact

- Always assess documentation impact when working on an issue, preparing a commit, or creating, updating, or reviewing a PR. Repeat the assessment if the scope changes.
- Check whether the change affects documented behavior, usage, setup, configuration, APIs, architecture, deployment, or operations. Read the relevant documentation and compare it with the implementation.
- When implementing a change, update affected documentation in the same commit or PR. Follow the repository's documentation and changelog conventions. Preserve historical release notes and immutable records.
- When reviewing, report missing or inaccurate documentation as a finding.
- Before declaring the work complete, check updated examples, commands, links, and configuration names. Run applicable documentation checks.
- When creating or updating a PR, state the documentation impact in its description. In all cases, include the assessment in the completion summary. List updated documents, or explain why no documentation changes are needed. Report any remaining gaps.
