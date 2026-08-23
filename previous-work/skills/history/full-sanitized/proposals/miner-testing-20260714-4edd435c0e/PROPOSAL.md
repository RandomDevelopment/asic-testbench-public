---
name: "miner-testing"
description: "Clarify VNish power efficiency sourcing"
status: proposal
version: "v1"
date: "2026-07-14T05:01:34.689Z"
---

# Proposed update: VNish power and J/TH source handling

Update the `miner-testing` skill report rules so future reports distinguish between an API field being absent and an API field being present but unusable.

## Add to Report flow / power efficiency rules

For VNish/Hashcore miners, check `/api/v1/model` when `/api/v1/summary` returns `power_consumption: 0`, `power_usage: 0`, or `power_efficiency: 0.0` during a passing mining snapshot.

- If `/api/v1/model` reports `overclock.power_metering: false`, treat power and J/TH as not usable from the miner API even though the `power_efficiency` key exists.
- In internal notes, say `VNish exposes power_efficiency, but power metering is disabled and the API returned 0.0 while hashing`.
- In customer-facing reports, avoid the misleading phrase `not available from API` when the field exists but is unusable. Prefer `not metered by miner API` for both power and efficiency.
- Never print `0 W` or `0.00 J/TH` on a passing mining report when the miner is hashing and `/api/v1/model` says `power_metering: false`.
- If `/api/v1/model` reports `power_metering: true` and `/api/v1/summary` still returns zero values while hashing, preserve the snapshot and flag it as an API inconsistency instead of silently replacing it with unavailable wording.

## Script follow-up

Update `build_miner_report_params.py` to load the firmware model endpoint in snapshots and map this case to `not metered by miner API` rather than `not available from API`.
