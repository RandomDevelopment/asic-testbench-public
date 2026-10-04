# Current Physical Test Workflow

This document records the approved Phase 0 baseline. It describes intended behavior, not yet-production-safe implementation. The accepted implementation boundaries are indexed in [ADR index](../adr/index.md); Nick Foster accepted the records on 2026-10-03. This does not claim that the implementation or hardware behavior has been verified.

## Workflow

1. **Choose discovery scope.** Scan a configured subnet or an operator-defined address range.
2. **Discover and observe.** Use ASIC.rs and supported adapters to collect IP, MAC address, serial number, model, control board, firmware, board state, and other available evidence.
3. **Record physical facts.** Record chassis sticker rating and owner when available. Missing values remain unknown and do not stop the application. An attributed operator amendment can be made later.
4. **Check history.** Search the local database, prior test runs, saved observations, and miner logs. A prior test is shown but does not prevent a retest.
5. **Select the desired result.** Choose the configuration profile and desired firmware: MegaMiner VNish, another VNish distribution, Braiins OS, LuxOS, stock firmware, or supported user-supplied firmware.
6. **Normalize firmware.** Use an explicit source-to-target driver. A transition may use an intermediate stock state. When required by a firmware driver, apply working pools between transition stages.
7. **Apply pools and settings.** Replace the complete pool list and apply the selected configuration template. Read back saved configuration.
8. **Resume and verify.** Ensure the miner is not left paused. Read back runtime state before evaluating hardware.
9. **Fail fast during startup.** Stop waiting when evidence proves a terminal failure, including a dead or missing fan, dead or missing hashboard, failed ASIC-chain detection, or unsafe temperature.
10. **Start the timed test.** Start the normal timer only after startup succeeds.
11. **Require continuous operation.** A normal PASS requires 30 continuous minutes under the selected profile. An interruption cannot be counted toward that interval.
12. **Evaluate and report.** Produce a deterministic result and preserve the supporting observations, logs, samples, configuration readback, and firmware identity.
13. **Print.** Submit the report when printing is configured and track the exact print job to completion.
14. **Pause and verify stopped.** Every terminal workflow attempts to pause the miner and verifies the best available stopped-state evidence.

## Identity and Sticker Rating

A missing sticker rating does not block discovery, firmware selection, configuration, testing, or reporting. The report shows that the rating is unknown.

An operator may later add or correct a sticker rating or other physical fact. The application preserves the original report and produces a new report version with the amendment, actor, time, and reason.

A missing sticker rating is different from unresolved target identity. Before a write, ASIC Testbench must still prove that the exact intended miner is locked and targeted. It must never turn a scan range into a write target list.

## Terminal Faults

When a terminal fault is proven before the 30-minute test completes, ASIC Testbench does not waste power waiting for the timer. It:

1. Stops the timed workflow.
2. Saves the exact fault evidence.
3. Generates a useful FAIL report.
4. Prints when configured.
5. Pauses the miner.
6. Verifies that it stopped.

A report or printer failure never prevents the final pause attempt.

## Outcomes

- **PASS:** The selected deterministic criteria were satisfied for 30 continuous minutes.
- **FAIL:** Saved evidence proves a terminal hardware or performance failure.
- **BLOCKED:** A required operation cannot proceed safely, such as unresolved exact-target identity or an unsupported firmware transition.
- **ABORTED:** An operator deliberately stopped the workflow.
- **CONTAMINATED:** The intended test interval or environment was invalidated and cannot support a PASS.
