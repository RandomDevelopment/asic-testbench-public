# Issue tracker

## Summary

- Issues and specs live in GitHub Issues for `RandomDevelopment/asic-testbench`.
- Use authenticated `gh` for issue operations and set `--repo RandomDevelopment/asic-testbench` when repository context is ambiguous.
- Pull requests are **not** a request surface. Do not use PRs to request or track work.

## Before acting

- Read full issue bodies and all comments before acting.
- Phases and dependencies currently live in issue bodies. Do not infer sequencing from labels, projects, or milestones.
- GitHub shares a number space between issues and PRs. Resolve ambiguous `#N` references explicitly as either an issue or a PR.

## Mutation policy

- Do not mutate issues, labels, or PRs unless the current task explicitly authorizes it.
- When a skill says "publish to the issue tracker," create a GitHub issue.
- When a skill says "fetch the relevant ticket," use `gh issue view` with comments and labels.

## Standard commands

### Create

```bash
gh issue create --repo RandomDevelopment/asic-testbench \
  --title "Brief summary" \
  --body "Detailed description" \
  --label "needs-triage,ready-for-agent"
```

### Read (issue view with comments and labels)

```bash
gh issue view 123 --repo RandomDevelopment/asic-testbench \
  --comments \
  --json number,title,body,labels,state,author,assignees
```

### List

```bash
gh issue list --repo RandomDevelopment/asic-testbench \
  --state open \
  --label "needs-triage"
```

### Comment

```bash
gh issue comment 123 --repo RandomDevelopment/asic-testbench \
  --body "Comment text"
```

### Label (add or remove)

```bash
gh issue edit 123 --repo RandomDevelopment/asic-testbench \
  --add-label "ready-for-agent"

gh issue edit 123 --repo RandomDevelopment/asic-testbench \
  --remove-label "needs-triage"
```

### Close

```bash
gh issue close 123 --repo RandomDevelopment/asic-testbench
```
