---
name: "asic-rs"
description: "Add Scrypt pool workflow"
status: proposal
version: "v2"
date: "2026-06-09T13:54:18.069Z"
---

# ASIC RS Skill

## Scrypt Pool Write Workflow

Use this when Nick asks to set pools on Scrypt miners such as Antminer L3+, DG1, or similar Litecoin/Dogecoin/Scrypt ASICs.

Rules:
- Use the asic-rs MCP path first for discovery, identity checks, current pool reads, and pool writes when supported.
- Read the current miner identity and existing pool config before changing pools.
- Do not invent pool endpoints, payout addresses, worker prefixes, passwords, or backup pools.
- Use pool details from Nick's active request, a recently verified live config, or trusted private workspace notes. If those are missing, ask Nick before writing pools.
- If Nick asks for his default Scrypt pool, retrieve the current default template from trusted private workspace notes or a verified live miner config, then confirm the pool endpoint is still current when internet access or official pool documentation is available.
- Preserve the miner MAC suffix convention already used for Nick's ASIC workers when the selected pool template requires a per-miner worker name. The usual format is lowercase MAC hex with separators removed unless the miner/backend proves it requires another format.
- If asic-rs does not support the target firmware/backend, report the exact MCP blocker and use a family-specific web/API fallback only for the explicitly targeted miner.
- After writing pools, reread saved config and runtime pool state when possible.
- Verify the primary pool is active/alive and accepting shares before calling the write complete.
- If factory-resetting a resale miner afterward, mention that reset removes custom pool settings and restores default pools.

## Reporting

When successful, report:
- IP, detected model/backend, and MAC suffix used.
- Pool endpoint used.
- Full worker string used.
- Whether MCP or fallback performed the write.
- Runtime alive/active/share evidence when available.
