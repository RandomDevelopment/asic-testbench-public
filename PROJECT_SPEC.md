# ASIC Testbench Project Specification

## Why this document exists

This document is the plain-English handoff for ASIC Testbench. It captures the product idea, the lessons learned from the current garage testing workflow, the intended architecture, the expected user experience, the safety rules, and the likely implementation sequence.

It is deliberately more detailed than a normal README. A developer should be able to begin a fresh conversation, read this file and the smaller planning documents in the repository, and understand what is being built without access to the original planning chat.

This is a planning document, not an assertion that every technical choice is final. When implementation reveals a better approach, the project should record the decision in an architecture decision record and update this document.

## The short version

ASIC Testbench is a self-contained Linux application for preparing, testing, documenting, and safely stopping physical ASIC miners.

The initial real-world use case is a two-position garage test bench. An operator plugs in one or two miners, opens a browser, sees the newly discovered machines, confirms any facts that cannot be read electronically, and starts a controlled workflow. The application identifies each miner, checks its history, prepares its firmware and settings, runs a repeatable test, records evidence, produces a report, optionally prints it, pauses the miner, and verifies that it stopped.

The application should be useful to one operator testing a few miners, but its data model and workflow engine should be clean enough to support multiple benches and sites later.

The product will run as Linux OCI containers. Advanced users can install it with Docker Compose or Podman. Less technical users can import a thin VirtualBox OVA. The OVA contains a minimal Linux host, a container runtime, a bootstrap and update service, and persistent storage. It pulls the current signed stable ASIC Testbench release rather than embedding an old application release.

The planned application stack is Laravel, Livewire, MariaDB, database-backed Laravel queues, a Linux miner agent built around ASIC.rs, vendor firmware tools such as HashCore Toolkit and Braiins Toolbox, and CUPS or direct IPP printing.

## The problem being solved

Testing ASIC miners sounds simple until the process has to be repeated accurately.

A technician must determine which machines were just connected, distinguish them from machines seen previously, determine whether the chassis is actually a 188T or 200T unit, identify the current firmware, install or remove firmware when necessary, apply the correct pool and worker configuration, make sure the miner is not still paused, wait for startup, recognize early hardware failures, collect enough data for a meaningful test, generate the right report for the right physical machine, print the correct report once, and leave the machine in a safe stopped state.

The current scripts proved that this can be automated, but they also exposed the failure modes that a real product must eliminate:

- An IP address can change and is not a durable identity.
- A miner can be a duplicate from an earlier test, and duplicate testing is normal rather than exceptional.
- Firmware theory or observed hashrate can disagree with the chassis sticker.
- A controller or hashboard swap can change some identity evidence without changing the physical chassis being tracked by the operator.
- A miner can remain paused through configuration changes, which makes healthy boards appear dead if the workflow fails to resume it before testing.
- Stock firmware and aftermarket firmware expose different APIs and different levels of evidence.
- A valid boolean value can be accidentally treated as missing data.
- A location light is not the same thing as an automatic status or fault light.
- A startup failure may occur before the normal timed-test sampler runs, but it still needs a useful report.
- A printer accepting a job does not prove that a page printed.
- A failed report or print step must not prevent the electricity-saving final pause.
- Long, monolithic shell workflows are difficult to resume safely after a process or host restart.

ASIC Testbench exists to turn these lessons into a durable, visible, restart-safe product.

## Current physical workflow baseline

The approved Phase 0 workflow is documented in [docs/operations/current-workflow.md](docs/operations/current-workflow.md).

Discovery covers a configured subnet or operator-defined range. Missing sticker rating is recorded as unknown and does not stop the application; an operator can add or correct it later. Exact-target identity is still required before a miner write. The selected configuration profile determines the desired firmware, pools, settings, worker naming, and test policy.

After firmware and configuration readback, the application resumes the miner, performs fail-fast startup checks, and starts the timed test only after startup succeeds. A PASS requires 30 continuous minutes. Terminal failures produce a useful report immediately. Every terminal path attempts to print when configured, pauses the miner, and verifies that it stopped.

## Product philosophy

The core promise is not merely automation. It is trustworthy automation.

The product should make it obvious what it knows, how it knows it, what it changed, whether the change took effect, and what still requires an operator decision.

The guiding principles are:

1. Inspect first. Mutate second.
2. Identity must be proven before any write operation.
3. IP addresses locate miners but do not identify them.
4. Sticker rating, owner, serial number, controller identity, firmware identity, and observed performance are different facts.
5. Unknown data should remain unknown. The application should never manufacture certainty to keep a workflow moving.
6. A vendor tool is an execution adapter. It is not the authoritative database.
7. Every important write requires a readback when one is technically possible.
8. Every long workflow must survive a browser refresh, worker restart, container restart, or host reboot.
9. Previous test runs and reports are historical records and should not be overwritten by later retests.
10. Every terminal workflow should leave the miner stopped unless the operator explicitly selected a leave-running mode.
11. Human input is a first-class evidence source, but it should be labeled as human input and attributed to an operator.
12. Safety-critical ambiguity should block the next mutation instead of triggering a guess.

## Who the product is for

The first user is an operator who receives, repairs, evaluates, and sells ASIC miners. The operator understands miners and can read a chassis label but should not need to run shell commands, interpret raw API responses, or remember which script flag controls each stage.

Later users may include:

- Repair shops testing miners before and after board replacement.
- Brokers and resellers documenting incoming lots.
- Hosting facilities validating returned or relocated machines.
- Small operators who want a standardized burn-in and report process.
- Multi-site organizations that want local benches with centralized visibility.

The product is not intended to be a general mining farm dashboard, profitability calculator, pool proxy, wallet, or cryptocurrency custody system.

## The intended operator experience

### First boot

The operator imports the OVA or starts the Compose project. The appliance obtains an address by DHCP and shows a console screen similar to:

```text
ASIC Testbench

Status: Ready to use
Web interface: http://192.168.1.143
Local name: http://asic-testbench.local
Miner LAN: reachable
Release channel: stable
```

Fresh appliances open directly into a persistent local operator session. No console setup code, account form or shared default password blocks first use. Anyone who can reach an unprotected appliance can use its administration and saved results. Password protection is optional in Administration. Existing protected installations and hosted deployments retain login requirements. See the [development access contract](docs/development/authentication.md). Miner access still requires explicit target authorization.

