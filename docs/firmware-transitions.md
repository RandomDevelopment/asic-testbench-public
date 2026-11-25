# Firmware transitions

Choose **Target firmware** during first-run setup. The default is the latest compatible MegaMiner VNish release. Administration → Firmware settings changes the saved preference. On Observe, enter the exact miner IPv4 address, authorize the read, and select **Start**. The firmware selector on that form overrides the preference for that run. **Start observation** is a separate read-only action.

Start reads the selected miner and looks up one path in [the transition map](../config/firmware-transitions.json). The tables include same-family changes to a different version. The S21 Pro and S19 family sections are placeholders. An explicitly requested family can be kept when its installed identity is confirmed. For MegaMiner VNish, the installed build, model, board and version must match the selected compatible package. The configuration step still belongs in the run after a match or a successful transition. Start currently stops after planning. Use the miner's own interface for any separately authorized settings and pool changes.

- **Verified** means the procedure is documented in the imported OpenClaw routine for the stated source and model. It is subject to the exact package and identity checks below. The app has no live flashing validation for these paths.
- **Unverified** means the available records do not establish a usable procedure or a standalone recovery path.
- **Refused** means Start must stop before removal or installation. A plan cannot chain around a refused stage.

## Antminer S21

Use OpenClaw's [S21 orchestrator](../previous-work/scripts/full-sanitized/windows11games-vm108/current/Enforce-MegaMiner-VNish.ps1) for the historical stock bridge procedure. Supply an ASIC.rs identity read for one target, the pinned production Bitmain image and its expected version, and a private exact MegaMiner archive. Review the orchestrator dry run and verify the model, MAC, board, target address, package versions, and SHA-256 values before a separately authorized execution. Use NAND only for a board confirmed for that install type. Record the vendor helper and toolkit versions and hashes.

1. If the source runs VNish and needs replacement, the archived flow applies the approved test pools, requests VNish removal through the authenticated VNish API and waits for stock on the same miner. A stock source starts at the next step.
2. Read back stock. If the production bridge version differs, the orchestrator uses Bitmain's authenticated firmware upload and waits for exact production-version readback. An identical upload can return HTTP 417. Skip the upload only after version readback confirms the required bridge is already installed.
3. Run the pinned [HashCore helper](../previous-work/scripts/full-sanitized/openclaw-vm111/workspace-scripts/hashcore_vnish_install.ps1) with the exact S21 model and board, matching install type, MegaMiner release version, Bitmain source, one IP in its target file and a limit of one. Restore the HashCore GUI only if the orchestrator stopped a running instance.
4. Wait for the exact MegaMiner build. Apply test pools, reset VNish settings to defaults, wait for the same build to return, and reapply and read back the complete pool list. Follow the standard checks below.

The Braiins and LuxOS restore branches in the archived script are historical candidates. The current removal guard refuses these paths because the source identity response shapes are unverified. The direct paths to MegaMiner VNish also stop at that guard.

