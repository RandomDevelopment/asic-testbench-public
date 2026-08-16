# Previous Work Inventory

Do not place raw previous-work folders inside this repository if they contain customer information, credentials, real pool configuration, private firmware, or other material that must not enter future public Git history.

Keep the raw folder in a private repository or a non-Git sibling directory on the Codex server. Copy selected material into ASIC Testbench only after review.

## Inventory Table

| Source or path | Type | Purpose | Sensitive data | Still useful | Intended destination or action |
|---|---|---|---|---|---|
| Pending | Script, report, log, database, fixture, or document | Pending | Unknown | Unknown | Review |

## Material to Locate

- Bash miner-testing scripts.
- PowerShell pool and firmware scripts.
- ASIC.rs captures and command examples.
- Miner-testing skill instructions.
- Existing database rows or inventories.
- Text and PDF report templates.
- Printer scripts and queue-recovery procedures.
- Healthy S21 test logs.
- Dead-fan, dead-hashboard, failed-chain, and dead-chip logs.
- VNish, stock Bitmain, Braiins OS, LuxOS, and other firmware responses.
- HashCore Toolkit and Braiins Toolbox commands and outputs.
- Pause, resume, stopped-state, and print-completion evidence.

## Replay Samples

A replay sample is a saved device response, log, or workflow artifact used to test ASIC Testbench without a live miner. Public replay samples preserve useful response structure and fault evidence while replacing credentials, customer details, pool workers, serial numbers, MAC addresses, and real addresses with deterministic test values.