Configuration remains available as needed:

1. Optional account/login protection.
2. Site name and timezone.
3. Miner network ranges.
4. Number and names of physical test slots.
5. Default test profiles.
6. Printer configuration.
7. Pool templates.
8. Firmware tools and authorized firmware packages.
9. Update channel and update policy.

The interface should explain which items are required now and which can be configured later.

### Everyday testing

The main screen is a bench view, not a generic inventory table. Each physical position is represented as a slot.

```text
Garage Slot 1
IP: 10.0.3.88
MAC: 02:60:ED:20:2A:72
Model: Antminer S21
Sticker rating: 188T, verified by Nick
History: 5 previous tests
Current state: Ready to retest

Garage Slot 2
No miner detected
```

When a newly connected miner appears, the product records discovery evidence and attempts to match it to an existing miner record. If it has been tested before, the interface says so directly and shows the most recent result. It does not refuse a retest.

Before a write or test begins, the interface shows a compact intake review:

- Current IP.
- MAC address.
- Serial number, if readable.
- Model and control board.
- Detected firmware family and version.
- Verified chassis sticker rating.
- Owner or customer.
- Previous-test count and latest result.
- Planned firmware transition.
- Planned pool and setting changes.
- Planned test profile.
- Whether a report will print automatically.

The operator should only be asked for facts that cannot be resolved safely from the miner or existing history. If a verified rating already exists for the same physical chassis, the product should present it rather than ask again.

### During a test

The operator sees a timeline and live measurements:

```text
Identity verified
MegaMiner VNish verified
Pools applied and read back
Miner resumed
Stabilization passed
Timed test: 18:32 of 30:00

Hashrate: 200.5 TH/s
Power: 3,520 W
Hashboards: 3 of 3 active
Chips: 108 / 108 / 108
Temperatures: 63 C, 65 C, 64 C
Accepted shares increasing: yes
Active faults: none
```

The screen should distinguish live operational status from the eventual test result. A test is not marked PASS merely because the miner is currently hashing.

### After a test

The result page shows:

- PASS, FAIL, BLOCKED, ABORTED, or CONTAMINATED.
- The exact reason.
- Average, final, minimum, and maximum hashrate.
- Power and temperature summary.
- Per-board and per-chain evidence.
- Firmware, settings, and pool readback.
- Report links.
- Print status.
- Final miner state.

The page must say whether the miner was verified paused and whether wattage reached zero or the best available stopped-state evidence.

## Important vocabulary

Clear terms prevent subtle implementation mistakes.

### Miner

A logical equipment record representing a physical ASIC miner over time. It may accumulate multiple IP addresses, serial observations, firmware installations, repairs, and test runs.

### Chassis

The physical unit the operator handles. The sticker rating belongs to the chassis. A controller replacement may change the serial number reported by firmware, so chassis history and controller history must not be collapsed carelessly.

### Miner observation

A timestamped set of facts read from a miner, such as IP, MAC, serial, model, firmware, control board, hashrate, boards, fans, and messages.

### Verified fact

A fact whose source and verification method are recorded. Examples include a sticker rating entered by an operator, a MAC returned by ASIC.rs, and a firmware version read after installation.

### Test run

One attempt to prepare and test one miner. A retest creates a new run even if the physical miner and test profile are unchanged.

### Bench slot

A named physical test position. A slot may later be associated with an outlet, smart plug, environmental sensor, network switch port, or printer workflow.

### Firmware transition

A controlled movement from one verified firmware state to another. Examples include Braiins OS to stock Bitmain, stock Bitmain to MegaMiner VNish, or one approved MegaMiner VNish version to another.

### Location light

An operator-controlled identify or find-miner light. It is not the same as an automatic hardware status or fault indicator.

### Status or fault evidence

Evidence derived from firmware state, messages, logs, board status, chip counts, temperature state, or other diagnostic APIs. It must not be inferred from the location light.

## System architecture

ASIC Testbench should be distributed as one product but implemented as multiple cooperating containers.

### Laravel application

Laravel owns the product and business logic. It provides:

- Authentication and user management.
- Browser interface through Blade, Livewire, and Alpine.
- Inventory and miner history.
- Bench-slot configuration.
- Test-profile configuration.
- Workflow state and orchestration.
- Operator approvals and fact verification.
- Reporting and artifact metadata.
- Printer-job history.
- Update and appliance status views.
- REST endpoints used by the internal agents.

Laravel should remain the source of truth. It decides what is allowed and records what happened. It should not implement every miner protocol directly inside web requests.

### MariaDB

MariaDB is the permanent system of record. It stores inventory, observations, tests, samples, state transitions, artifacts, reports, print jobs, users, settings, and audit records.

The initial version should use MariaDB-backed Laravel queues, cache, sessions, and locks where practical. This keeps the first deployment to one database engine. Redis and Horizon may be added later if actual scale or queue observability justifies them.

Important information must never exist only in a queue payload. The database row for a workflow should say what stage is active, what has completed, what evidence was produced, and what action is due next.

### Queue worker

The queue worker performs bounded actions outside browser requests. Examples include:

- Discovering a requested network range.
- Reading one miner.
- Running one firmware-driver stage.
- Applying one configuration change.
- Collecting one test sample.
- Evaluating stabilization.
- Generating one report.
- Submitting or checking one print job.
- Pausing and verifying one miner.

A single job should not sleep for thirty minutes. Long processes should be represented as a series of short jobs scheduled from persisted workflow state.

### Scheduler

The Laravel scheduler finds due work, reconciles interrupted runs, checks printer jobs, looks for stale locks, and dispatches the next bounded jobs.

The scheduler should be able to rebuild the actionable queue from MariaDB after the queue table is cleared or the appliance restarts.

### Miner agent

The miner agent is a Linux service with direct access to the miner LAN. It wraps ASIC.rs and any carefully scoped protocol fallbacks.

Its responsibilities include:

- Network discovery.
- Identity and telemetry reads.
- Pool reads and writes.
- Resume and pause operations.
- Board, chip, fan, temperature, power, and message reads.
- Firmware-family detection where ASIC.rs provides it.
- Structured results with explicit timeouts.

