---
name: "miner-test-reporting"
description: "Route miner reports to miner-testing"
---

# Miner Test Reporting

Compatibility routing skill.

Use `miner-testing` for miner test reports, ASIC fault reports, mining status recaps, repair notes, handoff notes, packing reports, control-board capture, and any report intended to stay with a miner.

This skill intentionally does not duplicate report fields or formatting rules. `miner-testing` owns the workflow. Use `asic-rs` through `miner-testing` for live miner data.
