---
name: "miner-testing"
description: "Always pause/verify miners after completed tests"
status: proposal
version: "v1"
date: "2026-08-09T19:27:21.886Z"
---

# Proposed miner-testing update

Add this rule to the miner-testing skill closeout flow:

## Always Pause When Done

When a miner test is done, regardless of outcome, attempt to pause or stop the miner unless Nick explicitly says to keep it running.

- Applies to pass, fail, blocked, contaminated, or aborted test conclusions.
- Use `asic-rs` pause/stop controls first when supported.
- If the control call returns failure, do not trust the return code alone. Reread miner state through `asic-rs`.
- The closeout is acceptable only when readback verifies one of these non-mining states:
  - `is_mining=false`;
  - stopped/paused/sleep/failure state with `0 TH/s`;
  - `0 W` or equivalent non-power draw from the miner API.
- If the miner remains mining or power draw is still present after pause/stop, warn Nick immediately and do not say the test is fully complete.
- Final completion messages for miner testing must include the verified post-test state, such as `stopped, 0 W`, `paused, 0 W`, or the exact blocker if pause could not be verified.

This rule is in addition to preserving the pre-pause mining snapshot for passing reports. Do not overwrite pass-report hashrate, wattage, or efficiency with post-pause zeros.