The agent should expose an authenticated internal API to Laravel. It should accept exact targets for mutations. Broad network ranges are appropriate for discovery, not for firmware or configuration writes.

The agent likely needs host networking inside the appliance so discovery and direct LAN communication work reliably. The Laravel and MariaDB containers should remain on a private container network.

### Firmware worker

The firmware worker owns vendor command-line tools and firmware-transition adapters. It is separate from the general miner agent because firmware operations have different dependencies, privileges, risks, timeouts, and evidence requirements.

Initial tools are:

- HashCore Toolkit for supported Linux firmware installation and management.
- Braiins Toolbox for supported Braiins OS restoration to stock firmware.

Future tools may include LuxOS restoration or manufacturer-specific utilities.

The worker receives a transition record with an exact IP, expected MAC, expected model, source firmware, destination firmware manifest, and allowed action. It must revalidate the target immediately before invoking a vendor tool.

### Report and print handling

Laravel can render report content, but printing should have a clear boundary. The implementation may use a dedicated print-service container or a narrowly scoped service in the application image.

Printing needs:

- PDF and text artifact generation.
- CUPS or direct IPP submission.
- Printer-job ID capture.
- Completion polling.
- Failure and timeout classification.
- Duplicate-print prevention.
- Manual-print recording.
- Optional smart-plug recovery later.

The database must distinguish report generation, job submission, job acceptance, physical completion, cancellation, and manual printing.

### Web proxy

Caddy or nginx terminates HTTP and serves the Laravel application. The appliance can initially use local HTTP and mDNS. Remote HTTPS and externally exposed deployments require an explicit security design rather than an accidental default.

## Container layout

A likely Compose project is:

```text
asic-testbench-web
asic-testbench-worker
asic-testbench-scheduler
asic-testbench-miner-agent
asic-testbench-firmware-worker
asic-testbench-mariadb
asic-testbench-caddy
```

The web, worker, and scheduler can use the same Laravel application image with different commands. The miner agent and firmware worker should have their own images because they contain different runtimes and network access.

The public distribution should not become one giant container. The OVA gives users a one-appliance experience while Compose keeps services maintainable.

## Database model in plain English

The exact schema can evolve, but these concepts should exist.

### Users

Operators and administrators. Important human-entered facts and approvals should record who entered them and when.

### Sites

An installation location, such as a garage, repair shop, or hosting facility. The first release may only use one site but should avoid hard-coding that assumption into every table.

### Bench slots

Named physical positions within a site. A slot can hold zero or one active miner. Later it may link to an outlet, smart plug, switch port, sensor, or camera.

### Miners

The durable logical equipment record. It has a stable application-generated ID and summary fields for the current known identity.

### Miner identifiers

Historical identifiers associated with a miner, including MAC addresses, serial numbers, control-board identifiers, and other vendor identifiers. Each record includes first seen, last seen, source, confidence, and whether it is current.

This history matters because a repaired miner can receive boards or a controller from another machine.

### Chassis facts

Operator-verified physical facts such as sticker model, sticker hashrate, ownership, customer, visual condition, and intake notes. These facts should not be silently overwritten by firmware telemetry.

### Network observations

Timestamped IP, hostname, MAC, and discovery-path observations. They document where a miner was found without treating location as identity.

### Firmware installations

Every detected and attempted firmware state. Records should include family, brand, version, build name, install method, source tool, firmware artifact, result, and readback evidence.

### Firmware artifacts

Metadata about authorized firmware files, including filename, model compatibility, control-board compatibility, branding, version, SHA256, origin, redistribution status, and enabled state.

### Firmware tool versions

Installed HashCore Toolkit, Braiins Toolbox, and future tool versions with hashes and support status.

### Pool templates

Named complete pool configurations. A template contains every pool entry, worker-generation rules, passwords, and applicability rules. Applying a template replaces the full list rather than editing one worker on an unrelated existing configuration.

Public software should keep organization-specific pool templates separate from the core product. A MegaMiner edition or private configuration package can supply MegaMiner defaults.

### Test profiles

Versioned definitions of stabilization requirements, duration, sample interval, hashrate thresholds, board requirements, chip requirements, temperature limits, power checks, pool requirements, and pass/fail rules.

Changing a profile creates a new version. Old runs continue to reference the exact rules used at the time.

### Test runs

One record for each attempt to test one miner. It includes the selected slot, operator, profile version, current state, result, reason, start and end times, and final safety state.

### Workflow events

An append-only event history for every meaningful transition, command, retry, timeout, operator intervention, and verification result.

### Test samples

Periodic telemetry during stabilization and timed testing. A sample stores observed hashrate, expected hashrate, power, temperatures, fans, boards, chips, shares, messages, and the raw observation artifact reference.

### Fault observations

Normalized fault records derived from messages and logs. Examples include fan safety code 2004 and chain ASIC-detection code 1005. The normalized record should retain the original vendor message.

### Artifacts

Files and structured evidence produced by a run. Examples include raw ASIC.rs JSON, VNish responses, vendor-tool output, logs, CSV results, reports, and print documents. The database stores path, content type, size, hash, producer, and retention class.

### Reports

Immutable rendered report versions linked to a test run. A corrected report should create a new version with a reason and a link to the superseded version rather than invisibly changing history.

### Print jobs

Every automated or manual print attempt, including printer, report version, external job ID, timestamps, state, failure details, cancellation reason, and manual confirmation.

### Locks and leases

Database-backed exclusivity records for miners, MAC addresses, bench slots, and firmware tools. Locks require owners, expiry times, heartbeats, and safe recovery rules.

### Audit log

Security and operator audit events. This is distinct from detailed workflow telemetry, though the two can link to each other.

## Identity and duplicate handling

Identity is one of the most important parts of the product.

### What can be trusted

Different identifiers answer different questions:

- IP says where a miner is currently reachable.
- MAC usually identifies the active network interface or controller.
- Firmware serial may identify the controller or a vendor-programmed unit.
- Chassis sticker identifies the physical enclosure as labeled by the manufacturer or reseller.
- Hashboard serials, when available, identify boards within the unit.
- Bench slot says where the operator physically placed the machine.

No single field solves every repair and board-swap case.

### Matching strategy

On discovery, the application should attempt a match in this order:

