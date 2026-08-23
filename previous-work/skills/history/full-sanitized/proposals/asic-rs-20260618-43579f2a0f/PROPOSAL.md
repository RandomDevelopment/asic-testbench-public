---
name: "asic-rs"
description: "Text-only per-miner status reports"
status: proposal
version: "v1"
date: "2026-06-18T02:41:39.479Z"
---

# ASIC RS Skill

Use this skill for ASIC/miner discovery, status checks, diagnostics, firmware checks, pool reads, and pool writes when the configured `asic-rs` MCP path is available.

## General ASIC Workflow

Rules:
- Use the asic-rs MCP path first for discovery, identity checks, status, diagnostics, current pool reads, and pool writes when supported.
- If MCP does not expose a needed runtime field or control action, report the exact MCP limitation and use a family-specific web/API/LAN fallback only for the targeted miner.
- Do not invent pool endpoints, payout addresses, worker prefixes, passwords, backup pools, model strings, or locations.
- Read identity and current configuration before changing anything.
- After any write, reread saved config and runtime state when possible.

## Scrypt Pool Write Workflow

Use this when Nick asks to set pools on Scrypt miners such as Antminer L3+, DG1, or similar Litecoin/Dogecoin/Scrypt ASICs.

Rules:
- Read the current miner identity and existing pool config before changing pools.
- Use pool details from Nick's active request, a recently verified live config, or trusted private workspace notes. If those are missing, ask Nick before writing pools.
- If Nick asks for his default Scrypt pool, retrieve the current default template from trusted private workspace notes or a verified live miner config, then confirm the pool endpoint is still current when internet access or official pool documentation is available.
- Preserve the miner MAC suffix convention already used for Nick's ASIC workers when the selected pool template requires a per-miner worker name. The usual format is lowercase MAC hex with separators removed unless the miner/backend proves it requires another format.
- Verify the primary pool is active/alive and accepting shares before calling the write complete.
- If factory-resetting a resale miner afterward, mention that reset removes custom pool settings and restores default pools.

## Reporting

When successful pool work is completed, report:
- IP, detected model/backend, and MAC suffix used.
- Pool endpoint used.
- Full worker string used.
- Whether MCP or fallback performed the write.
- Runtime alive/active/share evidence when available.

For printable miner status reports:
- Default to plain text in the chat, not PDF/HTML/attachments, unless Nick explicitly asks for a file.
- Produce one distinct report per miner, not a combined multi-miner report.
- Make each report suitable to print or copy and tape to that exact miner.
- Put the miner identity at the top: IP, model, MAC, worker suffix, prepared timestamp.
- Include current verdict, hashrate, share counts, fan RPMs, board/chip temps, chip/board status, active pool, worker string, and short action note.
- Keep wording compact and operational. Avoid decorative formatting that will not print cleanly.
- If a miner is on a watch list, state the concrete reason and the physical next check.
- Mention evidence source briefly: MCP first, fallback API only where MCP did not provide the needed runtime field.
