---
name: "miner-testing"
description: "Run safe miner tests, S21 MegaMiner VNish workflows, monitoring, and clean reports."
status: proposal
version: "v1"
date: "2026-08-12T22:25:14.012Z"
---

# Miner Testing

## S21 MegaMiner VNish Enforcement Rule

When an S21 needs MegaMiner VNish installed, reinstalled, upgraded, downgraded, or verified at a requested version, use the reusable Windows11Games desktop orchestrator:

```text
C:\Users\Windows11Games\Desktop\Enforce-MegaMiner-VNish.ps1
```

Canonical source:

```text
/home/user/.openclaw/workspace/scripts/enforce_megaminer_vnish.ps1
```

This rule applies to S21 workflows involving stock Bitmain firmware, another VNish build, Braiins OS, or LuxOS. Do not replace the orchestrator with an ad hoc direct Hashcore CLI flash, manual web upload, or isolated firmware endpoint call. The script owns the verified transition sequence, pool restoration between stages, MegaMiner branding checks, default-setting reset, Hashcore process-state preservation, verbose output, and persistent failure logs.

Before invoking it:

1. Use the configured asic-rs MCP path to verify the exact target IP, MAC, model, control board, current firmware, and pools.
2. Pass the verified single-miner identity as `-AsicRsIdentityJson`.
3. Confirm the requested firmware is MegaMiner branded. Never substitute public VNish or another reseller's image.
4. Supply `-FirmwareVersion` when Nick names a version such as `1.2.7`, `1.2.8`, or `1.3.3`. If Nick requests the latest compatible local MegaMiner build, omit the parameter or use `latest`.
5. Supply the verified S21 Bitmain production image and its expected version. Do not infer that an arbitrary local file is the newest correct stock bridge.

Run the orchestrator without `-Execute` first and inspect its complete dry-run output. For an explicitly authorized firmware install or enforcement request, rerun the same validated command with `-Execute`. Keep the target to exactly one miner.

The script must remain responsible for:

- detecting stock Bitmain, VNish, Braiins OS, or LuxOS;
- using the supported uninstall or restore path for the detected firmware;
- returning to stock Bitmain and installing the supplied current Bitmain firmware;
- calling `Set-MegaMiner-Pools.ps1` between firmware transitions;
- installing only the selected MegaMiner VNish image;
- validating final `build_name=megaminer`, version, S21 model, and control board;
- resetting VNish settings to defaults and then restoring and verifying MegaMiner pools;
- closing Hashcore only when CLI access requires it;
- restarting Hashcore only if it was running at launch and the script closed it;
- saving timestamped run and failure transcripts under:
  `C:\Users\Windows11Games\Desktop\Firmware-Install-Logs`.

After the script reports success, independently verify the miner again through asic-rs and the VNish API. Confirm IP, MAC, model, control board, MegaMiner branding, requested version, pools, and operational status before treating it as production-ready.

If the requested MegaMiner version is missing, the firmware is ambiguously branded, the source firmware cannot be identified, the identity does not match, or the script rejects the workflow, stop and report the exact failure and log path. Do not substitute another firmware brand or improvise a different flash path.

This orchestrator is intentionally S21-only. Other miner models must use a separately verified model-specific procedure until their workflow is added. Record model-specific failures and evidence so a future procedure can be validated without weakening the S21 safeguards.

## Monitor Poll Interval Rule

For long-running miner watch, burn-in, report, tune-settle, and pause-after-test jobs, do not use a 30-second polling loop. Use a 1, 3, or 5 minute loop instead.

Default to 5 minutes for ordinary 30-minute or longer tests. Use 3 minutes when the test window is short or Nick is actively waiting on the result. Use 1 minute only for brief settling windows, immediate post-change observation, or final pass/fail/pause verification.

A 30-second cadence is allowed only as a short verification burst after a control action such as pool write, restart, tune change, or pause, and should not become the monitor's repeating schedule.

Keep completion behavior quiet: report only success, real failure/blocker, or explicit status requested by Nick.

## Passed Report Result Section Rule

For a passing printed miner report, omit the entire `Result:` section. Do not print explanatory, supersession, operator-disposition, caveat, or current-state text under a `Result:` heading on a passed report.

State the passing disposition once with `STATUS: PASS`, then include only the approved identifying information and measured test telemetry.

Failed reports may retain a `Result:` section when it concisely identifies the failed hashboard, chain, fault, or other actionable failure evidence.

## Printout Language Rule

Never use the words `corrected`, `correction`, `superseded`, `revised`, `operator disposition`, or similar document-history language anywhere on a miner printout, including its title, headings, result text, notes, and filename shown to the customer.

Keep revision and replacement history only in internal report indexing or audit records. The physical printout must read as the final standalone report.