1. Exact known MAC.
2. Exact known serial.
3. Strong composite match using model, board identifiers, and recent bench history.
4. Operator-assisted selection when evidence conflicts.
5. New miner record when no existing record fits.

If a known MAC appears with a previously unseen serial, the product should not silently overwrite the serial. It should record the observation, flag the identity change, and ask whether this represents a controller swap, a corrected serial, or a different physical chassis.

### Duplicate tests

A duplicate means a known miner has returned to the bench. This is expected. The interface should show previous runs and offer a new retest. Every retest receives a new run ID, new evidence, and a new report.

### Sticker rating

The sticker hashrate is an operator-verifiable chassis fact. It must never be inferred from observed test hashrate.

Firmware theory may be used as a suggestion only when a specific, tested mapping is known. A suggestion must remain visibly different from a verified fact. If the mapping is ambiguous or conflicts with a saved verified rating, the verified rating wins.

The product should record:

- Rating value.
- Source, such as operator entry, imported registry, or mapped suggestion.
- Verifying operator.
- Verification time.
- Optional photo artifact.
- Whether the fact applies to the chassis or current controller.

### Ownership

Ownership is also a separate operator-managed fact. Pools, worker names, firmware branding, and network location must not be used to infer ownership.

## Workflow engine

The test process should be a persisted state machine, not one long shell script.

### Suggested states

```text
DRAFT
DISCOVERING
IDENTITY_REVIEW
READY
PREFLIGHT
RESTORING_TO_STOCK
VERIFYING_STOCK
INSTALLING_TARGET_FIRMWARE
VERIFYING_TARGET_FIRMWARE
CONFIGURING
VERIFYING_CONFIGURATION
RESUMING
STABILIZING
TESTING
FINALIZING
GENERATING_REPORT
PRINTING
PAUSING
VERIFYING_STOPPED
COMPLETE
```

Terminal or exceptional states include:

```text
FAILED
BLOCKED
ABORTED
CONTAMINATED
SAFETY_ATTENTION_REQUIRED
```

### Why BLOCKED differs from FAILED

FAILED means the workflow obtained enough evidence to conclude that the miner failed the selected test profile. Examples include a missing hashboard, insufficient ASIC chips, fan safety failure, or sustained underperformance.

BLOCKED means the workflow could not safely continue or determine the test result. Examples include unknown sticker rating, unsupported firmware restoration, lost network reachability, identity mismatch, missing firmware package, or unavailable printer when printing is required by policy.

### Why CONTAMINATED exists

A run is contaminated when the test data is no longer trustworthy because something changed during the measurement window. Examples include a firmware reboot, manual pool edit, a second workflow controlling the same miner, a power interruption, or unexpected identity change.

### Idempotency

Every stage needs a stable idempotency key based on run, miner, and stage attempt. Retrying a job should either confirm that the desired state already exists or safely repeat the action.

Firmware flashing is not generally safe to repeat blindly. Its adapter must determine whether the previous attempt completed, is still running, failed before writing, or left the miner in a recoverable intermediate state.

### Recovery after restart

On startup, a reconciliation process should inspect every nonterminal run.

For each run it should:

1. Check whether its lock is valid.
2. Read the current miner identity and state when reachable.
3. Compare observed state with the persisted expected stage.
4. Mark completed stages verified when evidence proves completion.
5. Redispatch a safe next action.
6. Block for operator review when the observed state is ambiguous.
7. Prioritize pause verification if a run was interrupted after mining began.

## Detailed end-to-end workflow

### 1. Discovery

ASIC.rs scans configured miner networks. Discovery creates observations but never performs writes.

The product should support both continuous low-rate discovery and an operator-triggered rescan. It should avoid overlapping scans and should display last scan time, duration, range, and errors.

### 2. Bench assignment

The operator assigns a discovered miner to a physical slot, or the application suggests a slot based on a configured outlet or switch port. A slot lock is acquired.

### 3. Identity review

The application reads MAC, serial, model, control board, firmware family, and any other available identifiers at least twice when stability matters. It compares them with history and presents conflicts.

No mutating action is allowed until the workflow holds both a slot lock and a miner identity lock.

### 4. Metadata review

The application resolves or asks for chassis sticker rating and owner. It shows previous test history and any unresolved identity changes.

### 5. Firmware preflight

The application detects the current firmware and chooses a supported transition path to the selected target firmware.

Examples:

```text
Stock Bitmain -> MegaMiner VNish
Braiins OS -> Stock Bitmain -> MegaMiner VNish
Approved MegaMiner VNish -> same approved version, no flash required
Older approved MegaMiner VNish -> approved upgrade path
Unknown firmware -> block for review
```

Preflight verifies:

- Exact target identity.
- Model and control-board compatibility.
- Vendor-tool version.
- Firmware artifact version and SHA256.
- Source-to-destination transition support.
- Network reachability.
- Required credentials.
- Available storage.
- Absence of another active operation.

### 6. Braiins restoration, when needed

For a supported Braiins OS source, the Braiins Toolbox adapter restores the exact miner to stock firmware.

The adapter should:

1. Generate an exact one-IP target file.
2. Force one-device concurrency.
3. Save the command plan without secrets.
4. Run the pinned Toolbox version.
5. Capture stdout, stderr, exit code, CSV or structured result, and timestamps.
6. Wait for the miner to disappear and reappear.
7. Rediscover it.
8. Verify expected MAC and model.
9. Confirm that stock firmware is actually running.

Unsupported old Braiins versions should block into a documented manual recovery path. They should not fall through to HashCore automatically.

### 7. Target firmware installation

The HashCore Toolkit adapter installs the approved target firmware on the exact miner.

The public project should support authorized generic configuration. A MegaMiner deployment must enforce the policy that only MegaMiner-branded VNish images are accepted. It must never substitute public VNish or another reseller build when the requested MegaMiner build is missing.

The adapter follows the same exact-target and evidence rules as Braiins restoration.

After the miner reappears, the application verifies:

- MAC and model.
- Firmware family.
- Brand or build name.
- Exact version.
- Expected API readiness.
- Control-board compatibility.

### 8. Pool configuration

Pool application occurs only after the target firmware is verified and readable.

The application replaces the complete pool list with a selected template. It does not edit a worker on top of unknown customer or third-party pools.

