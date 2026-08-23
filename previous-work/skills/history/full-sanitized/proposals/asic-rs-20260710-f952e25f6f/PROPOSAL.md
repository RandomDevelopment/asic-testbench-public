---
name: "asic-rs"
description: "Load Nick local pool template"
status: proposal
version: "v1"
date: "2026-07-10T18:38:42.540Z"
---

# ASIC RS Skill

Use this skill for ASIC/miner discovery, identity checks, status checks, diagnostics, firmware checks, pool reads, and pool writes when the configured `asic-rs` MCP path is available.

## Scope Boundary

`asic-rs` owns miner access, miner control, miner configuration evidence, and runtime data collection.

`miner-report-printing` owns printable reports, text-only report formatting, one-report-per-miner structure, tape-to-miner rules, and physical printer semantics.

Rules:

- If Nick asks for a printed report, printable report, text-only report, one report per miner, paper report, tape-to-miner report, packing report, or shipping note attached to ASIC hardware, use `miner-report-printing` for the report workflow and formatting.
- In those report workflows, use `asic-rs` only as the preferred data source for live miner identity, status, pools, shares, fans, temps, and hashboards.
- Do not define print behavior, printer-job verification, per-miner tape report templates, or printable formatting rules in this skill.
- Do not call chat text a printed report. That rule belongs to `miner-report-printing`, but `asic-rs` users must not contradict it.

## General ASIC Workflow

Rules:

- Use the `asic-rs` MCP path first for discovery, identity checks, status, diagnostics, current pool reads, and pool writes when supported.
- If MCP does not expose a needed runtime field or control action, report the exact MCP limitation and use a family-specific web/API/LAN fallback only for the targeted miner.
- Do not invent pool endpoints, payout addresses, worker prefixes, passwords, backup pools, model strings, serials, MAC addresses, locations, or runtime status.
- Read identity and current configuration before changing anything.
- After any write, reread saved config and runtime state when possible.
- If a miner is unreachable, say so plainly and separate live facts from last-known facts.

## Nick Default Pool Meaning

When Nick says `my pools`, `Nick's pools`, `MegaMiner pools`, `RD pools`, `default pools`, `set my pools`, or `put my pools on it`, treat it as a request to replace the miner's full pool list with Nick's private default template.

Important:

- Do not infer Nick's desired pool template from the pools currently on the miner. Current pools may belong to a customer, seller, test account, or previous owner.
- Do not merely expand or rewrite the worker on current third-party pool URLs.
- Load the exact default pool template from private workspace notes, currently `TOOLS.md` under `Nick Default SHA256 Miner Pools`, or from a more recent trusted local note if Nick updates it.
- Exact payout addresses, worker prefixes, and passwords belong in private workspace notes, not in this reusable skill body.

## Pool Write Workflow

Use this when Nick asks to set or rewrite miner pools.

Rules:

- For Nick's direct commands like `set my pools`, `set those pools`, `fix the pools`, `put my pools on it`, or after Nick says he plugged in a miner and set its pools, treat the request as an action request. If the target miner is inferable from current context, write the pools, then verify saved config and runtime share evidence before saying it is done.
- Read the current miner identity and existing pool config before changing pools.
- Use pool details from Nick's active request, Nick's private local default pool notes, a recently verified live config, or trusted private workspace notes. If those are missing, ask Nick before writing pools.
- Preserve the miner MAC suffix convention already used for Nick's ASIC workers when the selected pool template requires a per-miner worker name. The usual format is lowercase MAC hex with separators removed unless the miner/backend proves it requires another format.
- If a current pool worker contains a literal template such as `${miner.mac:clean}`, replace it with the target miner MAC suffix only as part of applying the intended template.
- If `asic-rs` does not support the target firmware/backend for pool writes, report the exact MCP blocker and use a family-specific web/API fallback only for the explicitly targeted miner.
- Verify the saved pool config after the write when possible.
- Verify the primary pool is active/alive and accepting shares before calling the pool write complete. If the primary is down but a backup is active and accepting shares, say that plainly instead of calling the primary healthy.
- If factory-resetting a resale miner afterward, mention that reset removes custom pool settings and restores default pools.

## Scrypt Pool Write Workflow

Use this when Nick asks to set pools on Scrypt miners such as Antminer L3+, DG1, or similar Litecoin/Dogecoin/Scrypt ASICs.

Rules:

- Read the current miner identity and existing pool config before changing pools.
- Use pool details from Nick's active request, a recently verified live config, or trusted private workspace notes. If those are missing, ask Nick before writing pools.
- If Nick asks for his default Scrypt pool, retrieve the current default template from trusted private workspace notes or a verified live miner config, then confirm the pool endpoint is still current when internet access or official pool documentation is available.
- Preserve the miner MAC suffix convention already used for Nick's ASIC workers when the selected pool template requires a per-miner worker name.
- Verify the primary pool is active/alive and accepting shares before calling the write complete.
- If factory-resetting a resale miner afterward, mention that reset removes custom pool settings and restores default pools.

## Evidence To Collect

For miner status, diagnostics, pool work, or when supporting another report skill, collect the live fields that are available:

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
- Full worker string used.
- Whether MCP or fallback performed the write.
- Runtime alive/active/share evidence when available.

For Nick default pool-write confirmations, keep the report short and proof-oriented: IP, model, worker suffix, active pool, accepted shares, hashrate, and any pool endpoints that remain dead.

If a pool write or miner control command fails or returns an inconsistent result:

- Report the exact command/tool path used.
- Report the exact blocker or inconsistent response.
- Recheck live miner state when possible before deciding whether the command took effect.
- If live readback proves the action succeeded despite a false/error response, say that plainly and include the readback evidence.
