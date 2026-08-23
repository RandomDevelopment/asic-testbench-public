---
name: asic-rs
description: Trigger and playbook for using the configured asic-rs MCP server to discover ASIC miners, read miner data, and safely update pools. Use when Nick wants miners found on LAN, pool settings applied, MAC-based worker names, firmware/status checks, or repeatable miner-config workflow.
---

# ASIC miner management via asic-rs MCP

Use this skill when Nick wants miner discovery, direct-IP miner inspection, firmware/status checks, or pool changes on local-network ASICs.

This skill is intentionally slim: the actual miner operations should go through the configured MCP server `asic-rs` (`asic-rs-mcp`) whenever available. Do not duplicate MCP behavior with local scripts unless the MCP path is unavailable or clearly insufficient.

## MCP-first rule

Prefer the `asic-rs` MCP tools for:

- `scan_network` / `listen_for_miners` for discovery
- `get_miner`, `get_miner_data`, `get_fleet_data` for identity and health
- `get_firmware_version`, `get_pools`, `get_hashboards`, `get_hashrate`, `get_is_mining`, `get_messages` for diagnostics
- `set_pools`, `restart_miner`, `set_fault_light`, `pause_mining`, `resume_mining`, `set_wattage_limit` only when Nick explicitly asked for that action and the target is in scope

If MCP fails, report the MCP error plainly. Use direct miner probes such as cgminer API, LuCI, `nmap`, or `nc` only as a fallback diagnostic path, and label them as fallback evidence.

## Local MCP registration

OpenClaw registry entry:

- Server name: `asic-rs`
- Command: `/home/user/.cargo/bin/asic-rs-mcp`
- Config: `/home/user/.openclaw/workspace/config/asic-rs-mcp.toml`
- Source checkout: `/home/user/.openclaw/workspace/tools/asic-rs-mcp`

The MCP server is from Brett Rowan / s0kil’s `asic-rs-mcp` project and wraps `asic-rs`.

## Freshness rule

Before substantive ASIC work, check whether the live MCP wrapper and Rust dependencies are fresh:

```bash
/home/user/.openclaw/workspace/skills/asic-rs/scripts/update-asic-rs-mcp.sh --check
```

For pool writes, factory reset attempts, new-model support, backend oddities, or unsupported-control surprises, refresh before continuing when it is safe to do so:

```bash
/home/user/.openclaw/workspace/skills/asic-rs/scripts/update-asic-rs-mcp.sh --apply
```

The helper updates `/home/user/.openclaw/workspace/tools/asic-rs-mcp`, runs `cargo update`, rebuilds, and installs `/home/user/.cargo/bin/asic-rs-mcp`. It does not restart OpenClaw or kill existing MCP subprocesses, so already-running MCP processes may still use the old binary until a new server subprocess starts. If refresh fails, report the exact blocker and continue with the current MCP only when the requested action remains safe.

Lifecycle note: `asic-rs-mcp` processes are MCP server subprocesses, not OpenClaw subagents. If many copies accumulate, inspect their parent process, age, sockets, and current activity before cleanup. Do not add "manual subagent ending" steps to miner workflows; fix persistent process buildup in the OpenClaw/Codex MCP runtime or MCP projection config.

## Safety rules

- Discover/read first. Write second.
- For known IPs, inspect only the miners Nick explicitly names.
- Do not drift into unrelated miners or side devices during discovery.
- Respect explicit exclusions. Current standing exclusion: do not touch `192.0.2.130` unless Nick explicitly asks for it.
- Before changing pools, capture current IP, MAC, detected model/backend, firmware when available, and current pool config when supported.
- Do not run destructive/control tools (`set_pools`, restart, pause/resume, wattage changes, fault light changes) unless Nick’s instruction clearly authorizes that exact action.
- If a backend returns unsupported for a control action, report the blocker instead of faking it through browser clicks.
- If a miner needs browser-only handling, say so and use the browser path separately.

## Local firmware archive

Use `firmware/whatsminer/` as the skill-local repository for WhatsMiner firmware files Nick wants retained for later use. Read `firmware/whatsminer/MANIFEST.md` before discussing or using any archived firmware.

Current archived M3x/H6OS firmware:

- `firmware/whatsminer/Whatsminer-M3x-ALL-h6os-full-20250214.16.bin`
- SHA256: `af824d15546e25ec4291214fb98ba3e72b32ebc2ee06ad407db081783deac93f`
- Support context: MicroBT support said public `Whatsminer-all-20260416.14.bin` is only for newer CB6 control boards with chip type newer than `1958`; this archived file was provided separately as an H6OS/M3x firmware.

Current official public M3x/M5x/M6x firmware, CB6/H616 only:

- `firmware/whatsminer/Whatsminer-all-20260416.14-CB6-H616-only.bin`
- SHA256: `2ce8abd1b33b48f06dbcda6b94209edcdb6aece202-555-0100d1bac3b82d19125`
- Source metadata: `firmware/whatsminer/official-whatsminer-supportfilesmenu-2026-05-30.json`
- Do not flash this to H6OS/H6/H3 boards. The official notes say it supports only H616 / CB6 type boards.