Worker generation may use a normalized MAC suffix or another template input. The generated values should be previewed and stored without unnecessarily exposing credentials.

The application reads the complete pool configuration back and compares it entry by entry.

### 9. Firmware settings

Firmware-specific settings are applied through a versioned configuration profile. The existing workflow includes an `ignore_broken_sensors` requirement for certain VNish and model combinations. The new product should express this as profile data plus adapter logic rather than a hard-coded global assumption.

Settings writes should preserve unrelated settings, use authenticated vendor APIs, honor requested restart or reboot behavior, and require exact readback.

### 10. Resume gate

The application resumes mining before configuration stages that require a running miner and again before stabilization and testing.

A resume command returning success is not sufficient. Readback must show one of:

- Mining began.
- Hashrate or power is increasing as expected.
- The firmware reached an explicit terminal startup failure that can be reported accurately.

A miner that remains paused should produce a resume problem, not a dead-board diagnosis.

### 11. Stabilization

Stabilization determines whether the machine is ready for the timed test.

The initial S21 profile may require two consecutive complete samples separated by a configured interval. A complete sample can require:

- Correct identity.
- Approved firmware and version.
- Expected pool configuration.
- Mining state active.
- All required hashboards visible.
- Required ASIC chip counts.
- Fans operating within allowed rules.
- No terminal firmware faults.
- Temperatures within safe bounds.
- Accepted shares progressing.

An explicit terminal startup failure should end stabilization promptly and produce a failure report. The product should not wait twenty minutes when the firmware already states that a chain failed to detect ASIC chips.

Transient incomplete data should retry within a bounded stabilization timeout.

### 12. Timed test

The test profile defines duration and sample interval. The initial routine profile is thirty minutes.

Each sample should preserve:

- Timestamp.
- Miner identity evidence.
- Mining state.
- Instant and rolling hashrate.
- Expected or theoretical hashrate as a separate value.
- Power, when available.
- Temperatures.
- Fan speeds and fan health.
- Per-board status.
- Per-chain chip counts.
- Pool and worker state.
- Accepted and rejected shares.
- Firmware messages and normalized faults.
- Raw observation artifact.

The evaluator should compute average, final, minimum, maximum, variability, and time within required thresholds. Pass rules belong to the versioned profile, not report-rendering code.

### 13. Finalization

Finalization freezes the run result and evaluation evidence. It should be deterministic, which means the same saved observations and profile version produce the same result.

The evaluator should explain its decision in human-readable reasons, not only an internal code.

### 14. Report generation

The product generates an immutable report version from frozen run data. The report includes enough information to match the page to the physical miner without exposing unnecessary private configuration.

An internal report may include more evidence than a customer-facing report.

### 15. Printing

If automatic printing is enabled, the product submits the exact report version and tracks the external printer job.

The result should distinguish:

```text
NOT_REQUESTED
QUEUED
SUBMITTED
PRINTING
COMPLETED
FAILED
CANCELED
MANUALLY_PRINTED
UNKNOWN
```

A submitted job is not a completed print. A manually printed report should be recordable without pretending that the automated job succeeded.

### 16. Final pause

The final pause occurs even when testing, report generation, or printing fails. This is a `finally`-style safety action.

The product pauses the exact miner and verifies non-mining state through fresh readback. It should record hashrate and power evidence. If it cannot verify the stop, the run enters `SAFETY_ATTENTION_REQUIRED` and the interface prominently tells the operator which miner may still be consuming power.

## Test profiles and pass criteria

Pass criteria must be configurable but not vague.

An S21 188T routine profile might specify:

- Required firmware family and approved versions.
- Thirty-minute duration.
- Two complete stabilization samples.
- Three active hashboards.
- Expected chip count per board and allowed exception count.
- Minimum average hashrate as a percentage of verified sticker rating.
- Minimum final hashrate.
- Maximum temperature.
- Valid fan count and RPM bounds.
- Accepted shares must increase.
- No terminal startup or runtime fault.
- Final pause verification required for overall workflow completion.

The product should avoid embedding assumptions such as “one missing chip always fails” without a profile decision. Some real tests may accept 107 of 108 chips while others may not.

Every report references the exact profile name and version used.

## Firmware driver system

Firmware support should be modeled as explicit capabilities.

Each driver answers:

- What firmware can you detect?
- Which source-to-destination transitions do you support?
- Which models and control boards are supported?
- What credentials or physical preparation are required?
- What exact tool and version will run?
- How do you target one miner?
- What evidence proves success?
- What failures are terminal, retryable, or manually recoverable?

Suggested initial drivers are:

### Stock Bitmain detector

Detects stock firmware and extracts available identity, version, and platform information. It does not assume stock firmware exposes every needed field.

### Braiins Toolbox driver

Restores supported Braiins OS installations to stock firmware using the pinned Linux CLI.

### HashCore Toolkit driver

Installs or removes supported firmware through the pinned Linux CLI. The application controls the approved image manifest and verifies the result independently.

### VNish API driver

Reads and changes supported VNish settings, pools, pause state, restart behavior, and detailed diagnostics.

### Future LuxOS driver

Handles detection and supported restoration paths for LuxOS.

## Evidence and artifact retention

The product should save enough evidence to explain every result later without retaining secrets indiscriminately.

Artifacts may include:

- Initial discovery snapshots.
- Identity readbacks.
- Firmware API responses.
- Sanitized pool readbacks.
- Vendor-tool outputs.
- Firmware logs.
- Stabilization observations.
- Timed-test samples.
- Evaluation result JSON.
- Text and PDF reports.
- Printer status records.
- Final pause observation.

Every artifact should have a SHA256 hash. Large raw logs may be compressed. Retention policy should be configurable by artifact class.

Credentials, tokens, pool passwords, and private firmware URLs should be redacted or stored through an appropriate secret mechanism. Raw environment dumps do not belong in artifacts.

## Reporting design

### Customer-facing report

The customer-facing report should be concise and readable. It may include:

- Unit description.
- Sticker rating.
- MAC and serial.
- Firmware and version.
- Test date and duration.
- PASS or FAIL.
- Average and final hashrate.
- Board and chip summary.
- Temperature and fan summary.
- Clear failure reason when applicable.
- Report or run ID.

