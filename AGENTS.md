# Agent instructions

## Agent skills

### Issue tracker

Issues and specifications are tracked in GitHub Issues for `RandomDevelopment/asic-testbench`. Pull requests are not a request surface. Read complete issue bodies because dependencies and phases are recorded there. See `docs/agents/issue-tracker.md`.

### Triage labels

Use the canonical `needs-triage`, `needs-info`, `ready-for-agent`, `ready-for-human`, and `wontfix` vocabulary. See `docs/agents/triage-labels.md`.

### Domain docs

This is a single-context repository. Treat `PROJECT_SPEC.md`, `FEATURES.md`, and `docs/architecture/` as binding. Also read `CONTEXT.md` and applicable ADRs under `docs/adr/` when they exist. See `docs/agents/domain.md`.

### Reviews and CI evidence

- Check a review finding against its reviewed commit and the current tree. Verify cited paths, callers, and documented commands before dismissing it. Fix broken documentation links.
- Read task exit codes, result metadata, and artifacts at the exact PR head. Intentional failure fixtures pass their lifecycle contract only when the expected failure and cleanup are verified. An automated review's all-clear does not prove CI passed.
- Count payload and cleanup deadlines, both termination grace periods, checkout, and artifact upload against the five-minute job limit before changing timeouts.
