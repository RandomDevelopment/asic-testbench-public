---
name: "asic-rs"
description: "Do not call WhatsMiner low-power paused"
status: proposal
version: "v1"
date: "2026-06-08T19:56:40.676Z"
---

# ASIC miner management via asic-rs MCP

## WhatsMiner Pause / Stop Precision

When Nick asks to pause, stop, or cool off a WhatsMiner, do not treat `Low` power mode as paused.

Rules:
- `set_low_power` / Low mode is only a power-mode change. It may continue hashing and must not be reported as paused or stopped.
- Before reporting a WhatsMiner as paused/stopped, verify with live evidence: raw summary hashrate `0`, board frequency `0`, target hashrate `0`, chip temps `0` or boards inactive, or the miner/control API becomes unreachable after a confirmed stop command.
- If MCP `pause_mining` returns `success:false`, report that directly and use a vendor-specific fallback only when Nick's request clearly authorizes stopping/cooling.
- For older WhatsMiner V2 API firmware where available, the real stop command is privileged `power_off`. It stops mining and turns off power-board output while leaving the control-board path subject to firmware behavior.
- After `power_off`, recheck immediately and again after a short wait. If the miner auto-resumes, say so plainly; do not keep toggling config or power modes.
- Never call `Low` mode `paused`, `stopped`, or equivalent in user-facing reports.

Concrete correction from 2026-06-08: Nick corrected an M30S report with `low != paused`. The miner in Low mode was still mining. The correct follow-up used the WhatsMiner privileged API `power_off`, then verified `0.00 TH/s`, frequency `0`, target `0`, chip temps `0`, and later no response from MCP, ping, port 4028, or port 80.
