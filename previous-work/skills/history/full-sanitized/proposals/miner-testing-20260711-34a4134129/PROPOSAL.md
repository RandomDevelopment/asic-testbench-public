---
name: "miner-testing"
description: "Tighten one-page miner report content"
status: proposal
version: "v1"
date: "2026-07-11T21:51:37.635Z"
---

# Miner Testing Skill Update Proposal

## Report Format Defaults

When creating miner test reports for Nick, keep the report one-page friendly and customer/bench-label ready.

Default miner reports must not include:

- `Tech: OpenClaw` or other assistant attribution.
- Internal tool/process notes such as `asic-rs restart returned success:false`.
- `Actions done:` lines listing operational setup steps.
- Cause/context phrases in the status line such as `after PSU swap`, `after repair`, or `after 20 min burn-in`, unless Nick explicitly asks for repair-context documentation.
- Long audit-trail wording that belongs in diagnostics, not on the report.

Default status wording should be short and outcome-focused, for example:

- `Status: PASS - functional`
- `Status: FAIL - chain 2 temperature sensor fault`
- `Status: MONITOR - ramping, not yet stable`

If operational actions or tool anomalies matter, keep them in a separate private note or diagnostic summary, not the printable report body.

## One-Page Constraint

Reports intended for printing or review in chat should fit on one side of one sheet by default. Prefer about 20-30 compact lines, with only the fields needed to identify the unit, judge pass/fail, and support next action.

## Chat Delivery

When Nick asks to remake, draft, print, or review a miner report, paste the full report body directly in chat even if a file or index entry is also created.