| From | To | Status | Procedure | Required package | Checks | Recovery |
| --- | --- | --- | --- | --- | --- | --- |
| Stock Bitmain | Stock Bitmain | unverified | Stop. No reviewed procedure or tool invocation. | Exact destination package and recovery image pending | Standard checks; vendor readback pending | Stop and identify a vendor-supported recovery procedure |
| Stock Bitmain | Braiins OS | unverified | Stop. No reviewed procedure or tool invocation. | Exact destination package and recovery image pending | Standard checks; vendor readback pending | Stop and identify a vendor-supported recovery procedure |
| Stock Bitmain | LuxOS | unverified | Stop. No reviewed procedure or tool invocation. | Exact destination package and recovery image pending | Standard checks; vendor readback pending | Stop and identify a vendor-supported recovery procedure |
| Stock Bitmain | MegaMiner VNish | verified | Run the OpenClaw S21 HashCore flow. Verify the pinned stock production bridge, then install the selected MegaMiner image with HashCore Toolkit. | Pinned S21 stock bridge and latest compatible MegaMiner S21 install archive | Standard checks and MegaMiner readback | HashCore recovery |
| Braiins OS | Stock Bitmain | refused | Stop before vendor removal or HashCore. The source identity response shape and stock recovery readback are unverified. | Exact destination package and recovery image pending | Standard checks; vendor readback pending | Stop and identify a vendor-supported recovery procedure |
| Braiins OS | Braiins OS | unverified | Stop. No reviewed procedure or tool invocation. | Exact destination package and recovery image pending | Standard checks; vendor readback pending | Stop and identify a vendor-supported recovery procedure |
| Braiins OS | LuxOS | refused | Stop before vendor removal or HashCore. The source identity response shape and stock recovery readback are unverified. | Exact destination package and recovery image pending | Standard checks; vendor readback pending | Stop and identify a vendor-supported recovery procedure |
| Braiins OS | MegaMiner VNish | refused | Stop before vendor removal or HashCore. The source identity response shape and stock recovery readback are unverified. | Exact destination package and recovery image pending | Standard checks; vendor readback pending | Stop and identify a vendor-supported recovery procedure |
| LuxOS | Stock Bitmain | refused | Stop before vendor removal or HashCore. The source identity response shape and stock recovery readback are unverified. | Exact destination package and recovery image pending | Standard checks; vendor readback pending | Stop and identify a vendor-supported recovery procedure |
| LuxOS | Braiins OS | refused | Stop before vendor removal or HashCore. The source identity response shape and stock recovery readback are unverified. | Exact destination package and recovery image pending | Standard checks; vendor readback pending | Stop and identify a vendor-supported recovery procedure |
| LuxOS | LuxOS | unverified | Stop. No reviewed procedure or tool invocation. | Exact destination package and recovery image pending | Standard checks; vendor readback pending | Stop and identify a vendor-supported recovery procedure |
| LuxOS | MegaMiner VNish | refused | Stop before vendor removal or HashCore. The source identity response shape and stock recovery readback are unverified. | Exact destination package and recovery image pending | Standard checks; vendor readback pending | Stop and identify a vendor-supported recovery procedure |
| MegaMiner VNish | Stock Bitmain | unverified | Stop. The VNish removal and Bitmain production bridge are documented as stages of the S21 HashCore flow. Standalone restore and stock settings are unverified. | Embedded stock and pinned S21 stock production bridge | Standard checks; vendor readback pending | Stop and identify a vendor-supported recovery procedure |
| MegaMiner VNish | Braiins OS | unverified | Stop. No reviewed procedure or tool invocation. | Exact destination package and recovery image pending | Standard checks; vendor readback pending | Stop and identify a vendor-supported recovery procedure |
| MegaMiner VNish | LuxOS | unverified | Stop. No reviewed procedure or tool invocation. | Exact destination package and recovery image pending | Standard checks; vendor readback pending | Stop and identify a vendor-supported recovery procedure |
| MegaMiner VNish | MegaMiner VNish | verified | Run the OpenClaw S21 HashCore flow. Verify removal back to embedded stock, verify the pinned production bridge, then install the selected MegaMiner image. | Pinned S21 stock bridge and latest compatible MegaMiner S21 install archive | Standard checks and MegaMiner readback | HashCore recovery |
| Other VNish | MegaMiner VNish | verified | Run the OpenClaw S21 HashCore flow. Verify removal back to embedded stock, verify the pinned production bridge, then install the selected MegaMiner image. | Pinned S21 stock bridge and latest compatible MegaMiner S21 install archive | Standard checks and MegaMiner readback | HashCore recovery |
| Unknown | MegaMiner VNish | refused | Stop. Establish an exact source identity before choosing a tool. | Exact destination package and recovery image pending | Standard checks; vendor readback pending | Stop and identify a vendor-supported recovery procedure |

## Antminer S19j Pro

Use OpenClaw's [S19j Pro preparation routine](../previous-work/scripts/full-sanitized/windows11games-vm108/current/Invoke-MegaMiner-Test-Preparation.ps1). It admits confirmed Bitmain stock or an existing VNish build. It refuses Braiins OS, LuxOS and unknown removal.

1. Confirm the exact IP, MAC, model and board via ASIC.rs. Pin the matching private MegaMiner archive, its SHA-256 and the toolkit identity. Review the dry run.
2. Scope the [HashCore helper](../previous-work/scripts/full-sanitized/openclaw-vm111/workspace-scripts/hashcore_vnish_install.ps1) to one IP and one device. Use `s19jpro`, the confirmed board, NAND, the exact `megaminer` release, and `install` with the Bitmain source for stock or `update` with the old VNish source for existing VNish.
3. Wait for the exact MegaMiner build and preserved device identity. Set the test pools, reset VNish settings to defaults, wait for readiness, then restore and read back the complete pool list and recheck the identity.