It should not expose private pool credentials, internal network details, or confusing implementation diagnostics.

### Internal report

The internal report can include:

- Full state transition history.
- Detailed sample summary.
- Normalized and raw faults.
- Firmware-transition details.
- Configuration readback.
- Operator interventions.
- Artifact links.
- Print history.
- Final safety state.

### Corrections

If a rating, owner, or report field is corrected after generation, the product creates a new report version. It records what changed, who changed it, why, and which version it supersedes. Reprinting is a separate explicit action.

## Printing and printer recovery

Printing deserves its own subsystem because it has independent state and failure modes.

The printer service should know:

- Configured printer URI and capabilities.
- Whether the device is reachable.
- CUPS or IPP job state.
- Completed, canceled, and pending jobs.
- Which report version each job represents.

The interface should make stale queue blockers obvious and allow an authorized operator to cancel an exact job.

Optional smart-plug recovery may be added later. It must use a configured printer power entity, verify the exact device, power-cycle it only when no unsafe condition exists, wait for it to return, and then reconcile the queue. Printer reboot should never be a hidden side effect of ordinary polling.

## OVA appliance

The OVA is a convenience distribution, not a separate product fork.

The [development MVP](docs/development/mvp.md) can bundle its initial application images. Its [opt-in development updater](docs/development/automatic-updates.md) trusts GitHub release metadata, uses anonymous HTTPS and applies same-schema application updates only while idle. Stable distribution follows the signed release contract below.

### What the OVA contains

- Minimal supported Debian Linux.
- Docker Engine or another selected OCI runtime.
- Compose support.
- ASIC Testbench bootstrap service.
- Update and rollback helper.
- Console status application.
- Persistent data location.
- Optional guest agent appropriate for the hypervisor.

### What the OVA does not contain

- A permanently frozen application release.
- Private MegaMiner credentials.
- Unapproved third-party firmware.
- A different application codebase from the Compose distribution.

### First-boot bootstrap

The bootstrap service:

1. Obtains network configuration.
2. Detects likely VirtualBox NAT and recommends bridged networking when needed.
3. Verifies miner-LAN reachability.
4. Downloads the signed stable release manifest.
5. Verifies signatures.
6. Pulls exact image digests.
7. Starts the Compose stack.
8. Runs health checks.
9. Displays the browser address.

The appliance should support a beta channel but default to stable.

### Persistent storage

Persistent data should live under a documented location such as `/var/lib/asic-testbench` and include:

- MariaDB data.
- Application configuration.
- Artifacts and reports.
- Firmware manifests and authorized packages.
- Vendor tools when redistribution is not permitted inside public images.
- Release manifests and rollback metadata.
- Backups.

### Updates

Users conceptually receive the latest stable release, but the appliance should never execute an unpinned mutable tag directly.

The stable channel resolves to a signed release manifest containing exact image digests, schema compatibility, minimum appliance version, tool compatibility, and rollback metadata.

An update proceeds only when:

- No firmware transition is active.
- No miner is in an active test stage unless the release supports safe continuation.
- No report is being finalized.
- No print job is in a critical submission stage.
- A verified database backup exists.

The updater pulls images, runs migrations, starts the new release, performs health checks, and rolls back application images when verification fails. Database migrations require an explicit forward and recovery strategy.

The OVA itself only needs replacement for major operating-system, runtime, bootstrap, or disk-layout changes.

## Configuration profiles and deployment modes

ASIC Testbench is one application with selectable profiles, not separate community and MegaMiner product forks.

The initial profiles are:

- **MegaMiner:** the primary test-bench workflow, MegaMiner branding, approved MegaMiner VNish catalog, MegaMiner worker conventions, pool templates, settings, reports, and test policies.
- **Random Development:** an alternate organization profile using the same application and workflow engine.
- **Generic/custom:** operator-selected firmware, pools, settings, worker naming, reports, and test policies.

A profile may define non-secret defaults and policy. Customer credentials, pool passwords, private download credentials, and customer records must not be committed to the public source tree.

MegaMiner customer installation links may preselect the MegaMiner profile and supported firmware catalog so customers can deploy MegaMiner VNish to multiple compatible miners. Links must not contain reusable secrets.

The firmware catalog is extensible and may represent MegaMiner VNish, other VNish distributions, Braiins OS, LuxOS, stock firmware, and user-supplied firmware. A requested transition runs only when a compatible source-to-target driver exists. An unsupported transition blocks that operation without making the rest of the application unusable.

Third-party vendor binaries and firmware packages are release artifacts, not ASIC Testbench source code. Their exact version, source URL, retrieval date, SHA-256 hash, and vendor notices are recorded. The project's Unlicense applies only to original ASIC Testbench source code.
## Security model

The appliance controls devices that consume substantial power and can be damaged by wrong firmware. Security must include operational safety, not only web authentication.

### Web security

- Preserve login protection on configured and hosted installations. Fresh appliance mode may establish an automatic local session until the operator enables optional password protection. Keep authorization and audit history in both modes.
- Use strong password hashing.
- Protect state-changing requests from CSRF.
- Apply authorization checks to firmware, configuration, printing, updates, and user management.
- Rate-limit authentication and sensitive endpoints.
- Avoid default credentials in public releases.

### Internal service security

- Miner agent and firmware worker should not expose unauthenticated LAN APIs.
- Use internal authentication with rotation support.
- Validate every request schema.
- Restrict commands to implemented operations rather than accepting arbitrary shell strings.
- Do not put secrets in command-line arguments when vendor tools allow safer input.

### Network security

- Do not expose MariaDB to the LAN by default.
- Do not expose vendor-tool control ports externally.
- Make configured scan ranges explicit.
- Never convert a discovery range into a write target list automatically.

### Firmware supply chain

- Pin vendor-tool versions and SHA256 hashes.
- Verify firmware package hashes and compatibility.
- Record artifact provenance.
- Generate SBOMs for application images.
- Sign release manifests and OCI images.
- Treat vendor binaries according to their redistribution licenses.

### Application auditability

Every mutation should record actor, target identity, intended change, tool, result, readback, and timestamps.

## Failure handling

Failures should be classified so the next action is clear.

### Retryable

