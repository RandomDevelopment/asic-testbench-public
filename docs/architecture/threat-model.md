# ASIC Testbench threat model

## Scope and history

This review covers [main at 81948691](https://github.com/RandomDevelopment/asic-testbench/commit/819486910195f6317dfaa0a03df549ee2d9a02c6), including the checked-in Compose profiles and the development appliance. The [project specification](../../PROJECT_SPEC.md), [feature plan](../../FEATURES.md), and [accepted ADRs](../adr/index.md) define the intended controls. The links below identify the source and tests. Release-candidate and appliance validation remain open under [#60](https://github.com/RandomDevelopment/asic-testbench/issues/60) and [#59](https://github.com/RandomDevelopment/asic-testbench/issues/59).

The [October 15 model](https://github.com/RandomDevelopment/asic-testbench/blob/4c576057ae0ea54ac189a9dbaee478504dd01a76/docs/architecture/threat-model.md) records the replay/Compose baseline at [e78b590](https://github.com/RandomDevelopment/asic-testbench/commit/e78b590163fb82aa25925f75f77ab37a99115c58). It covers the former shared-network FastCGI listener and the then-planned timing, safety, firmware, reporting and appliance work. Its source references describe that baseline. The current model retains the original threat IDs.

## Assets, actors, and assumptions

The primary assets are miners and their firmware and settings, the binding of a workflow to a physical chassis, electrical and cooling capacity, and proof that a miner stopped. Wrong-device flashing, unauthorized resume, or a missed final pause can damage equipment or sustain unsafe power and heat.

Protect credentials and signing trust, customer and ownership records, identity and workflow history, profiles, queue and lease state, observations and reports, firmware inputs, update artifacts, backups, and available disk and compute capacity. A trusted expected hash detects changed bytes. Database or host administrators can change both a record and its expected hash.

Threat actors include unauthenticated network peers, mistaken or compromised operators, compromised browsers, untrusted miners and printers, compromised dependencies or release sources, and anyone who gains backup, console, hypervisor or runtime access. Treat self-reported device identity and telemetry as untrusted. This model assumes one locally administered installation with trusted host/runtime administrators, a restricted bench network, and protected instance data. Tenant isolation, hostile host administrators and general internet-facing control are outside this design.

## Architecture and trust boundaries

Solid edges show connections present in source, including the optional Compose profiles and packaged appliance. Dotted edges require a separately configured transport or represent a planned path.

```mermaid
flowchart TB
    browser["Operator browser and other network clients"]
    lan["Miner LAN / physical miners"]
    printer["Printer / physical output"]
    registry["OCI registries"]
    feed["GitHub development prerelease"]
    vendor["Vendor tools and firmware artifacts"]
    external["Operator-managed backup storage"]
    subgraph host["Trusted Compose host or development appliance"]
        proxy["nginx / appliance HTTP ingress"]
        subgraph application["Internal application network"]
            web["Laravel / Livewire"]
            worker["Queue worker"]
            scheduler["Scheduler"]
            db["MariaDB"]
            replay["Optional replay miner agent"]
            observation["Observation and MegaMiner bench agent"]
            firmware["Disabled firmware worker"]
            ipp["Direct IPP backend, disabled by default"]
        end
        socket["Private FastCGI socket volume"]
        storage["Database and application volumes / instance secrets"]
        init["Appliance bootstrap and console"]
        updater["Host update service / release trust"]
        debug["Host debug log collector"]
        backups["Local backup and isolated restore"]
    end
    browser -->|"appliance / development ingress"| proxy
    proxy -->|"read-only mount"| socket
    socket --> web
    web --> db
    worker --> db
    scheduler --> db
    scheduler -->|"persisted job hints"| worker
    db --> storage
    web --> storage
    worker --> storage
    scheduler --> storage
    web -->|"fixed internal HTTP"| replay
    scheduler -->|"fixed internal HTTP"| observation
    web -->|"fixed firmware read"| observation
    worker -->|"signed bench commands"| observation
    observation -->|"exact IPv4, bounded operation"| lan
    worker --> ipp
    ipp -.-> printer
    firmware -.-> vendor
    firmware -.-> lan
    init --> storage
    init --> updater
    init -.->|"pinned OCI artifacts"| registry
    updater -.->|"opt-in anonymous HTTPS"| feed
    updater -->|"verified images / idle activation"| storage
    updater --> backups
    storage -->|"host journals and application logs"| debug
    debug -->|"read-only redacted snapshot"| web
    storage --> backups
    backups -.-> external
```

The base [Compose layout](../../compose.yaml) keeps the application network internal and publishes no ports. The [development override](../../compose.development.yaml) and [MVP appliance renderer](../../scripts/appliance/build-mvp.py) add ingress and a separate miner-read network. The proxy is the only service with a published appliance port. PHP-FPM uses a Unix socket shared only by web and proxy. MariaDB remains reachable from internal network peers, and web, worker and scheduler share database credentials. The container runtime, the guest data partition and its backups carry broad authority.

First-run printer discovery connects to a bounded host Unix socket. The discovery service browses IPP DNS-SD in the multicast `local` domain, filters advertised addresses to the receiving wired interface's subnets, and queries the local CUPS queue list. It takes no destination from the browser. Advertised names, models and addresses are untrusted. Saving an entry still requires review, and print requests still use destination admission.

The optional replay HTTP agent accepts fixture reads at a fixed internal destination with bearer authentication. The existing replay discovery and vendor firmware workflows use replay. The separate `observation-agent` container runs `/usr/local/bin/asic-rs-agent` (`asic-rs` `0.8.11`) bound to loopback `127.0.0.1:8083` with a per-boot random bearer token and supervises PHP on `:8082`. Both layers enforce allowed bench networks and site exclusions before running credential-free read-only subnet discovery or exact-target authenticated identification, telemetry reads, and pool readback/writes. Bench sends a signed request for the reviewed range. The PHP router requires a connected IPv4 subnet, rejects ranges overlapping a container network, and excludes appliance addresses, gateways, and subnet network and broadcast addresses. Live discovery never sends miner credentials across a subnet, and exact-target identify, telemetry, and observation never query denied hosts or emit unauthenticated vendor probes when a configured credential fails (`auth_failed` stops identify without treating authentication failure as unsupported). Firmware planning never dispatches a vendor tool or upgrades MegaMiner VNish firmware (`asic-rs` provides no firmware upgrade path). The MegaMiner Bench requires a reviewed miner scope and a physical slot; the application reserves the MAC and slot, commits an operation intent, and signs bounded commands (`bench-v1` and `pools-v1`) with exact-target identity checks before writes. The [operator guide](../operations/megaminer-bench.md) records the configuration and physical verification limits.

The application retains redacted per-run bench events for an administrator to export. The appliance keeps raw system journals on the data partition under host permissions. A host timer reads fixed local log sources and replaces a redacted archive under `/run/testbench-debug`. Only web mounts that directory, read-only and outside the document root. Laravel serves the archive through the same administrator gate as Appliance status. See [archive contents and redaction limits](../development/mvp.md#local-diagnostics).

## Threats, controls, and remaining risk

### Access and network boundaries

| Threat | Current control | Remaining risk and review |
| --- | --- | --- |
| T01. Unauthorized mutation and account misuse | Laravel route and operation gates protect workflows and administration. Reviewed bench assignments and exact-target manifests constrain dispatch. The private FastCGI socket removes the former shared-network TCP listener. See E1, E3 and E9. | Anyone who can reach a fresh unprotected appliance can use administration and saved results. Protected operators still share some authority. Review account roles, recovery and credentials under #54 and #59. |
| T02. Session theft, CSRF and ingress spoofing | Login rate limits, session renewal, CSRF protection and explicitly configured trusted proxies cover protected access. See E1. | The appliance serves local HTTP. Restrict reachability and enable password protection where appropriate. Review TLS, cookie settings and forwarding headers before adding remote ingress. |
| T03. SSRF and unintended network access | The [destination admission policy](../development/destination-admission.md) denies by default and validates the full resolution snapshot. The miner agent admits the selected miner within configured networks and checks the connected peer before a request. Direct IPP and the appliance CUPS bridge apply separate grants at each hop. The updater applies distinct metadata and bundle grants and checks each permitted GitHub asset redirect. See E2 and E11 through E13. | Deployment acceptance still requires [#59](https://github.com/RandomDevelopment/asic-testbench/issues/59) site verification of exclusions, routes, service boundaries and actual destinations. |

### Workflow, safety, and evidence

| Threat | Current control | Remaining risk and review |
| --- | --- | --- |
| T04. Target substitution and wrong-device flashing | Chassis, controller, location and assignment have separate identities. Signed manifests and paired leases bind operation authority, target and current workflow. Catalog and transition checks require separate readback in firmware replay. See E3 and E8. | A reviewed IP can be reassigned and device responses can lie. Verify physical identity, interrupted transitions and post-reboot readback before enabling hardware writes. |
| T05. Unsafe running, failed pause and leave-running | Terminal workflows persist an independent safety request. The workflow requires fresh stopped-state evidence and handles deadlines, ambiguous effects and recovery separately from reports and printing. See E5. | Software and replay evidence cannot establish a physical stopped state. Loss of the database, worker, network or telemetry requires escalation and operator verification. Recheck power, cooling and recorded leave-running authorization before live use. |
| T06. Replay, races and stale executors | Durable state, ownership fences, bounded attempts and scheduler reconciliation protect dispatch after duplicate jobs, restart and authority loss. Unknown effects require reconciliation. See E3 through E5. | Review concurrent failures, gaps between persisted intent and observed effect, and stale authority after restore at the selected candidate. |
| T07. Forged telemetry, replayed evidence and false pass | Timing, telemetry, component evidence and frozen evaluation profiles bind retained evidence to a workflow. MVP observations remain diagnostic and distinguish replay, live, unsupported and unavailable results. See E6 and E12. | A hostile miner can fabricate readings. Require source-backed captures, fresh target-bound evidence and independent stop proof for physical acceptance. |
| T08. Secrets, customer data and artifact disclosure | Access checks protect exports. The appliance collector bounds and redacts application and host logs before publishing the snapshot to web. Reports render immutable versions and separate internal evidence from customer output. Print records restrict raw data and encrypt validated raw replies. See E1, E7, E10, E11 and E12. | Observation diagnostics project normalized evidence through an export allowlist and use per-bundle identifier aliases. Timing and measurements can still identify a run. The separate appliance debug archive can retain identifiers and unrecognized secrets. Review each export and restrict custody. Release-wide sanitization remains open under #61. |

### External code, printing, updates, and recovery

| Threat | Current control | Remaining risk and review |
| --- | --- | --- |
| T09. Command injection and artifact substitution | Firmware catalogs bind approved inputs to hashes and recorded provenance. Typed replay drivers, bounded evidence and separate post-transition checks constrain execution. The supplied firmware worker is disabled. See E8. | Complete isolated vendor execution, credential handling, license/provenance review and physical readback before enabling it. |
| T10. Printer abuse and duplicate output | Authorized submission binds an exact saved artifact. Job IDs, duplicate guards and explicit recovery handle unknown outcomes. Direct IPP verifies the peer and requires valid TLS before credentials. See E11. | Printer status can be wrong, and spool or paper output can expose data. Live IPP is disabled by default. Printer and network compatibility remain separate checks. |
| T11. Dependency, vendor, registry and build compromise | Locked dependencies, pinned image digests, candidate signature and provenance checks, source policy and CI verification reduce substitution risk. See E8, E9 and E13. | Verify actual build identity, licenses, SBOMs, vulnerability scans, signature trust and guest contents for the selected release under #49, #61, #63 and #64. |
| T12. Update takeover, downgrade and partial rollback | Replay maintenance and release contracts validate signed candidates and block conflicting work. The opt-in host updater verifies GitHub asset size and SHA-256 before loading one or three application images. It requires maintenance, a verified backup and sustained idle. Approved forward migrations require a verified database dump before activation. Rollback verifies the dump before restoring the database, then verifies the previous application version, revision and health. See E13. | Host update authority can replace application code and access persistent data. GitHub repository release writers and the publisher workflow control which bytes the development channel trusts. Review main and release write permissions before public visibility. Verify interruption and rollback on the selected OVA. |
| T13. Backup theft, tampering and recovery replay | Backups use private permissions, checksums and compressed archives. Isolated restore checks database and artifact recovery and blocks automatic reactivation. See E14. | Archives include instance secrets and are unencrypted. Checksums alone cannot authenticate a backup against someone with write access. Protect copies at rest and in transit. Verify instance access, leases and unresolved safety before reactivation. |
| T14. Denial of service and loss of safety visibility | Authentication, discovery, agent response and queue work have bounded limits. Reconciliation and independent terminal safety handle some worker failures. See E1, E2, E4, E5 and E9. | Shared database, disk or host failure can hide or delay safety work. Test realistic load, disk pressure and recovery. Monitor capacity, stale work and unresolved safety, and retain an operator stop procedure. |

## Control and test evidence

Use exact-head CI receipts for executed results and cleanup. The [ADR index](../adr/index.md) links the accepted records by number.

| ID | Control and implementation | Existing verification | ADRs |
| --- | --- | --- | --- |
| E1 | [Routes](../../routes/web.php), [authorization bindings](../../app/Providers/AppServiceProvider.php), [session controller](../../app/Http/Controllers/SessionController.php), [account and appliance access](../development/authentication.md). | [Authentication](../../tests/Database/AuthenticationTest.php), [sessions](../../tests/Feature/SessionConfigurationTest.php), [trusted proxies](../../tests/Feature/TrustedProxyTest.php), [browser access](../../tests/Browser/shell.spec.cjs). | 0001, 0002 |
| E2 | [Discovery](../../app/Application/Discovery.php), [agent client](../../app/Infrastructure/MinerAgent/Client.php), [destination policy](../../app/Domain/DestinationPolicy.php), [admission and peer checks](../../app/Domain/DestinationAdmission.php), [typed purposes](../../app/Domain/DestinationPurpose.php). | [Discovery](../../tests/Database/DiscoveryTest.php), [agent contract](../../tests/Unit/MinerAgentContractTest.php), [client transport](../../tests/Feature/MinerAgentClientTest.php), [destination admission](../../tests/Unit/DestinationPolicyTest.php). | 0004, 0005, 0007 |
| E3 | [Bench assignments](../../app/Application/Benches.php), [exact-target guards](../../app/Application/ExactTargets.php), [target manifest](../../app/Domain/TargetManifest.php). | [Bench assignments](../../tests/Database/BenchAssignmentTest.php), [manifest](../../tests/Unit/TargetManifestTest.php), [exact-target workflow](../../tests/Database/ExactTargetTest.php). | 0003, 0004, 0007 |
| E4 | [Leases](../../app/Application/WorkflowLeases.php), [scheduler](../../app/Application/WorkflowScheduler.php), [executor](../../app/Application/WorkflowExecutor.php), [reconciliation schedule](../../routes/console.php). | [Leases](../../tests/Database/WorkflowLeaseTest.php), [scheduler](../../tests/Database/WorkflowSchedulerTest.php), [executor](../../tests/Unit/WorkflowExecutorTest.php), [concurrent coordination](../../tests/Database/CoordinationTest.php). | 0001, 0002, 0003 |
| E5 | [Terminal safety service](../../app/Application/TerminalSafety.php), [safety job](../../app/Jobs/VerifyTerminalSafety.php), [state and recovery contract](../development/terminal-safety.md). | [Terminal paths, readback, authority loss, restart and print failure](../../tests/Database/TerminalSafetyTest.php). | 0003, 0009, 0010 |
| E6 | [Timing](../../app/Domain/TestTiming.php), [telemetry](../../app/Application/Telemetry.php), [evaluation](../../app/Application/Evaluations.php), [component evidence](../development/component-evidence.md). | [Timing](../../tests/Unit/TestTimingTest.php), [telemetry](../../tests/Database/TelemetryTest.php), [evaluation](../../tests/Database/EvaluationTest.php). | 0005, 0006, 0008 |
| E7 | [Schema](../development/schema.md), [history](../development/history.md), [fixture manifest](../../tests/fixtures/manifest.json), [observation export](../../app/Http/Controllers/ObservationExportController.php). | [Schema](../../tests/Database/CoreSchemaTest.php), [fixture validation](../../tests/scripts/validate-fixtures.py), [observation export bounds and integrity](../../tests/Database/DevelopmentMvpTest.php). | 0002, 0005, 0006, 0007 |
| E8 | [Firmware catalog](../../app/Application/FirmwareCatalog.php), [transition guards](../../app/Application/FirmwareTransitions.php), [vendor adapters](../development/firmware-vendor-adapters.md), [readback evidence](../development/firmware-transition-evidence.md). | [Artifact validation](../../tests/Unit/FirmwareArtifactTest.php), [vendor replay](../../tests/Database/FirmwareVendorIntegrationTest.php), [transition verification](../../tests/Database/FirmwareTransitionTest.php). | 0003, 0004, 0005, 0011 |
| E9 | [Compose](../../compose.yaml), [proxy](../../docker/nginx.conf), [FPM](../../docker/php-fpm.conf), [container and socket guide](../development/containers.md), [source policy](../../app/Infrastructure/SourcePolicy.php), [CI gate](../development/ci-gate.md). | [Container configuration](../../tests/test_container_environment.py), [socket isolation, replacement and lifecycle](../../scripts/testing/containers.sh), [database persistence](../../tests/Database/DatabaseLifecycleTest.php), [CI evidence gate](../../tests/test_ci_gate.py). | 0002, 0005, 0011 |
| E10 | [Report versions](../../app/Application/Reports.php), [saved artifacts](../../app/Application/ReportArtifacts.php), [download authorization](../../app/Http/Controllers/ReportDownloadController.php), [PDF rendering](../../app/Infrastructure/Reporting/PdfReport.php). | [Saved reports and downloads](../../tests/Database/ReportTest.php), [PDF](../../tests/Unit/PdfReportTest.php). | 0006, 0008, 0009, 0010 |
| E11 | [Print state](../../app/Application/Printing.php), [direct IPP](../../app/Infrastructure/Printing/DirectIpp.php), [deployment and credentials](../development/printing.md#live-configuration-and-credentials). | [IPP peer, TLS and framing](../../tests/Unit/IppTest.php), [submission](../../tests/Database/PrintingTest.php), [ambiguous outcomes](../../tests/Database/PrintRecoveryTest.php). | 0003, 0009, 0010 |
| E12 | [Renderer](../../scripts/appliance/build-mvp.py), [startup](../../scripts/appliance/start.sh), [observation admission and persistence](../../app/Application/Observations.php), [Observation and firmware reader](../../app/Infrastructure/MinerAgent/S21Observation.php), [Firmware planner](../../app/Application/FirmwareTransitionPlanner.php), [dev.5 acceptance limits](../development/mvp.md#dev5-candidate-from-accepted-source). | [Packaging and startup](../../tests/test_mvp_appliance.py), [S21 admission and parsing](../../tests/Unit/S21ObservationTest.php), [diagnostic failure behavior](../../tests/Database/DevelopmentMvpTest.php). | 0001, 0004, 0005, 0006 |
| E13 | [Signature checks](../../app/Domain/SignedRelease.php), [candidate verification](../../scripts/release/candidate.py), [replay operations](../../app/Application/Releases.php), [host updater](../../scripts/appliance/update.py), [development feed and opt-in](../development/automatic-updates.md). | [Release contract](../../tests/test_release_contract.py), [feed destinations and downloads](../../tests/test_mvp_feed.py), [idle, backup and rollback](../../tests/test_mvp_update.py). | 0001, 0002, 0011 |
| E14 | [Backup operations](../../app/Application/Backups.php), [archive contract](../../app/Domain/BackupArchive.php), [isolated restore guide](../development/appliance-operations.md#local-backups-and-isolated-restore). | [Archive checks](../../tests/Unit/BackupArchiveTest.php), [persisted operations](../../tests/Database/ApplianceOperationsTest.php), [isolated restore scenario](../../scripts/testing/containers.sh). | 0002, 0006, 0010 |

## Operator controls and release review

Use a trusted network and restrict appliance ingress, host access, backups and diagnostics. Enable password protection before admitting other network users. Confirm the authorized scope, physical chassis and slot, power and cooling capacity, and stop/escalation procedure before separately authorized device use. Keep unsupported live writes and vendor execution disabled. Live printing needs reviewed egress and printer authorization. Follow the [hardware procedure](../operations/hardware-in-the-loop.md) for physical verification and [SECURITY.md](../../SECURITY.md) for private reporting.

Update the model when access, exposure, transports, permissions, identity, workflow authority, safety policy, retained data or artifact trust changes. Review it after a security incident, for new supported devices or tools, and at each release candidate. Trace affected threats through authorization, storage, dispatch, effect, readback, recovery and operator display. Check the linked source and tests at the same revision.

Before closing [#60](https://github.com/RandomDevelopment/asic-testbench/issues/60), record the reviewer, selected candidate SHA and artifact digests, threat dispositions, exact-revision check and cleanup evidence, appliance validation and unresolved issue owners. The [release program](../development/release-program.md) tracks remaining appliance, supply-chain and release work. The [dev.5 artifact record](../development/evidence/mvp/artifact-verification-dev5.json) identifies the existing development candidate. Guest acceptance, end-to-end security review, physical miner and vendor validation, and real printing still require their own evidence.