Start selects the desired version from reviewed stock-install candidates before comparing installed firmware. A required update remains blocked because the current catalog does not distinguish install and update archives. The archived routine uses separate selectors for release selection and invocation. Verify that the selected operation has its own matching package for this board and version before proceeding. The presence of an install archive alone does not prove an update archive exists.

| From | To | Status | Procedure | Required package | Checks | Recovery |
| --- | --- | --- | --- | --- | --- | --- |
| Stock Bitmain | Stock Bitmain | unverified | Stop. No reviewed procedure or tool invocation. | Exact destination package and recovery image pending | Standard checks; vendor readback pending | Stop and identify a vendor-supported recovery procedure |
| Stock Bitmain | Braiins OS | unverified | Stop. No reviewed procedure or tool invocation. | Exact destination package and recovery image pending | Standard checks; vendor readback pending | Stop and identify a vendor-supported recovery procedure |
| Stock Bitmain | LuxOS | unverified | Stop. No reviewed procedure or tool invocation. | Exact destination package and recovery image pending | Standard checks; vendor readback pending | Stop and identify a vendor-supported recovery procedure |
| Stock Bitmain | MegaMiner VNish | verified | Run OpenClaw S19j Pro preparation. Use HashCore Toolkit to install from Bitmain for the single confirmed target. | Latest compatible MegaMiner S19j Pro NAND install archive | Standard checks and MegaMiner readback | HashCore recovery |
| Braiins OS | Stock Bitmain | refused | Stop before vendor removal or HashCore. The source identity response shape and stock recovery readback are unverified. | Exact destination package and recovery image pending | Standard checks; vendor readback pending | Stop and identify a vendor-supported recovery procedure |
| Braiins OS | Braiins OS | unverified | Stop. No reviewed procedure or tool invocation. | Exact destination package and recovery image pending | Standard checks; vendor readback pending | Stop and identify a vendor-supported recovery procedure |
| Braiins OS | LuxOS | refused | Stop before vendor removal or HashCore. The source identity response shape and stock recovery readback are unverified. | Exact destination package and recovery image pending | Standard checks; vendor readback pending | Stop and identify a vendor-supported recovery procedure |
| Braiins OS | MegaMiner VNish | refused | Stop before vendor removal or HashCore. The source identity response shape and stock recovery readback are unverified. | Exact destination package and recovery image pending | Standard checks; vendor readback pending | Stop and identify a vendor-supported recovery procedure |
| LuxOS | Stock Bitmain | refused | Stop before vendor removal or HashCore. The source identity response shape and stock recovery readback are unverified. | Exact destination package and recovery image pending | Standard checks; vendor readback pending | Stop and identify a vendor-supported recovery procedure |
| LuxOS | Braiins OS | refused | Stop before vendor removal or HashCore. The source identity response shape and stock recovery readback are unverified. | Exact destination package and recovery image pending | Standard checks; vendor readback pending | Stop and identify a vendor-supported recovery procedure |
| LuxOS | LuxOS | unverified | Stop. No reviewed procedure or tool invocation. | Exact destination package and recovery image pending | Standard checks; vendor readback pending | Stop and identify a vendor-supported recovery procedure |
| LuxOS | MegaMiner VNish | refused | Stop before vendor removal or HashCore. The source identity response shape and stock recovery readback are unverified. | Exact destination package and recovery image pending | Standard checks; vendor readback pending | Stop and identify a vendor-supported recovery procedure |
| MegaMiner VNish | Stock Bitmain | unverified | Stop. No reviewed procedure or tool invocation. | Exact destination package and recovery image pending | Standard checks; vendor readback pending | Stop and identify a vendor-supported recovery procedure |
| MegaMiner VNish | Braiins OS | unverified | Stop. No reviewed procedure or tool invocation. | Exact destination package and recovery image pending | Standard checks; vendor readback pending | Stop and identify a vendor-supported recovery procedure |
| MegaMiner VNish | LuxOS | unverified | Stop. No reviewed procedure or tool invocation. | Exact destination package and recovery image pending | Standard checks; vendor readback pending | Stop and identify a vendor-supported recovery procedure |
| MegaMiner VNish | MegaMiner VNish | verified | Run OpenClaw S19j Pro preparation. Use HashCore Toolkit to update from old VNish for the single confirmed target. | Latest compatible MegaMiner S19j Pro NAND update archive | Standard checks and MegaMiner readback | HashCore recovery |
| Other VNish | MegaMiner VNish | verified | Run OpenClaw S19j Pro preparation. Use HashCore Toolkit to update from old VNish for the single confirmed target. | Latest compatible MegaMiner S19j Pro NAND update archive | Standard checks and MegaMiner readback | HashCore recovery |
| Unknown | MegaMiner VNish | refused | Stop. Establish an exact source identity before choosing a tool. | Exact destination package and recovery image pending | Standard checks; vendor readback pending | Stop and identify a vendor-supported recovery procedure |

