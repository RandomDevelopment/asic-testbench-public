---
name: "miner-report-printing"
description: "Route miner printing to miner-testing"
---

# Miner Report Printing

Compatibility routing skill.

Use `miner-testing` for printed miner reports, printable reports, tape-to-miner reports, packing reports, shipping notes attached to ASIC hardware, durable per-MAC report logs, report lookup by MAC, and print-job verification.

This skill intentionally does not duplicate printing, report storage, or SQLite schema rules. `miner-testing` owns the workflow. Use `asic-rs` through `miner-testing` for live miner data.
