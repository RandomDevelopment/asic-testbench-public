---
name: "asic-rs"
description: "MCP-first ASIC miner access/control layer; use for discovery, status, pools, and controls."
status: proposal
version: "v1"
date: "2026-07-12T22:06:57.520Z"
---

# ASIC RS

Use this skill when the task is to access miners through the configured `asic-rs` MCP server.

Use `miner-testing` instead when Nick asks for MegaMiner/Nick-specific miner testing, default pool templates, customer reports, report generation, report printing, tape-to-miner paperwork, per-MAC report history, or packaging/shipping notes. `miner-testing` may call `asic-rs` for live miner data and supported controls.

## Scope

`asic-rs` owns only the generic miner access/control layer:

- discover miners;
- identify miner make, model, firmware, serial, MAC, and capabilities;
- collect live miner data;
- read current pools;
- perform supported generic controls through MCP;
- report exact MCP limitations before falling back to family-specific direct APIs.

`asic-rs` does not own Nick pool templates, report wording, printing, per-MAC history, shipping paperwork, or customer-facing report policy.

## MCP First

Use the configured OpenClaw MCP server named `asic-rs` first when available.

Known configured path:

- MCP binary: `/home/user/.cargo/bin/asic-rs-mcp`
- MCP config: `/home/user/.openclaw/workspace/config/asic-rs-mcp.toml`
- Repo checkout for updates: `/home/user/.openclaw/repos/asic-rs`

Prefer these MCP tools when exposed:

- `scan_network` for discovery;
- `get_miner` for identity and capabilities;
- `get_miner_data` for one miner full polling;
- `get_fleet_data` for multiple miners;
- `get_pools` before any pool change;
- `set_pools` only after verifying identity, current pools, and capability support;
- `pause_mining`, `resume_mining`, `restart_miner`, and `set_wattage_limit` only after checking `get_miner` capabilities.

If the MCP server is unavailable or lacks a needed field/action, say the exact limitation and use the narrowest direct family-specific fallback only for the targeted miner.

## Safety Rules

- Do not invent pool endpoints, payout addresses, worker prefixes, passwords, backup pools, model strings, serials, MAC addresses, locations, or runtime status.
- Read identity and current configuration before changing anything.
- For destructive controls such as pool replacement, restart, pause, resume, or power limit changes, verify target identity first and reread state afterward when possible.
- After pool writes, reread saved config and runtime pool/share state when available.
- If a miner is unreachable, separate live facts from last-known facts.
- Label unavailable fields as unavailable. Do not backfill live data from memory unless clearly marked last-known.

## Evidence To Collect

For miner status, diagnostics, pool work, or when supporting `miner-testing`, collect live fields that are available:

- IP or hostname;
- detected make/model/backend and firmware;
- serial, MAC address, and worker suffix when available;
- mining state, uptime, current hashrate, average hashrate, expected hashrate, wattage, and efficiency when available;
- accepted, rejected, stale, and hardware-error counts when available;
- fan RPMs, board temperatures, chip temperatures, and per-board/per-chain status when available;
- active pool URL, active worker, pool alive/active state, and share evidence when available;
- exact MCP blocker or fallback source when MCP lacks a needed field.

## Updating The MCP Implementation

The upstream `256foundation/asic-rs` repository is intentionally outside the skill folder. Do not vendor the repo, `.git`, `.venv`, `target`, firmware downloads, generated reports, compiled Python modules, or runtime artifacts inside this skill.

When Nick asks to update the MCP implementation, use the external repo checkout and a small update wrapper if present. Verify with a read-only MCP smoke test afterward.

Do not edit OpenClaw MCP config unless the binary or config path actually changes.
