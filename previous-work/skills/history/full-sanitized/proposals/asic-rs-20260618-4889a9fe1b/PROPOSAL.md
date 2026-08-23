---
name: "asic-rs"
description: "Miner reports print physically when requested"
status: proposal
version: "v1"
date: "2026-06-18T04:37:31.030Z"
---

# ASIC RS Skill Update Proposal

## Purpose

Use this workflow for ASIC miner discovery, diagnostics, pool reads/writes, and miner status reports.

## Pool Write Workflow

- Use the asic-rs MCP path first for discovery, identity checks, current pool reads, and pool writes when supported.
- Read the current miner identity and existing pool config before changing pools.
- Do not invent pool endpoints, payout addresses, worker prefixes, passwords, or backup pools.
- Use pool details from Nick's active request, a recently verified live config, or trusted private workspace notes. If those are missing, ask Nick before writing pools.
- Preserve the miner MAC suffix convention already used for Nick's ASIC workers when the selected pool template requires a per-miner worker name. The usual format is lowercase MAC hex with separators removed unless the miner/backend proves it requires another format.
- If asic-rs does not support the target firmware/backend, report the exact MCP blocker and use a family-specific web/API fallback only for the explicitly targeted miner.
- After writing pools, reread saved config and runtime pool state when possible.
- Verify the primary pool is active/alive and accepting shares before calling the write complete.
- If factory-resetting a resale miner afterward, mention that reset removes custom pool settings and restores default pools.

## Text-Only Miner Reports

When Nick asks for a text-only miner report:

- Produce plain text only. Do not create or attach PDF, HTML, screenshots, or images unless Nick explicitly asks for them.
- Keep each miner's report separate.
- If Nick asks for one report per miner, send or print one distinct report per miner.
- Do not include `1 of 2`, `2 of 2`, or references to other miners when Nick says the reports will be taped to miners or asks for no mention of the other miner.
- Do not compare one miner to another on a per-miner tape report. Use only that miner's identity, current status, evidence, pool info, and action.
- Make the text easy to print: short headings, no tables that wrap badly, no long prose, no emojis.

## Printing Semantics

When Nick says `print`, `printable`, `paper`, `tape to the miner`, or similar:

- Treat `print` as physical printer output, not just generating text in chat.
- First create the plain-text report content.
- Then attempt to send it to an available printer using local printing tools when possible.
- Verify the print job was accepted by the print system before saying it was printed.
- If no printer is configured, offline, or the print command fails, say that plainly and provide the exact text report in chat as fallback.
- Never imply a report was physically printed unless a printer job was submitted successfully.

## Reporting Back

When successful pool work completes, report:

- IP, detected model/backend, and MAC suffix used.
- Pool endpoint used.
- Full worker string used.
- Whether MCP or fallback performed the write.
- Runtime alive/active/share evidence when available.

When successful physical printing completes, report:

- Which miner report was printed.
- Printer name if known.
- Job id if available.
- Any miner that could not be printed and why.