## Antminer S21 Pro

Unverified placeholder. Keep S21 packages and procedures scoped to S21.

| From | To | Status | Procedure | Required package | Checks | Recovery |
| --- | --- | --- | --- | --- | --- | --- |
| Stock Bitmain | Stock Bitmain | unverified | Stop. Model support is a placeholder. | Exact destination package and recovery image pending | Standard checks; vendor readback pending | Stop and identify a vendor-supported recovery procedure |
| Stock Bitmain | Braiins OS | unverified | Stop. Model support is a placeholder. | Exact destination package and recovery image pending | Standard checks; vendor readback pending | Stop and identify a vendor-supported recovery procedure |
| Stock Bitmain | LuxOS | unverified | Stop. Model support is a placeholder. | Exact destination package and recovery image pending | Standard checks; vendor readback pending | Stop and identify a vendor-supported recovery procedure |
| Stock Bitmain | MegaMiner VNish | unverified | Stop. Model support is a placeholder. | Exact destination package and recovery image pending | Standard checks; vendor readback pending | Stop and identify a vendor-supported recovery procedure |
| Braiins OS | Stock Bitmain | unverified | Stop. Model support is a placeholder. | Exact destination package and recovery image pending | Standard checks; vendor readback pending | Stop and identify a vendor-supported recovery procedure |
| Braiins OS | Braiins OS | unverified | Stop. Model support is a placeholder. | Exact destination package and recovery image pending | Standard checks; vendor readback pending | Stop and identify a vendor-supported recovery procedure |
| Braiins OS | LuxOS | unverified | Stop. Model support is a placeholder. | Exact destination package and recovery image pending | Standard checks; vendor readback pending | Stop and identify a vendor-supported recovery procedure |
| Braiins OS | MegaMiner VNish | unverified | Stop. Model support is a placeholder. | Exact destination package and recovery image pending | Standard checks; vendor readback pending | Stop and identify a vendor-supported recovery procedure |
| LuxOS | Stock Bitmain | unverified | Stop. Model support is a placeholder. | Exact destination package and recovery image pending | Standard checks; vendor readback pending | Stop and identify a vendor-supported recovery procedure |
| LuxOS | Braiins OS | unverified | Stop. Model support is a placeholder. | Exact destination package and recovery image pending | Standard checks; vendor readback pending | Stop and identify a vendor-supported recovery procedure |
| LuxOS | LuxOS | unverified | Stop. Model support is a placeholder. | Exact destination package and recovery image pending | Standard checks; vendor readback pending | Stop and identify a vendor-supported recovery procedure |
| LuxOS | MegaMiner VNish | unverified | Stop. Model support is a placeholder. | Exact destination package and recovery image pending | Standard checks; vendor readback pending | Stop and identify a vendor-supported recovery procedure |
| MegaMiner VNish | Stock Bitmain | unverified | Stop. Model support is a placeholder. | Exact destination package and recovery image pending | Standard checks; vendor readback pending | Stop and identify a vendor-supported recovery procedure |
| MegaMiner VNish | Braiins OS | unverified | Stop. Model support is a placeholder. | Exact destination package and recovery image pending | Standard checks; vendor readback pending | Stop and identify a vendor-supported recovery procedure |
| MegaMiner VNish | LuxOS | unverified | Stop. Model support is a placeholder. | Exact destination package and recovery image pending | Standard checks; vendor readback pending | Stop and identify a vendor-supported recovery procedure |
| MegaMiner VNish | MegaMiner VNish | unverified | Stop. Model support is a placeholder. | Exact destination package and recovery image pending | Standard checks; vendor readback pending | Stop and identify a vendor-supported recovery procedure |
| Other VNish | MegaMiner VNish | unverified | Stop. Model support is a placeholder. | Exact destination package and recovery image pending | Standard checks; vendor readback pending | Stop and identify a vendor-supported recovery procedure |
| Unknown | MegaMiner VNish | unverified | Stop. Model support is a placeholder. | Exact destination package and recovery image pending | Standard checks; vendor readback pending | Stop and identify a vendor-supported recovery procedure |