- Temporary network timeout.
- Miner reboot still in progress.
- Incomplete telemetry during stabilization.
- Printer temporarily unavailable.
- Queue worker interruption before an external command began.

### Terminal miner failure

- Required fan missing or stopped.
- Hashboard absent.
- Chain fails to detect ASIC chips.
- Unsafe temperature condition.
- Sustained performance below profile threshold.
- Firmware reports an unrecoverable hardware fault.

### Workflow blocker

- Identity mismatch.
- Unknown sticker rating required by the selected profile.
- Unsupported firmware transition.
- Missing authorized firmware image.
- Missing credential.
- Vendor tool version not approved.
- Printer required by policy but not configured.

### Safety attention

- Pause command failed.
- Miner cannot be reached for stopped-state verification.
- Hashrate or wattage remains nonzero after pause timeout.
- Application restarted while a firmware transition may still be active.

The interface should put safety-attention items above ordinary failures.

## Observability

Operators need a clean activity timeline. Developers need structured logs and metrics.

The application should provide:

- Per-run event timeline.
- Active job view.
- Stale workflow view.
- Miner reachability status.
- Queue health.
- Printer health.
- Firmware-tool health and versions.
- Appliance disk and backup status.
- Update status.

Structured logs should include correlation IDs for run, miner, stage, job, and external command attempt. Secrets must be redacted.

Metrics may later include test throughput, pass rate, common faults, median stabilization time, firmware-transition success rate, print success rate, and time spent blocked on operator input.

## ci-fleet integration

`ci-fleet` is a separate project that provides reusable CI execution and future tester and deployer frameworks. ASIC Testbench consumes it. ASIC Testbench is not named after ci-fleet and should not embed ci-fleet's internal responsibilities.

The ASIC Testbench repository should implement the project-owned CI contract with files such as:

```text
Dockerfile.test
compose.ci.yaml
scripts/ci/plan.json
scripts/ci/run.sh
```

Ordinary CI should run entirely against fixtures and simulated services. It must never discover or mutate garage miners.

A future ci-fleet tester-host role can execute approved hardware-in-the-loop suites against dedicated test miners. A separately isolated deployer role can promote signed immutable releases to an appliance or production Docker host.

## Testing strategy

The product tests physical hardware, but most software behavior should be testable without physical hardware.

### Unit tests

- Identifier normalization.
- Worker-template generation.
- Profile evaluation.
- State-transition rules.
- Fault normalization.
- Report formatting.
- Release-manifest verification.
- Driver capability selection.

### Laravel feature tests

- Onboarding.
- Discovery intake.
- Duplicate miner handling.
- Metadata verification.
- Workflow authorization.
- Restart reconciliation.
- Report versioning.
- Print-state transitions.
- Audit records.

### Database tests

- Fresh migrations.
- Upgrade migrations from every supported release.
- Rollback or recovery behavior.
- Lock exclusivity.
- Idempotent job dispatch.
- Historical data preservation.

### Fixture replay

Sanitized captured fixtures should cover:

- Healthy S21 startup and thirty-minute PASS.
- Fan-safety code 2004 with missing fans.
- Chain ASIC-detection code 1005.
- 107 of 108 chips on one chain.
- Miner already paused.
- Resume command succeeds but miner remains paused.
- Resume reaches a terminal startup failure.
- Stock firmware with limited telemetry.
- Braiins restore success and failure.
- HashCore install success and failure.
- Firmware identity mismatch after reboot.
- Duplicate MAC retest.
- Serial change after controller swap.
- Verified sticker rating overriding firmware theory.
- Unknown sticker rating remaining blocked.
- Location-light false value preserved as false.
- Location light never used as status-light evidence.
- Printer unavailable.
- Printer accepts but never completes a job.
- Manual print after automated failure.
- Container restart during stabilization.
- Host restart during timed testing.
- Worker restart during report generation.
- Final pause failure.

### Contract tests

Each miner and firmware adapter should have a versioned request and response contract. Captured vendor outputs can validate parsers without running the vendor tool.

### Hardware-in-the-loop tests

Dedicated hardware tests should be explicit, separately authorized, and isolated from ordinary CI. They should use known sacrificial or dedicated units and exact target manifests.

### Appliance tests

- Fresh OVA boot.
- DHCP and bridged-network detection.
- First-boot manifest fetch.
- Container pull and startup.
- Browser onboarding.
- Upgrade from previous stable.
- Failed-update rollback.
- Backup and restore.
- Disk-full behavior.
- Loss and restoration of internet access.
- Continued local testing when update service is unavailable.

## Initial implementation plan

The first implementation should be narrow enough to finish and useful enough to replace the current workflow.

### Milestone 1: skeleton

- Laravel application with Livewire.
- MariaDB.
- Docker development environment.
- Database queue worker and scheduler.
- Authentication.
- Basic sites and bench slots.
- ci-fleet configuration.

### Milestone 2: read-only discovery and inventory

- Miner-agent service using ASIC.rs.
- Configured LAN scan.
- Miner observations.
- Identity matching.
- Duplicate history.
- Sticker rating and owner entry.
- No miner writes yet.

### Milestone 3: restart-safe test workflow on existing VNish

- Select an existing approved VNish miner.
- Apply and verify pools and settings.
- Resume gates.
- Stabilization.
- Thirty-minute sampling.
- Deterministic evaluation.
- Final pause verification.
- Text report.

This milestone proves the core product before firmware flashing is introduced.

### Milestone 4: reports and printing

- PDF report.
- Immutable report versions.
- CUPS or IPP integration.
- Completion tracking.
- Manual-print recording.
- Duplicate prevention.

### Milestone 5: HashCore transition

- Pinned Linux HashCore Toolkit.
- Authorized firmware artifacts.
- Exact-target preflight.
- Stock-to-approved-VNish transition.
- Full logs and post-install verification.

### Milestone 6: Braiins restoration

- Pinned Linux Braiins Toolbox.
- Supported Braiins-to-stock transition.
- Stock verification.
- Chained Braiins-to-stock-to-approved-VNish workflow.

### Milestone 7: appliance

- Signed OCI releases.
- Release manifest.
- Thin Debian OVA.
- Bootstrap and console status.
- Safe update and rollback.

### Milestone 8: public preparation

