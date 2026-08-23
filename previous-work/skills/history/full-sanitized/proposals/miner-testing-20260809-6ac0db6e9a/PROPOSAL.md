---
name: "miner-testing"
description: "Use dead-chip wording and report chip indicators accurately"
status: proposal
version: "v1"
date: "2026-08-09T18:40:25.446Z"
---

# Miner Testing Report Wording Update

## Goal

Customer-facing miner reports must describe chip-map evidence in functional terms, not color terms.

## Required report wording

- Use `dead-chip indicator` for a chip map entry that the firmware/API marks as failed/non-working.
- Use `marginal indicator` for a chip map entry that the firmware/API marks as weak/suspect/intermediate.
- Do not write `red chip`, `red chip marker`, `non-red`, or similar color-map wording in customer-facing reports.
- Always identify the affected chain or board when chip indicators are present.
- Include the count of known dead/unusable hashboards separately from per-chip indicators when the report is a failure report.

## Pass/fail interpretation

- A small number of dead-chip indicators is not an automatic fail by itself.
- For a stated-hashrate burn-in test, pass/fail should consider whether the miner holds the requested target hashrate for the requested runtime on Nick's pools, keeps expected boards active, avoids critical errors, and stays mining.
- If the miner passes but has chip indicators, print a pass report with a clear note such as: `Chain 1: 3 dead-chip indicators, 1 marginal indicator; chains 2-3 clean`.

## Script impact

Update `scripts/build_miner_report_params.py` so board summaries and errors no longer use `red`/`non-red` wording. Use dead-chip and marginal indicator counts by chain when VNish/Hashcore `chip_statuses` are available.