Firmware update rule: if Nick asks whether miners should be updated and a board-compatible firmware file is newer than the installed firmware, treat updating as the normal recommendation, not as something to avoid merely because the unit is stable. The date in WhatsMiner firmware filenames is meaningful. Still verify compatibility first: model family, control board, support notes, current firmware, pools, hashrate, hashboards, fans, and messages.

Firmware flashing is disruptive and requires Nick to explicitly request that exact action. When authorized, flash one miner first, watch it through reboot and tuning, verify pools did not reset, confirm it returns to expected hashrate, then continue with additional same-scope miners.

## Nick default pool template

Primary:
- URL: `stratum+tcp://pool1.example.invalid:3333`
- User: `REDACTED_POOL_ACCOUNT.BuyMinersFromMegaMiner.Market.${minermac}`
- Pass: `X`

Secondary:
- URL: `stratum+tcp://pool2.example.invalid:3333`
- User: `REDACTED_POOL_ACCOUNT.BuyMinersFromMegaMiner.Market.${minermac}`
- Pass: `x`

Tertiary:
- URL: `stratum+tcp://pool3.example.invalid:3333`
- User: `REDACTED_POOL_ACCOUNT.BuyMinersFromMegaMiner.Market.${minermac}`
- Pass: `x`

`minermac` means lowercase MAC hex with separators removed unless the miner/backend proves it requires another format.

## Credentials

Default assumptions are encoded in `/home/user/.openclaw/workspace/config/asic-rs-mcp.toml`:

- Antminer-family: `root/root`
- WhatsMiner: `admin/admin`
- Braiins/Marathon: `root/root`
- VNish: password `admin`
- EPic: password `letmein`

If auth fails and Nick has not provided an override, report the exact auth blocker instead of guessing.

## Recommended workflows

### Known miner IP

1. Use MCP `get_miner` or `get_miner_data` for the exact IP.
2. Use targeted MCP reads for the requested facts: firmware, pools, hashrate, hashboards, fans, messages, etc.
3. If identity is incomplete but the miner is reachable, use read-only fallback probes such as cgminer `devdetails` on port `4028` and report that method.
4. Only use MCP control/write tools after Nick explicitly requested the change.

### Unknown miner IP

1. Use Nick’s default LAN range `192.0.2.220/22` unless he gives a narrower target.
2. Use MCP `scan_network` or `listen_for_miners`.
3. Confirm discovered miners and scope before any write.
4. Apply pool changes only to the miners clearly in scope.

### Bench-prep / ready-to-unplug flow

Nick’s bench-test process for miners being prepared to leave his hands is:

1. Reset miner.
2. Wait for it to come back.
3. Check firmware against the newest known board-compatible firmware in `firmware/whatsminer/` and trusted vendor/support metadata.
4. If a newer compatible firmware exists, update it, wait through reboot and tuning, and verify pools afterward.
5. Set or reapply pools.
6. Watch hashing for 30 minutes.
7. Verify the unit hashes within 10% of expected hashrate or better for the full 30-minute window before calling it done. Treat the pass threshold as at least 90% of expected hashrate unless Nick gives a stricter threshold.

Do not ask Nick to restate this once the miner task is in motion; execute it safely with MCP reads/control tools and minimal fallback probes as needed.

## Verification expectations

After pool writes:

- Re-read pools with MCP.
- If the first read is empty, stale, or partially merged, wait briefly and re-read before declaring failure.
- Compare final intended URLs/usernames, not one immediate raw object dump.
- Do not call verification clean if expected pools are duplicated or stale extra pools remain mixed in.

## Hashing errors and fault diagnosis

When a miner is hashing badly or reporting errors, do not guess from the pool screen alone.

Use MCP reads first for hashrate, hashboards, fans, messages, pools, and mining state. If MCP does not expose enough detail, use family-specific fallback probes and label them as fallback evidence.

For Avalon miners, inspect cgminer API fields such as `devs`, `summary`, `stats` or `estats`, and `pools` before suggesting repair steps. Interpret Avalon codes carefully:

- `ECHU` non-zero = hashboard error-correction trips on that chain
- `ECMM` non-zero = MM/control-layer fault
- `CRC` non-zero = communication corruption on the chain/control path
- `ECHU=0`, `ECMM=0`, and `CRC=0` means the miner is not currently showing the classic Avalon coded chain/controller fault

Translate results into plain English for Nick:

- what the miner is doing
- what the reported codes mean
- what is not indicated
- the next smallest meaningful check

## Output expectations

When successful, report per miner:

- IP
- MAC
- detected model/backend
- firmware/version when relevant
- identity method used: MCP vs fallback probe
- old pool summary when a write is involved
- new pool summary when a write is involved
- whether write verification succeeded

When blocked, still report per miner:

- IP or subnet
- whether the host was reachable if known
- whether MCP returned a miner object
- exact blocker/error
- any fallback evidence used
