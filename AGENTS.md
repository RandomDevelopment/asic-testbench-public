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

- Public repo: fork PRs never run on self-hosted runners; secrets scan must pass.
- Check a review finding against its reviewed commit and the current tree. Verify cited paths, callers, and documented commands before dismissing it. Fix broken documentation links.
- Read task exit codes, result metadata, and artifacts at the exact PR head. Intentional failure fixtures pass their lifecycle contract only when the expected failure and cleanup are verified. An automated review's all-clear does not prove CI passed.
- Count payload and cleanup deadlines, both termination grace periods, checkout, and artifact upload against the five-minute job limit before changing timeouts.

### Timing and diagnostic records

- When adding or changing tests or repeated internal routines, record elapsed durations for tests, suites, and meaningful job steps where practical to help future debugging.
- Preserve context that helps explain measurements, such as the command or operation, date/time, code revision, relevant environment and input or workload, outcome, and failures or retries. Keep secrets and sensitive payloads out of records.
- Prefer existing test-runner reports, CI artifacts, or structured logs, or another discoverable project-appropriate destination with useful retention. Document where the records live.
- Treat this as an engineering habit, not a gate. Use judgment about detail and overhead, and improve coverage as work is touched. Missing timings must not block good work or require timing thresholds, extra test runs, a new logging system, blanket instrumentation, or a retroactive instrumentation sweep.


## Firmware transitions

Before code uses a new firmware path, add its model, source, destination, procedure and verification status to both [the firmware transition guide](docs/firmware-transitions.md) and [the application map](config/firmware-transitions.json).

## Documentation impact

- Always assess documentation impact when working on an issue, preparing a commit, or creating, updating, or reviewing a PR. Repeat the assessment if the scope changes.
- Check whether the change affects documented behavior, usage, setup, configuration, APIs, architecture, deployment, or operations. Read the relevant documentation and compare it with the implementation.
- When implementing a change, update affected documentation in the same commit or PR. Follow the repository's documentation and changelog conventions. Preserve historical release notes and immutable records.
- When reviewing, report missing or inaccurate documentation as a finding.
- Before declaring the work complete, check updated examples, commands, links, and configuration names. Run applicable documentation checks.
- When creating or updating a PR, state the documentation impact in its description. In all cases, include the assessment in the completion summary. List updated documents, or explain why no documentation changes are needed. Report any remaining gaps.

## Temporary working material

Do not commit implementation plans, research notes, or agent scratch files. Keep temporary working material outside the worktree.

Maintain the repository's established project documentation when needed; temporary agent output is not project documentation.

## Testing and review

Adapted from [T3 Code's testing guidance](https://github.com/pingdotgg/t3code/blob/main/docs/internals/testing.md), using this repository's language and test tools.

- Test behavior with meaningful failure modes: orchestration, protocol boundaries, authorization, persistence, migrations, parsing, races, and changed business logic. Do not add tests for guarantees already enforced by the language or type checker, trivial logic, copy text, static markup, or mocks that merely repeat the implementation's calls.
- Extend an existing case, assertion, or test table before adding a new test. Cover a regression at the lowest layer that exposes it; do not repeat it in wrappers, at every caller, or across platforms sharing the same logic.
- For logic, data, state, protocol, and backend behavior fixes, first reproduce the bug with the smallest relevant failing test, then fix it. Reuse the owning module's existing tests where possible. A server-only fix should also include a short, safe runtime transcript when applicable.
- Use real before-and-after captures to prove purely visual fixes such as spacing, colors, or alignment. Do not add automated tests just for cosmetic details when captures demonstrate the fix.
- Reserve browser tests for behavior requiring a real browser, such as layout, scrolling, focus, pointer input, workers, or rendered integration. Test underlying logic with fast unit tests instead of rendering a page merely to exercise it.
- Synchronize asynchronous tests with completion events, futures, queues, persisted milestones, or drained workers. Do not use arbitrary sleeps, busy waiting, or handwritten polling loops. A timeout bounds failure; it is not a synchronization mechanism.
- Use controlled clocks for time-dependent logic. Reserve real-time fixtures for subprocess or network behavior that requires them. Assert outcomes, events, and counts rather than elapsed wall-clock time unless timing itself is the behavior under test.
- Do not add per-test timeout overrides or automatic retries to hide slow or flaky tests. Fix the cause and preserve the repository's existing deadline and cleanup contracts. Any skipped or quarantined test needs an adjacent tracking issue and a reason.
- Use the browser test framework's condition assertions for readiness rather than animation-frame or transition-event waits. Keep mocks narrow; do not import heavyweight real modules solely to construct a mock.
- Give each test fresh mutable state. Acquire resources in dependency order and dispose of them in reverse order, including when setup, rendering, waiting, or assertions fail. Clean up render roots, timers, spies, workers, processes, and other owned fixtures. Use fresh render inputs when rerendering and retain required routing or application context.
- In review, request a test only when it would catch a concrete regression. Do not demand one assertion per constant, label, or branch. For redundant tests, name the useful correction: extend an existing case, remove duplication, keep one layer, or move browser-independent assertions into unit tests.

These rules guide test design and review. They do not authorize skipping required checks, weakening safety assertions, or deleting existing coverage without assessing its purpose.


## Development appliance updates

- GitHub is the trust root for the development channel. Keep release pulls anonymous over HTTPS, pin the repository and prerelease, and verify the SHA-256 in GitHub asset metadata before applying a bundle.
- Default automatic updates to off. Use the same opt-in control on Appliance status and in setup. Wait for sustained idle and a verified backup before changing application images. Preserve recovery from interrupted activation when updates are off.
- Persist the successful revision for the post-update wizard and acknowledge that exact revision. Use real appliance status in the UI. Keep synthetic, replay and sample update data in tests.
- Log each update step and failure with UTC timestamps. Include those logs in the existing [#191 debug-log export](https://github.com/RandomDevelopment/asic-testbench/issues/191). Keep credentials and request URLs out of update logs.
- See the [development updater contract](docs/development/automatic-updates.md) for publishing, installer compatibility and live OVA acceptance.


## Operator bench

- Keep the operator bench flow at launch, Start, and Print. Put setup and secondary tools in Settings.
- Keep replay, fixture, sample, and synthetic miner data in the developer test suite. Never display it in the operator UI or include it in PR screenshots.
- Log each operator action, test step, miner request and response, error, and print job verbosely with a UTC timestamp and the associated run ID. Use bounded, redacted evidence and omit credentials and raw sensitive payloads. Include these logs in the existing appliance debug-log export.
