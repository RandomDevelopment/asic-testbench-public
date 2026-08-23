---
name: "asic-rs"
description: "Always complete Nick pool writes"
status: proposal
version: "v1"
date: "2026-07-10T18:18:06.312Z"
---

# ASIC RS Skill Update Proposal

## Goal

When Nick asks to set miner pools, or clearly implies he just set/needs those pools fixed, complete the pool-write workflow instead of stopping after status diagnosis.

## Proposed additions to `asic-rs` pool workflow

Add this rule near the top of the Pool Write Workflow section:

- For Nick's direct commands like `set my pools`, `set those pools`, `fix the pools`, `put my pools on it`, or after Nick says he plugged in a miner and set its pools, treat the request as an action request. Do not stop at reporting that a worker template is wrong when the target miner and intended pool set are already inferable from the current context. Write the pools, then verify saved config and runtime share evidence before saying it is done.

Add this rule under worker handling:

- If the current pool worker contains a literal template such as `${miner.mac:clean}`, replace it with the target miner MAC in lowercase with separators removed. Example: MAC `02:00:00:00:0A:EB` becomes worker suffix `020000009a5b`.

Add this rule under reporting:

- For Nick pool-write confirmations, include only the actionable proof: IP, model, worker string, active pool, accepted shares, hashrate, and any pool endpoints that remain dead. If a password value is required by the write API but hidden by readback, use the saved/default password from trusted notes or a recently verified prior pool write; if unavailable and Nick has clearly commanded the write, use the standard miner pool password `x` and report that choice only if relevant.

## Behavior this would have prevented

The assistant should not have ended with `say go and I’ll do that` after detecting the literal worker `elektronms.${miner.mac:clean}` on an S19j Pro. The correct behavior was to write `elektronms.020000009a5b` to the current pool set and verify accepted shares.