- License decision.
- Vendor redistribution review.
- Public/private configuration separation.
- Threat model.
- Security review.
- SBOM and provenance.
- Contribution documentation.

## What not to build first

The initial project should avoid these distractions:

- A large React or Vue SPA when Livewire can provide the required interface.
- Redis and Horizon before queue scale proves a need.
- Multi-tenant cloud architecture.
- Profitability calculations.
- General farm monitoring.
- Automatic flashing of every discovered miner.
- Support for every ASIC model.
- Central control of many sites.
- Sophisticated mobile applications.
- AI interpretation in the pass/fail path.

AI may help explain logs to an operator, but the official test result must come from deterministic saved rules and evidence.

## Open decisions

These decisions should be made deliberately and recorded as ADRs:

1. Exact supported Laravel and PHP versions at implementation start.
2. MariaDB version and backup tooling.
3. Docker Engine versus Podman inside the OVA.
4. Caddy versus nginx.
5. CUPS versus direct IPP as the primary print interface.
6. ASIC.rs integration method: library, long-running service, or MCP bridge.
7. Implementation language for the miner agent and firmware worker.
8. Artifact filesystem layout and retention defaults.
9. Secret storage approach.
10. Supported HashCore Toolkit and Braiins Toolbox versions and packaging mechanism.
11. Firmware-package catalog, provenance, and distribution policy.
12. Exact first-release S21 pass criteria.
13. How a physical chassis remains linked after a controller replacement.
14. Whether first release requires an operator to assign bench slots manually.
15. Whether automatic updates default to install, notify, or scheduled maintenance.
16. How update signing keys are managed.
## Definition of the first useful release

The first useful release is complete when an operator can:

1. Install the application with Compose.
2. Configure a two-slot miner bench.
3. Discover two S21 miners on the LAN.
4. Match known miners and create new inventory records.
5. Record sticker ratings and owners when available, permit unknown values, and allow attributed later amendments.
6. Run a restart-safe test on approved existing VNish firmware.
7. See stabilization and test progress in the browser.
8. Receive deterministic PASS or FAIL results with chain-specific faults.
9. Generate immutable text and PDF reports.
10. Print reports with completion tracking.
11. Retest a duplicate miner without overwriting prior history.
12. Pause each terminal miner and verify stopped state.
13. Restart the application during a run without losing the workflow.

Firmware installation and the OVA are important, but the core test workflow should become reliable before they are allowed to complicate the first vertical slice.

## Definition of a production-safe firmware release

A release should not claim production-safe firmware control until it can prove:

- Exact-target identity locks.
- Compatibility checks.
- Approved firmware artifact hashes.
- Pinned vendor tools.
- No subnet or wildcard mutation paths.
- Captured tool output and exit state.
- Restart-aware transition reconciliation.
- Post-reboot identity verification.
- Post-install firmware and version readback.
- Failure-path pause or safe-state handling.
- Hardware-in-the-loop validation on supported model and board combinations.
- Clear manual recovery instructions for unsupported states.

## Suggested repository organization

```text
app/
bootstrap/
config/
database/
docs/
  adr/
  architecture/
  operations/
  product/
firmware-worker/
miner-agent/
resources/
routes/
scripts/
  ci/
  appliance/
  release/
storage/
tests/
  Feature/
  Unit/
  Fixtures/
  Contract/
compose.yaml
compose.ci.yaml
Dockerfile
Dockerfile.test
```

Customer credentials, customer records, and private operational data must not live in the public source tree. Redistributed third-party tools and firmware belong in versioned artifact packages with recorded provenance and hashes; they are not treated as Unlicensed project source.

## Initial architecture decision records

The initial decision set is indexed in [docs/adr/index.md](docs/adr/index.md). Nick Foster accepted the eleven records below on 2026-10-03; [the acceptance record](docs/adr/acceptance-2026-10-03.json) identifies the reviewed revision. Architecture acceptance does not merge PR #73 or authorize implementation or deployment.

1. ADR-0001: Laravel-Owned Orchestration with Typed Internal Agents.
2. ADR-0002: MariaDB-Backed Persisted Workflows.
3. ADR-0003: Exact-Target Mutation Contracts.
4. ADR-0004: Typed and Versioned Agent APIs.
5. ADR-0005: Replay Fixtures for Offline Validation.
6. ADR-0006: Raw Evidence and Normalized Facts.
7. ADR-0007: Separate Miner, Chassis, Controller, and Location Identity.
8. ADR-0008: Deterministic Profile-Versioned Evaluation.
9. ADR-0009: Independent Report and Print State.
10. ADR-0010: Independent Final Pause Safety Workflow.
11. ADR-0011: Third-Party Provenance Outside Executable Code.

## Handoff prompt for a fresh development session

The following prompt can start a fresh Codex or developer session:

```text
You are working on RandomDevelopment/asic-testbench.

Read README.md, MANIFESTO.md, FEATURES.md, ROADMAP.md, and PROJECT_SPEC.md completely before proposing or changing code.

ASIC Testbench is a Linux and Docker-based Laravel application for safe, repeatable physical ASIC miner preparation and testing. MariaDB is the system of record. The initial queue backend is the Laravel database driver. ASIC.rs is the primary miner access layer. HashCore Toolkit and Braiins Toolbox are vendor adapters for exact-target firmware transitions. The consumer distribution will be a thin Debian OVA that pulls signed stable OCI releases.

Start with the narrow first vertical slice described in PROJECT_SPEC.md. Do not add Redis, Horizon, a separate JavaScript SPA, multi-site cloud control, or broad automatic firmware flashing unless an approved ADR changes the plan.

Before implementing, inspect the repository, summarize the current state, identify the next unchecked roadmap item, and propose a small verifiable change. Preserve the safety principles and do not treat IP addresses, firmware theory, observed hashrate, pools, or network location as authoritative miner ownership or chassis identity.
```

## Closing intent

ASIC Testbench should feel simple at the bench because the software is disciplined underneath.

The operator should be able to plug in miners, recognize what is connected, make the few physical judgments software cannot make, start a test, and receive reliable evidence and reports. The application should handle the repetitive coordination, remember history, expose uncertainty, recover from interruption, and leave the equipment safe.

If the project accomplishes that before expanding into broader fleet features, it will already be valuable.
