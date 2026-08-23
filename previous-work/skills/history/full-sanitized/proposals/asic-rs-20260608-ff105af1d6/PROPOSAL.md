---
name: "asic-rs"
description: "Add Nick Scrypt pool default"
status: proposal
version: "v1"
date: "2026-06-08T17:55:58.394Z"
---

# Proposed update to asic-rs skill

Add a Scrypt/L3+/DG1 default pool template next to the existing SHA256 pool template.

## Nick default Scrypt pool template

Use this when Nick asks to set pools on Scrypt miners such as Antminer L3+, DG1, or similar Litecoin/Dogecoin/Scrypt ASICs, unless he gives a different pool template in the same request.

Primary:
- URL: use the current NiceHash website Scrypt stratum endpoint. Current known working endpoint from 2026-06-08: `stratum+tcp://pool1.example.invalid:3333`
- User: `REDACTED_POOL_ACCOUNT.BuyMinersFromMegaMiner.Market.${minermac}`
- Pass: `X`

`minermac` means lowercase MAC hex with separators removed, same as the SHA256 template, unless the miner/backend proves it requires another format.

## Verification rule

For Scrypt pool writes:
- Read current miner identity and pool config first through asic-rs MCP when supported.
- If the miner firmware is unsupported by MCP, report the exact MCP blocker and use a family-specific web/API fallback only for the explicitly targeted miner.
- After writing, reread saved config and runtime pool state when possible.
- Verify the NiceHash Scrypt pool is active/alive and accepting shares before calling the write complete.
- If factory-resetting a resale miner afterward, note that reset removes this worker/pool template and restores default pools.

## Reporting rule

When successful, include:
- IP, detected model/backend, and MAC suffix used.
- Scrypt URL used.
- Full worker string used.
- Whether MCP or fallback performed the write.
- Runtime alive/active/share evidence when available.
