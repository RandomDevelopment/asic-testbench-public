# Previous Work Inventory

Inventory completed 2026-08-22 from the active OpenClaw controller, its durable skill history, relevant Proxmox guests, and the existing Git branches.

The original draft inventory in pull request 2 inspected only the Windows Codex checkout on 2026-08-16. It correctly found planning documents but no operational artifacts in that checkout. This broader sweep preserves that negative result while superseding its conclusion that no prior implementation was available.

Do not place raw previous-work folders in Git when they contain customer information, credentials, real pool configuration, payout addresses, private firmware, internal infrastructure details, or live miner evidence.

The working copy uses an ignored `previous-work-private/` tree for exact exports. Public-safe material is curated into `previous-work/` only after review.

## Inventory Table

| Source or path | Type | Purpose | Sensitive data | Still useful | Disposition |
|---|---|---|---|---|---|
| OpenClaw VM 111 workspace root | 6 Python and Bash scripts | Early pyasic checks, subnet discovery, one-miner provisioning, and pool repair | Hardcoded target IPs, subnets, pool/worker values, and default credentials | Yes, as prototypes and counterexamples | Exact files in ignored raw archive; sanitized sources tracked |
| OpenClaw VM 111 `scripts/` | 18 primary Python, Bash, PowerShell, and JavaScript files, plus tests | Current easy-test orchestration, Windows pool and firmware batches, telemetry monitoring, report finalization, notification, and sticker mapping | Real pool policy, internal VM paths, subnets, firmware details, and environment assumptions | High | Exact files in ignored raw archive; all sanitized sources and public-safe report pipeline tracked |
| Active `asic-rs`, `miner-testing`, and `windows11games-game-control` skills | Skill instructions and bundled helpers | Current access, testing, reporting, and Hashcore operating rules | Private pool file, infrastructure password in one historical helper, internal paths, and private firmware location | High | Safe skill snapshots tracked; full exact copies retained in ignored raw |
| Skill Workshop proposal store | 61 proposal directories | Complete version history with proposed content, status, scan results, and rollback content | Some proposals contain literal pools, payout addresses, internal evidence, or private links | High | Metadata, all 61 sanitized proposals, and 38 recoverable sanitized prior versions tracked; exact proposals retained in ignored raw |
| Archived miner-reporting skills | 2 routing-shim skills | Historical ownership transition into `miner-testing` | None material | Low, but useful provenance | Exact copies retained in ignored raw and summarized |
| ASIC.rs cleanup artifact | Python, Bash, Markdown | Old pool update path, customer report generator, updater, and WhatsMiner V2/V3 power controls | Credentials, payout values, broad scan ranges, and protocol magic | Medium to high | Sanitized source tracked; exact files retained in ignored raw; upstream gaps documented |
| Miner report state scripts | One-off Python correction and indexing scripts | Repair or insert specific report rows and print-job state | Real MACs, report paths, row contents, and unit evidence | Medium | Sanitized source tracked; exact files retained in ignored raw; do not generalize without rewriting |
| Miner report state and diagnostics | Text, JSON, SQLite, logs, printer records, diagnostic bundle | Passing, failing, paused, overheat, startup, dead-chip, report-correction, and print evidence | Customer/unit identity, pools, passwords, MACs, IPs, and operational history | High as replay material | Not copied into Git; select and sanitize fixtures separately |
| Windows11Games VM 108 current desktop/download scripts | 4 PowerShell files | Pool replacement, MegaMiner VNish enforcement, batch preparation, and Hashcore install wrapper | Internal paths, firmware source behavior, real bench assumptions | High | Sanitized sources tracked; exact files exported to ignored raw and hash-compared to controller copies |
| Windows11Games VM 108 `L3_Project` | 13 PowerShell files | Early L3 discovery, password probing, backup, reset, flashing, and monitoring experiments | Hardcoded IPs and MACs, password lists, firmware paths, pool backups, found credentials | Limited code reuse, high historical value | Sanitized sources tracked; exact files retained in ignored raw; never run unreviewed |
| Windows11Codex VM 113 | Repository and planning documents | Alternate checkout of ASIC Testbench | None found | Confirms no hidden implementation there | No code imported |
| Hermes VM 105 | Filesystem search | Possible older automation host | None found | No relevant miner scripts located | No code imported |
| miningrandomdevelopment VM 120 | RainbowMiner package | Third-party GPU mining management | Third-party configuration and package content | Out of scope | Excluded from ASIC testbench archive |
| CI fleet VM 130 | Filesystem search | Possible build/test host | None found | No relevant miner scripts located | No code imported |
| Git branch `agent/inventory-previous-work` | Documentation | Prior scan of the Windows Codex checkout | None | Useful negative evidence | Superseded by this cross-system inventory |

## Export Layout

```text
previous-work/
  scripts/report-pipeline/       tracked, public-safe executable code
  scripts/full-sanitized/        tracked copies of all 86 located source files
  skills/snapshots/2026-08-22/  tracked skill snapshots
  skills/history/                tracked metadata and full sanitized versions
  SANITIZATION-MANIFEST.json     source/output hashes and replacement counts

previous-work-private/           ignored from Git
  manifest.json                  hashes and non-secret file metadata
  raw/openclaw-vm111/
  raw/windows11games-vm108/
```

The ignored raw archive contained 268 files at the end of collection. Every entry is hashed in `previous-work-private/manifest.json`, so later cleanup or sanitization can prove which source file a public artifact came from.

## Coverage and Remaining Gaps

Located:

- Bash miner-testing orchestration and launchers.
- PowerShell pool, preparation, and firmware scripts.
- ASIC.rs wrappers, captures, upstream-gap notes, and fallback controls.
- Current skills, archived shims, and 61 versioned proposals.
- SQLite insertion/correction utilities and report/print artifacts.
- Healthy, failed, paused, overheat, dead-chip, and startup-failure evidence.
- Hashcore CLI usage and deployment-drift evidence.

Not located or not yet exported as public fixtures:

- A clean, complete stock Bitmain response corpus.
- Braiins OS, LuxOS, and multiple vendor firmware replay sets.
- HashCore Toolkit output that has been sanitized and licensed for redistribution.
- Braiins Toolbox output and command transcripts.
- Sanitized CUPS failure and recovery fixtures.
- Hardware power-meter evidence suitable for calibrating firmware-reported efficiency.
- A confirmed complete list of systems that may have existed before the current Proxmox inventory.

Other agents should self-confirm old behavior against current vendor tools and live disposable hardware. Archive presence is evidence of prior use, not proof of current compatibility.

## Replay Samples

A replay sample is a saved device response, log, or workflow artifact used to test ASIC Testbench without a live miner. Public replay samples preserve useful response structure and fault evidence while replacing credentials, customer details, pool workers, serial numbers, MAC addresses, and real addresses with deterministic test values.

Candidate fixture classes from the private archive:

- healthy sustained S21 and S19j Pro operation;
- stopped or paused miner with zero live fan/hash values;
- overheat and sensor-gate failure;
- missing or failed hashboard;
- dead-chip and marginal-chip indicators;
- startup connectivity without stable hashing;
- VNish branding or version mismatch;
- printer submission without confirmed completion;
- report row correction and deterministic re-render.

Every promoted fixture must retain source hash provenance and a redaction review record.

The detailed fixture definitions and updated source status are maintained in [Replay Fixture Plan](replay-fixture-plan.md).
