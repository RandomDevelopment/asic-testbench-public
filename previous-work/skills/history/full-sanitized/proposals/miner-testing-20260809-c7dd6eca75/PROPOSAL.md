---
name: "miner-testing"
description: "Use dead-chip wording in miner reports"
status: proposal
version: "v1"
date: "2026-08-09T17:08:07.568Z"
---

# Proposed Update: Miner Report Diagnostic Wording

Add this rule to `miner-testing` report generation and review:

## Dead Chip And Hashboard Wording

Customer-facing miner reports must use plain diagnostic hardware terms:

- Use `dead chip`, `bad chip`, `failed chip`, `affected chain`, `chain break`, `dead hashboard`, or `unusable hashboard` as supported by logs/API evidence.
- Do not use color-based chip-map wording such as `red chip`, `red chip marker`, or `non-red` in customer-facing reports. If an API exposes color-coded chip states, translate them into true/false hardware wording before rendering.
- When a miner fails from a chain or hashboard issue, include the affected chain number when logs or API evidence identify it.
- Always include the number of known dead or unusable hashboards in failed reports, for example `Known dead/unusable HBs: 1/3` or `Known dead/unusable HBs: 0/3`.
- If the summary API only exposes a generic failure, inspect firmware logs before printing. For VNish/Anthill-style builds, pull logs from `ws://<ip>/api/v1/logs-ws/status`, `miner`, and `autotune` and prefer the miner log for exact chain/chip errors.
- If logs still do not isolate the chain, say `affected chain not isolated by API/logs`, but only after the log check.

This rule supersedes prior examples that used `red chip marker` wording.