## Antminer S19 family

Unverified placeholder for the remaining S19 variants. The S19j Pro procedure applies only to S19j Pro.

| From | To | Status | Procedure | Required package | Checks | Recovery |
| --- | --- | --- | --- | --- | --- | --- |
| Stock Bitmain | Stock Bitmain | unverified | Stop. Model support is a placeholder. | Exact destination package and recovery image pending | Standard checks; vendor readback pending | Stop and identify a vendor-supported recovery procedure |
| Stock Bitmain | Braiins OS | unverified | Stop. Model support is a placeholder. | Exact destination package and recovery image pending | Standard checks; vendor readback pending | Stop and identify a vendor-supported recovery procedure |
| Stock Bitmain | LuxOS | unverified | Stop. Model support is a placeholder. | Exact destination package and recovery image pending | Standard checks; vendor readback pending | Stop and identify a vendor-supported recovery procedure |
| Stock Bitmain | MegaMiner VNish | unverified | Stop. Model support is a placeholder. | Exact destination package and recovery image pending | Standard checks; vendor readback pending | Stop and identify a vendor-supported recovery procedure |
| Braiins OS | Stock Bitmain | unverified | Stop. Model support is a placeholder. | Exact destination package and recovery image pending | Standard checks; vendor readback pending | Stop and identify a vendor-supported recovery procedure |
| Braiins OS | Braiins OS | unverified | Stop. Model support is a placeholder. | Exact destination package and recovery image pending | Standard checks; vendor readback pending | Stop and identify a vendor-supported recovery procedure |
| Braiins OS | LuxOS | unverified | Stop. Model support is a placeholder. | Exact destination package and recovery image pending | Standard checks; vendor readback pending | Stop and identify a vendor-supported recovery procedure |
| Braiins OS | MegaMiner VNish | unverified | Stop. Model support is a placeholder. | Exact destination package and recovery image pending | Standard checks; vendor readback pending | Stop and identify a vendor-supported recovery procedure |
| LuxOS | Stock Bitmain | unverified | Stop. Model support is a placeholder. | Exact destination package and recovery image pending | Standard checks; vendor readback pending | Stop and identify a vendor-supported recovery procedure |
| LuxOS | Braiins OS | unverified | Stop. Model support is a placeholder. | Exact destination package and recovery image pending | Standard checks; vendor readback pending | Stop and identify a vendor-supported recovery procedure |
| LuxOS | LuxOS | unverified | Stop. Model support is a placeholder. | Exact destination package and recovery image pending | Standard checks; vendor readback pending | Stop and identify a vendor-supported recovery procedure |
| LuxOS | MegaMiner VNish | unverified | Stop. Model support is a placeholder. | Exact destination package and recovery image pending | Standard checks; vendor readback pending | Stop and identify a vendor-supported recovery procedure |
| MegaMiner VNish | Stock Bitmain | unverified | Stop. Model support is a placeholder. | Exact destination package and recovery image pending | Standard checks; vendor readback pending | Stop and identify a vendor-supported recovery procedure |
| MegaMiner VNish | Braiins OS | unverified | Stop. Model support is a placeholder. | Exact destination package and recovery image pending | Standard checks; vendor readback pending | Stop and identify a vendor-supported recovery procedure |
| MegaMiner VNish | LuxOS | unverified | Stop. Model support is a placeholder. | Exact destination package and recovery image pending | Standard checks; vendor readback pending | Stop and identify a vendor-supported recovery procedure |
| MegaMiner VNish | MegaMiner VNish | unverified | Stop. Model support is a placeholder. | Exact destination package and recovery image pending | Standard checks; vendor readback pending | Stop and identify a vendor-supported recovery procedure |
| Other VNish | MegaMiner VNish | unverified | Stop. Model support is a placeholder. | Exact destination package and recovery image pending | Standard checks; vendor readback pending | Stop and identify a vendor-supported recovery procedure |
| Unknown | MegaMiner VNish | unverified | Stop. Model support is a placeholder. | Exact destination package and recovery image pending | Standard checks; vendor readback pending | Stop and identify a vendor-supported recovery procedure |

