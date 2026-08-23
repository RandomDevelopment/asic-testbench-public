---
name: "asic-rs"
description: "ASIC MCP control layer"
status: proposal
version: "v1"
date: "2026-07-10T19:10:59.018Z"
---

# ASIC RS Skill

Use this skill for ASIC/miner discovery, identity checks, status checks, diagnostics, firmware checks, pool reads, pool writes, and miner control when the configured `asic-rs` MCP path is available.

For Nick's test bench workflow, default pool template, report generation, printing, tape-to-miner reports, and per-MAC report history, use `miner-testing`. `miner-testing` calls `asic-rs` for live miner data and control.

## Scope Boundary

`asic-rs` owns miner access, miner control, miner configuration evidence, and runtime data collection.

`miner-testing` owns Nick-specific test bench workflow: default pool selection from private notes, report content, printing/tape behavior, and per-MAC report logging.

Rules:

- Use `asic-rs` MCP first for discovery, identity checks, status, diagnostics, current pool reads, and pool writes when supported.
- If MCP does not expose a needed runtime field or control action, report the exact MCP limitation and use a family-specific web/API/LAN fallback only for the targeted miner.
- Do not invent pool endpoints, payout addresses, worker prefixes, passwords, backup pools, model strings, serials, MAC addresses, locations, or runtime status.
- Read identity and current configuration before changing anything.
- After any write, reread saved config and runtime state when possible.
- If a miner is unreachable, say so plainly and separate live facts from last-known facts.

## Pool Write Workflow

Use this section when the task is specifically about reading or writing pools through the miner control layer.

Rules:

- Read the current miner identity and existing pool config before changing pools.
- Use pool details from Nick's active request, `miner-testing` workflow inputs, a recently verified live config, or trusted private workspace notes. If those are missing, ask Nick before writing pools.
- Preserve the miner MAC suffix convention already used by the selected template when a per-miner worker name is required. The usual format is lowercase MAC hex with separators removed unless the miner/backend proves it requires another format.
- If `asic-rs` does not support the target firmware/backend for pool writes, report the exact MCP blocker and use a family-specific web/API fallback only for the explicitly targeted miner.
- Verify the saved pool config after the write when possible.
- Verify the intended active pool is alive and accepting shares before calling the pool write complete. If the primary is down but a backup is active and accepting shares, say that plainly.
- If factory-resetting a resale miner afterward, mention that reset removes custom pool settings and restores default pools.

## Evidence To Collect

For miner status, diagnostics, pool work, or when supporting `miner-testing`, collect the live fields that are available:

- IP or hostname.
- Detected model/backend and firmware.
- Serial, MAC address, and worker suffix when available.
- Mining state, uptime, current hashrate, average hashrate, expected hashrate, wattage, and efficiency when available.
- Accepted, rejected, stale, and hardware-error counts when available.
- Fan RPMs, board temperatures, chip temperatures, and per-board/per-chain status when available.
- Active pool URL, active worker, pool alive/active state, and share evidence when available.
- Exact MCP blocker or fallback source when MCP lacks a needed field.

Label unavailable fields as unavailable. Do not backfill missing live data from memory unless clearly labeled as last-known.

## Reporting Pool Work

When successful pool work is completed, report:

- IP, detected model/backend, and MAC suffix used.
- Pool endpoint used.
- Full worker string used when relevant and appropriate for the channel.
- Whether MCP or fallback performed the write.
- Runtime alive/active/share evidence when available.

If a pool write or miner control command fails or returns an inconsistent result:

- Report the exact command/tool path used.
- Report the exact blocker or inconsistent response.
- Recheck live miner state when possible before deciding whether the command took effect.
- If live readback proves the action succeeded despite a false/error response, say that plainly and include the readback evidence.
