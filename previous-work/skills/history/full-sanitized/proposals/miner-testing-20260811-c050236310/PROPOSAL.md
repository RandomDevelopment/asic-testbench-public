---
name: "miner-testing"
description: "Miner test monitoring cadence and clean printout rules"
status: proposal
version: "v1"
date: "2026-08-11T21:55:23.437Z"
---

# Miner Testing

## Monitor Poll Interval Rule

For long-running miner watch, burn-in, report, tune-settle, and pause-after-test jobs, do not use a 30-second polling loop. Use a 1, 3, or 5 minute loop instead.

Default to 5 minutes for ordinary 30-minute or longer tests. Use 3 minutes when the test window is short or Nick is actively waiting on the result. Use 1 minute only for brief settling windows, immediate post-change observation, or final pass/fail/pause verification.

A 30-second cadence is allowed only as a short verification burst after a control action such as pool write, restart, tune change, or pause, and should not become the monitor's repeating schedule.

Keep completion behavior quiet: report only success, real failure/blocker, or explicit status requested by Nick.

## Passed Report Result Section Rule

For a passing printed miner report, omit the entire `Result:` section. Do not print explanatory, supersession, operator-disposition, caveat, or current-state text under a `Result:` heading on a passed report.

State the passing disposition once with `STATUS: PASS`, then include only the approved identifying information and measured test telemetry.

Failed reports may retain a `Result:` section when it concisely identifies the failed hashboard, chain, fault, or other actionable failure evidence.

## Printout Language Rule

Never use the words `corrected`, `correction`, `superseded`, `revised`, `operator disposition`, or similar document-history language anywhere on a miner printout, including its title, headings, result text, notes, and filename shown to the customer.

Keep revision and replacement history only in internal report indexing or audit records. The physical printout must read as the final standalone report.