## Package identity and standard checks

Record the exact chassis model, control-board revision, package role, release version, SHA-256 and approved vendor or distributor for **each** destination, bridge and recovery image. The shared repository does not carry approved image versions or hashes for these procedures. Obtain them from the private reviewed catalog before any vendor call. Start selects a release candidate by reviewed catalog metadata and checks the stored bytes. Confirm the package role and install type separately, since the catalog cannot distinguish NAND from SD or an install from an update. Select the highest compatible local MegaMiner release by numeric version. Reject missing packages, incompatible boards, competing hashes for the same release, and all public VNish or other reseller packages. Start also refuses an automatic downgrade of an installed MegaMiner build. A same-version match uses the firmware's own build name, model, board and version readback. The archive hash verifies the selected package bytes.

Before an operation, record the current MAC, serial, model, control board and IP. Confirm the lease and exact target, source firmware and version, package/tool compatibility and SHA-256, reachability, credentials, available storage, maintenance state and recovery access. Record the approved settings and full pool template without credentials in the log. Identify the release-specific recovery procedure before changing the miner.

After each reboot, rediscover within a deadline. Verify the same device identity, expected firmware family and version, control board and API readiness before moving to the next step. MegaMiner readback requires `fw_name=vnish` and the exact `build_name=megaminer`. Apply the approved settings and full replacement pool list after the terminal firmware is verified. Read back both saved configurations. Verify mining state, expected pool connectivity and accepted shares when the test requests mining. Record stage times and outcomes with the run ID.

## HashCore recovery

Stop on mismatched identity, missing or ambiguous images, rejected upload, toolkit failure, timeout or incomplete boot. Save the tool version, exit result and timestamped evidence. Recheck reachability and identity by read-only rediscovery. Do not repeat an install while its effect is unknown. If the miner boots to a known firmware, verify its version and retrieve the matching recovery procedure before any further write. When readback cannot establish the state, hand off for physical recovery with the model and board-specific vendor procedure. Restore the approved settings and full pool template once stable firmware and exact identity are verified. For unverified paths, manual recovery tooling and the exact recovery package still need review.

## Run logs

The web application records each firmware planning start, firmware evidence read and result in the Laravel service log with the same run ID and UTC timestamps. Appliance administrators can retrieve service logs through the debug-log export. The recent appliance evidence also includes immutable run start and result events, redacted identity fields and linked parser facts. The same run ID groups the records. Each classification references its read event, which contains the original response SHA-256, probe format, adapter version, read time and duration. The event hash verifies the retained redacted fields. Unrecognized values, addresses and unrelated response fields stay out of the evidence. Authorized maintainers can retrieve earlier records from `appliance_events` by `operation_id`. Live read failures and uncertain identity stop planning. Current reads use vendor identity endpoints without credentials. The observation agent reads fixed paths on ports 80 and 8080. It rejects redirects and bounds each response and request time. The Bitmain stock API used by archived OpenClaw routines requires Digest credentials on protected miners. The planner refuses a challenged read. The planner also refuses unreviewed Braiins or LuxOS identity shapes, including version-only replies, and requires explicit stock family and release evidence. The current planner never calls the archived scripts.

## Checks

The map test compares the procedure, package, checks, recovery and status fields for every documented row. The integration tests cover the first-run preference, a per-run override, a missing or conflicting live read, private MegaMiner package selection and installed firmware matching. PHPUnit records case and suite durations in the JUnit reports produced by the repository test runner under `artifacts/testing/`.

```sh
./scripts/testing/run.sh unit --filter FirmwareTransitionMapTest
./scripts/testing/run.sh database --filter 'DevelopmentMvpTest|ApplianceAccessTest'
```
