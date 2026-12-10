# Development MVP

For current source behavior, see [appliance setup and the operator bench](operator-setup.md). The candidate records below describe the images and source revisions they name.

This preview adds immediate fresh-appliance access and an observation-only path to the existing Laravel application. It is not the full release candidate from #66. No broad issue is closed by this narrower delivery.

## Source reconciliation after PR161

PR161 merged normally to main as `e6b507171fcfdbaae8adc5b8182e65c9a91a13e2`, tree `77188197c6de8ca60487cb4ef4394195f9e5408f`, on 2026-11-21. Its [Full CI run 44926945632](https://github.com/RandomDevelopment/asic-testbench/actions/runs/44926945632) passed all 54 task shards, evidence verification and the final gate. This source reconciliation incorporates that actual accepted main, preserving Laravel 13.40.0, Symfony 8.1.11 and the reviewed MVP appliance/port-80 corrections.

The current reconciliation also includes accepted PR169 main `c288f318cdacacacac0b3f19d7af127cbdb7407a`. Its DHCP-default and manual-range discovery behavior, optional read-only lease mount and synthetic test lease setting remain intact. Discovery remains replay and never starts automatically; the MVP's live observation still requires one exact IPv4 address and explicit read-only authorization. This source merge does not mount leases, configure a host or contact a miner.

The MVP merged normally to main as `87f9e78c784002844d5b14864fb266ac3779ba16`, tree `96e2e77d9a68952fb8940bcbd5133b533ada4e8d`, after PR187 admitted its producer on baseline `efbf976f`. Full CI [44987468942](https://github.com/RandomDevelopment/asic-testbench/actions/runs/44987468942), attempt 1, passed all 54 task shards, exact current-head evidence/cleanup verification and the final gate. Independent complete-source and final-delta reviews approved the tested head with zero findings; the entire normal merge tree equals that head. PR165's port-80 commit is included and that PR is merged. The plan retains five one-worker browser partitions, thirty database shards and four container shards, for 54 task shards and 57 Full CI jobs. The inherited 205-second payload, 225-second helper window and bounded cleanup within the five-minute job limit remain unchanged. The [CI guide](ci-gate.md) records the accounting.

Source acceptance is complete. PR187 admitted immutable producer `ca728cb969af681fbcea85e0d2071f167e849942` through ordinary checks and normal merge, succeeding the producer admitted by PR186. All 55 protected inputs in the tested MVP match that producer across all three workflow comparisons. Relative to the pre-MVP baseline, its nine protected differences comprise the seven appliance/image paths and two container-test probes. The probes run one due-event cycle with a controlled process clock and scheduler interrupt; production scheduling, ten-second observation sampling, deadlines and cleanup checks remain unchanged. Accepted footer build arguments and appliance settings are preserved. Existing evidence retains its byte-specific scope. A development artifact, signed release and actual guest acceptance remain separate from source acceptance.

The delivered dev.4 OVA, updater kit, screenshots, signatures and runtime evidence retain their original identities. Their dependency findings and execution results describe those historical artifacts. The new dev.5 candidate below has separate source, image and archive bindings; it does not relabel or accept an old guest. Actual guest acceptance remains outstanding.

The application version is `0.1.0-dev.6`, which introduced multi-image update bundles with additive database migrations and verified rollback, live Bench credentials and network admission settings on **Bench settings > Miner network**, and the local CUPS bridge on **Printers**. The bridge defaults to `PRINT_LIVE_ENABLED=false` and `PRINT_TOPOLOGY_REVIEWED=false` until site exclusions are reviewed in `instance.env`. OVA containers use `restart: no` so `testbench.service` owns boot recovery. No signed release or guest acceptance is claimed for `0.1.0-dev.6` until verified separately.

Historical dev.5, dev.4, and dev.3 artifact records below describe those earlier builds and remain unchanged.

## Run the browser application

Use `compose.yaml` with `compose.development.yaml` and the `coordination` profile. Supply unique instance values for the existing Compose variables and `MINER_AGENT_TOKEN`. For a trusted local appliance preview, explicitly set `TESTBENCH_APPLIANCE_MODE=true`. Ordinary Compose defaults to protected mode. A protected fresh installation may instead supply a unique `TESTBENCH_SETUP_CODE` of at least 24 characters or bootstrap its administrator through the local console. Start the database and web service first, run `php artisan migrate --force` in web, then start the remaining services. This avoids simultaneous initialization of the shared application storage volume.

The appliance and development preview use HTTP port 80 by default. Open `http://APPLIANCE_IP/` without a port suffix. The proxy runs as an unprivileged user on port 8080 inside its container; Docker maps host port 80 to it. For a development preview on a host where port 80 is already in use, set `TESTBENCH_HTTP_PORT` to another available host port and include that port in `APP_URL` and the browser URL. The packaged appliance uses port 80.

In fresh appliance mode, open `/` and use the application immediately. Current source offers a one-time [target firmware preference](../firmware-transitions.md) on Observe. Older bundled images keep the acceptance flows recorded below. There is no setup code, mandatory account form or shared default password. Anyone who can reach the unprotected appliance can use administration and saved results. Optional protection is under **Administration > Access protection**. Choose an email and a unique password of at least 16 characters to end automatic access on every browser. This preserves results and remains enabled after restart. Existing protected installations still require login. See [authentication](authentication.md) for recovery and hosted deployment behavior. Use HTTP only on a trusted local network.

## Import the appliance

Download the current OVA and its matching checksum from the [public development release](https://github.com/RandomDevelopment/asic-testbench-public/releases/tag/development). Follow the [README checksum and import commands](../../README.md#download-the-ova) before starting the appliance.

The AMD64 appliance uses BIOS boot, an AHCI disk controller, an E1000 network adapter, two virtual CPUs, 4 GiB RAM and a dynamically allocated 20 GiB virtual disk. Allow at least 8 GiB of free host disk space for initial use and more for retained results and backups. Use 4 GiB RAM. Application startup with 2 GiB has not been verified. No guest additions or SSH server are required.

1. In VirtualBox, choose **File > Import appliance**, select the `.ova`, and review the settings.
2. Before starting, open **Settings > Network > Adapter 1**, select **Bridged Adapter**, choose the physical Ethernet interface connected to the miner LAN and enable **Cable connected**. NAT may allow internet access but does not provide the intended inbound browser/LAN behavior. This task does not change the host's bridge, routing or hypervisor configuration.
3. Start the VM. Wait for application initialization. The console displays its DHCP IPv4 address and browser URL. Open that URL on your trusted LAN. No setup code or login is required for a fresh appliance.
4. Complete first-run setup, then open the operator bench. Use a real miner and explicitly authorize read access. Password protection remains optional under **Administration > Access protection**.
5. Shut the VM down normally. Preserve its disk when upgrading or removing the VM.

The appliance database image extends only the pinned upstream first-initialization server wait from 30 to 300 attempts. A QEMU software boot exceeded the original limit. Appliance web/proxy checks also allow 30 seconds per check after a three-second FPM check failed under software emulation. Appliance health/startup waits allow slow first initialization; canonical CI deadlines remain unchanged. Timezone-table import is skipped because the application records UTC and handles site timezones itself.

The root filesystem occupies 4 GiB and includes `cups`, `cups-client`, and `cups-filters` from the pinned Debian snapshot for the local IPP-Everywhere printer bridge on `172.30.88.1:631`. A separate persistent partition labeled `testbench-data` mounts at `/var/lib/testbench`. Docker volumes, instance keys/passwords, installed Compose configuration, update state, bench admission/credentials configuration (`/var/lib/testbench/instance/bench-config/config.json`), CUPS bridge configuration (`/var/lib/testbench/instance/printer-bridge/queue.json`), reports and database data remain there. Application image replacement does not replace this partition. Guest DHCP matches Ethernet adapter names `en*` and `eth*`; it excludes Docker interfaces so networkd cannot detach them from their bridges. The disk contains locked OS accounts, no pre-created application account, no instance password and no fixed MAC. Each first boot generates its own machine identity and instance secrets.

This development release bundles the initial application images because an approved signed distribution feed is not configured. That is a narrow exception to the intended thin appliance. The application remains a separate Compose deployment and can update without replacing the OVA. The OS/bootstrap lifecycle remains separate. The package is not claimed reproducible; the original reproducible bootstrap and release-candidate gates remain in place.

## Dev.5 candidate from accepted source

The historical dev.5 artifact was 554,024,960 bytes with SHA-256 `a2f3c71b95efa5e9ae86f90991c5f85de557020aea5f30d77cbbac244f33cb1f`. Use the [public development release](https://github.com/RandomDevelopment/asic-testbench-public/releases/tag/development) for current builds.

It was built from clean accepted source `87f9e78c784002844d5b14864fb266ac3779ba16`. The Debian filesystem was rebuilt from its pinned definition, including the current release helpers. Retained BIOS bootloader files were hash-verified against their recorded inputs and the new kernel. The [dev.5 verification record](evidence/mvp/artifact-verification-dev5.json) binds the source archive, all four new image identities, raw disk, VMDK, OVA, updater kit and actual rendered footer revision.

Archive members/manifests, raw/VMDK equivalence and read-only checks of both filesystems passed. The data partition is empty, machine identity is uninitialized and OS passwords are locked. The actual disk contains current helper bytes and the six expected service pins, including port 80 and appliance-mode forwarding. No packaging guest was booted for this candidate.

An isolated native container fixture used the exact new web, proxy and database images, with an internal network, no published host port, no source mount and no revision override. A fresh request opened `/observe` with HTTP 200 and no setup form. Laravel and the rendered footer identified the full source revision; the footer showed `87f9e78c7840`. The local operator and migration state survived application/database restart. Cleanup removed all owned fixture containers, volumes, networks and temporary secrets. This proof did not run an observation, export a report, enable protection, boot a VM or verify guest reboot persistence. Those source regressions passed in the separate accepted CI run; platform acceptance still follows the procedure below.

The dev.5 updater helpers and timer are included in that artifact. The current [automatic-update guide](automatic-updates.md) describes the compatible application baseline and host kit needed for anonymous updates. Preserve the retained guest disk and snapshot. Its installed version remains unverified.

## Historical dev.4 candidate

The consolidated candidate is `asic-testbench-0.1.0-dev.4-amd64.ova`, at `/opt/t3code/artifacts/asic-testbench-mvp/consolidated-dev4/appliance/asic-testbench-0.1.0-dev.4-amd64.ova`, 554,014,720 bytes. SHA-256: `598a8cfb9d01d6c71f21f54b25a5640310a5c88d8b35811b31b4914d68f8eaa8`.

It was built from clean source `636a7da88ebd5c81c08c8d1e8f6bd2ec76024f26`. It includes immediate appliance access, the legacy configuration repair, readable frozen observation reports, the S21 VNish reader correction and the private GitHub update downloader. The [candidate record](evidence/mvp/artifact-verification-dev4.json) binds the source archive, all four AMD64 images, OVA and VMDK identities. Documentation commits after that source revision do not change the candidate's identity.

Archive members, OVF XML and manifest hashes passed validation. Raw/VMDK contents match. Both filesystems passed read-only checks, and the data partition contains no initialized instance. The actual disk's Compose template and exact bundled images passed an isolated native-container check through the shared T3 browser: immediate access, HTTP/database/version health, a one-minute labeled replay, readable/text/JSON reports, selected-run diagnostics and application/database restart persistence. Seven replay samples covered 66 seconds; the saved report and automatic operator identity survived restart. Test-only configuration used loopback ingress and disabled physical-miner egress. These checks are not VM boot or VirtualBox import evidence.

This exact candidate has not booted in VM261110 or VirtualBox. The assigned guest's installed version remains unverified. Its older startup observations do not accept this candidate. The earlier local `VM261110-import.md` handoff is historical; its disk-replacement and management-access request is withdrawn. Nick retains control of Proxmox. Preserve VM261110, its disk and snapshot. Guest acceptance is user-operated after final source and artifact readiness, as described below. No guest reboot, final shutdown or custody release is inferred.

The initial images remain bundled under the documented development exception. Application updates remain separate from the OVA. The timer/downloader is included, but the approved signing/feed configuration and repository-read credential are absent. The appliance therefore stays usable with update status `unconfigured`. The [earlier actual version-change and rollback proof](evidence/mvp/automatic-update-proof.json) remains local HTTPS/container evidence, not a live private GitHub publication or assigned-guest update.

This is an unapproved development candidate with its original Symfony 8.1.8 dependency finding. PR161's accepted source does not change these artifact bytes. Historical Full CI run [42577354435](https://github.com/RandomDevelopment/asic-testbench/actions/runs/42577354435) failed producer admission before application acceptance. No trust changes, skips or release publication accompanied that build. The current MVP source still requires Full CI and PR review. Build a new artifact for acceptance. Existing issues #51, #52, #58 and #66 retain their broader acceptance work; diagnostic follow-ups remain #163.

## User-operated guest acceptance

These steps describe the bundled dev.5 candidate and its original replay UI. Current source uses the [operator bench](operator-setup.md).

This procedure is for the final candidate after its source and artifact checks. It does not authorize replacing the retained guest's disk or operating a VM now. No Proxmox access is requested.

1. Open the address displayed by the appliance. Record its URL and displayed version. A fresh appliance should open **Observe a miner** immediately. An existing protected installation should retain login. If a supposedly fresh appliance shows the old administrator setup page, report that page and version rather than creating an account to bypass the failure.
2. Open `/health` and confirm `{"status":"ok"}`. This is a liveness check; the saved-result round trip below checks database use. In **Appliance and update status**, record installed/available versions and update status. `unconfigured` is expected until approved release access exists.
3. Select **Replay, clearly labeled sample data**, leave the address empty, choose one minute, tick the authorization checkbox for sample replay and select **Start observation**. Wait for completion. Check timestamped samples and the explicit synthetic diagnostic label. This is not a qualifying PASS or a physical-miner result.
4. Open **View report**, **Download text report** and **Download JSON evidence**. Select that run and choose **Download diagnostics**. Keep the files locally and review the archive before sharing. It contains `manifest.json`, `version.json`, `observations.json` and `errors.json`; identifiers and addresses may remain. Nothing uploads automatically.
5. Close and reopen the browser and confirm the saved run remains. For a separately coordinated reboot check, first confirm no active test or unfinished safety action. Nick reboots the guest normally using his own controls, then reopens its actual console URL. Download the same text/JSON again and compare their SHA-256 hashes and sample history. Record the operator's reboot observation separately from browser evidence. A refresh or container restart does not prove guest reboot persistence.

Return the version, URL, observation ID, downloaded evidence and actual reboot outcome. Keep disks and snapshot until the remaining work is settled. No live miner, miner control, boot-menu recovery or disk replacement belongs to this replay check. Actual VirtualBox import evidence remains separate from Proxmox boot evidence.

## Historical dev.3 artifact

The immediate-access build is `asic-testbench-0.1.0-dev.3-amd64.ova`, at `/opt/t3code/artifacts/asic-testbench-mvp/immediate-access-dev3/asic-testbench-0.1.0-dev.3-amd64.ova`.

SHA-256: `dbc433eb2c163c88b44b60d8daeffe1770dc2efc4b8692d5730a329574b0e69a`.

It contains the application from `47b4a81cf7bbcda4ee0c5637e17be42b56fa5b4a`. [Exact identities and verification](evidence/mvp/artifact-verification-dev3.json) distinguish archive/filesystem/disk checks from VM boot. Archive manifest, checksum, raw/VMDK equivalence and a read-only filesystem check passed. The native application passed immediate access, one-minute replay, saved report, diagnostics, optional password protection and container/database restart persistence. The [software check record](evidence/mvp/first-use-software-checks.json) retains exact source metadata and limits. The [first-use screenshots](evidence/mvp/first-use-verification.json) show the real old setup page and new application at the same full-page viewport, with synthetic replay clearly labeled.

This exact OVA has not been boot-tested by this owner. Its earlier Proxmox observations concern the older supplied disk. The operator has assigned OpenClaw the existing guest's in-place dev.3 upgrade; this owner has no supported guest lifecycle access and has not verified its resulting image or configuration. Keep the existing data disk. A browser check still found first-administrator login, which does not identify the installed version. See the configuration repair below before considering another import. No guest stop, replacement, disposal or custody release was performed here.

The delivered candidate's dependency audit reported inherited Symfony 8.1.8. Its bytes and evidence remain unchanged by the accepted PR161 source reconciliation above. Normal MVP hosted CI/source/review acceptance is outstanding. No security exception, release publication, miner contact or new update service is implied.

## Existing appliance still asks for first-administrator setup

An in-place image upgrade can retain the pre-dev.3 `instance.env` and `compose.json`. Those files did not contain or forward `TESTBENCH_APPLIANCE_MODE`. Replacing the application image alone therefore leaves a fresh, unconfigured appliance at login. The browser cannot distinguish that configuration problem from an older image.

The corrected startup helper adds the missing appliance setting and forwards it to web/worker/scheduler while preserving all existing instance values, image pins and data volumes. It preserves an explicit mode setting. Existing protected accounts remain protected by the application even when appliance mode is enabled. Startup clears cached Laravel configuration and compiled views and runs the installed application's migrations.

Follow the host upgrade prerequisite first if the guest has an unpatched local CUPS bridge. [Host upgrade before activation](automatic-updates.md#host-upgrade-before-activation)

The one-time updater kit includes this startup helper and installs it without replacing images or restarting the application. The assigned guest operator must first finish the current dev.3-or-later image upgrade, confirm the guest identity and verify that no test or unfinished safety action is active. [Updater kit installation](automatic-updates.md#install-the-updater-kit-into-an-existing-appliance)

Start the corrected appliance service after installing the kit.

```sh
python3 /root/testbench-updater-kit/install.py
systemctl restart testbench.service
```

Open `/bench` again in a fresh browser session. An unconfigured appliance should open the setup wizard. No administrator account or setup code is needed. A previously protected installation should still require login. If login persists, the guest operator should inspect only the installed version, middleware availability, effective appliance-mode flag, migration presence and whether any account exists. Do not paste environment files or secrets into chat. This helper cannot add automatic-access code to a pre-dev.3 application image.

## Miner observations

On Bench, enter one exact IPv4 address, authorize read-only access, and select **Start**. Choose 1 to 120 minutes. Open **Settings > Firmware planning** to review the [firmware plan](../firmware-transitions.md) separately. At most two observations run together. The scheduler retains samples about every ten seconds independently of the browser. Closing the browser does not stop collection. Host interruption leaves a timestamp gap; this is not continuous healthy test evidence.

The development transport is a dedicated internal agent (`observation-agent` running `asic-rs` `0.8.11` behind loopback HTTP supervision on `:8082`). Live observation and authenticated firmware identification require a miner address in the configured bench networks and apply the site exclusions. Standalone development deployments supply those settings through `VNISH_BENCH_NETWORK` and `VNISH_BENCH_DENIED_NETWORKS`. The appliance can also use the saved [bench configuration](../operations/megaminer-bench.md). Both the PHP gateway and the Rust `asic-rs-agent` daemon enforce destination admission and bound responses and deadlines before exporting allowlisted telemetry. Missing or invalid credentials return `auth_failed`, while unrecognised miners return `unsupported` or `unavailable`.

Available evidence includes reported model, firmware compile/build version when supplied, MAC/serial when supplied, hashrate, accepted/rejected shares, uptime, per-chain chips/temperatures, fans and power when supplied. Missing power is unknown, not zero. An API version alone is not a firmware build. Live failures retain an unavailable sample and never substitute replay. Replay uses the existing hash-verified synthetic S21 fixture through the existing replay contract.

A separately authorized live read on 2026-11-09 identified one Antminer S21 running VNish 1.3.6, build `2026-09-24 06:04:04`. This firmware rejects the `version` command but supplies identity in `stats`. Adapter `s21-cgminer-read-1.1` accepts its parenthesized model label, retains the VNish version separately from the build timestamp, and includes firmware-reported overall/chain states and chain fault text. On this unit, chain 2 reported zero chips and `Failed to detect ASIC chips`; chains 1 and 3 each reported 108 chips. These are observed API reports, not verified physical stopped-state evidence or broad firmware support. The original unsupported run remains saved separately. The native preview agent is updated independently; the previously produced dev.3 OVA contains adapter 1.0 and is not relabeled as containing this correction.

Configure pools/settings, resume mining and stop the miner yourself in its own interface. **Stop observation** ends collection. Miner stopped state remains unverified. Flashing, configuration, resume, pause and stop verification are unsupported in this path.

Completed runs offer **View report**, **Download text report** and **Download JSON evidence**. The internal plain-text report follows a compact miner-test layout with identity, firmware, timing, hashrate/power, board states/faults, temperatures, fans and explicit missing fields. Date/time is UTC. A short observation with an explicit firmware/board fault freezes a diagnostic `FAIL`; a healthy-looking observation remains diagnostic only, even after 30 minutes. This is separate from the full profile evaluator. Zero chips or an inactive board alone do not establish a bad board. Missing power stays unavailable, and efficiency is calculated only when the same sample contains power and a positive hashrate. Owner, sticker rating, target, control-board type and firmware branding remain unavailable in this observation path. A MAC-derived worker suffix is labeled as derived, not configured worker readback. Warm-up and physical stopped state remain unverified.

New results freeze template-versioned text, its SHA-256 and the source-snapshot hash in the saved JSON. Downloads return those retained bytes and reject mismatched text/source hashes. Historical JSON is unchanged; its text view preserves the old collection outcome and explicitly notes that no diagnostic fault verdict was frozen. It does not retrospectively grade old observations. The last successful reading keeps its own timestamp if a later sample is unavailable. Replay is labeled as synthetic. These are internal observation reports, so addresses and identifiers may remain. Full customer-report schemas, immutable corrections and PDF/printing continue through the existing report workflow under #41–44.

Completed runs have a saved JSON report with timestamped safe responses. Runs shorter than 30 minutes are diagnostics. Observation-only runs do not issue PASS, even at 30 minutes. The documented requirement of 30 continuous healthy minutes under the complete profile remains unchanged.

## Development updates

**Appliance status** controls automatic application updates. The default is off. After opt-in, the appliance checks the public GitHub development prerelease anonymously and verifies the bundle against GitHub's SHA-256 asset metadata. Full CI verifies the exact main push before the workflow publishes that revision. See the [automatic-update guide](automatic-updates.md) for the compatible baseline, installer, trust model and live acceptance.

New bundles use schema version 3 and require a compatible host updater. The current updater also accepts legacy schema versions 1 and 2. Both multi-image schemas include `observation-agent` and `proxy`. Appliances with an unpatched local CUPS bridge need the host upgrade before they can apply new bundles. [Host upgrade before activation](automatic-updates.md#host-upgrade-before-activation)

The updater rejects destructive migration changes before acquiring maintenance (`destructive_migration_rejected`) and rejects unreviewed forward migration additions without a matching `"additive"` entry in `config/automatic-update-migrations.json` (`unclassified_migration_rejected`). It dumps and gzip-verifies `pre-update.sql.gz` before reviewed additive migrations and persists `release_pending` before removing the dump. At boot, recovery runs before `testbench-start` launches `web` or migrations. The updater replaces the images for `web`, `worker`, `scheduler`, `discovery-worker` when present, and any additional images in the bundle. It checks the version and revision and records a durable post-update wizard flag.

An activation or health failure restores `previous-compose.json` and checks the prior application. A failed recovery retains maintenance and records `recovery_required`. The prior image and persistent data remain available. An interrupted activation resumes rollback on the next check. Completion is persisted as `release_pending` before maintenance is released. Recovery from that state only finishes the release, never restarts images. Retrying release with the same already-released fence succeeds. A changed lease records `recovery_required` for inspection. Do not clear maintenance while hardware safety work is unfinished. The console owner can inspect `/var/lib/testbench/instance/update-status.json`, restore the retained Compose file and use the local `app:development-update` maintenance command only after inspecting the retained owner/fence and safety state. Never delete data volumes as recovery.

The guest has no interactive OS password or SSH server. For disk-owner maintenance, power down and take a VirtualBox snapshot first. At the GRUB menu press `e`, append `init=/bin/bash` to the Linux line, and boot that edited entry with Ctrl+X. Remount `/` read-write if needed and run `mount /var/lib/testbench` before inspecting instance files. Keep this temporary maintenance boot off the miner network. Use the saved Compose configuration and retained application images for recovery, then reboot normally. The kernel edit applies only to that boot.

Live OVA acceptance is still open. Find the timestamped updater log in **Download debug logs** on **Appliance status**.

## Local diagnostics

On **Appliance status**, choose **Download debug logs** to save a local archive of testbench application and host logs. Enable **Administration > Access protection** to restrict the download to a signed-in administrator. In open appliance mode, anyone who can reach the appliance has the same access as on Appliance status. The appliance prepares a snapshot after boot and refreshes it about every five minutes. The page shows when it was collected.

The `.tar.gz` is a rolling snapshot of current and retained previous boot journals, a journal filtered to `testbench*` units and `docker.service`, and Compose logs for `web`, `worker`, `scheduler`, `database`, `proxy`, and `observation-agent`. It also contains a tail of `storage/logs/laravel.log`, the support fields from `update-status.json`, and appliance build and configured image identifiers. The manifest records when collection finished and identifies truncated or unavailable sources. Journals are newest first, with 4 MiB of input per boot group and 2 MiB for the unit log. Compose logs use up to 2,000 lines and 1 MiB per service. The observation-agent log uses up to 5,000 lines and 2 MiB to retain discovery request and response records. The Laravel tail uses up to 1 MiB. The collector queries application services only. Miner logs, Observe run evidence, firmware diagnostics and print diagnostics have separate workflows.

The collector removes known credential values and lines with recognized environment assignments, credentials, headers, private keys, or PHP stack arguments before the web service can read the archive. It omits raw `instance.env` and credential files. Logs can still contain addresses, hostnames, identifiers, and secrets in unrecognized text or formats. Keep the archive local and review any excerpt before sharing it. The download never submits the archive anywhere.

Appliances built with this feature keep journald on the `testbench-data` partition under `/var/lib/testbench/journal`, mounted at `/var/log/journal` before the boot journal flush. Journal rotation targets 128 MiB of total journal use with 8 MiB files and leaves 512 MiB free when space permits. A reboot preserves the retained previous boot for `journalctl -b -1`. Messages still buffered at the time of a hang can be lost. Older appliance images need the new host files and mount configuration. An application-only updater cannot change journal retention or install the collector.

Open **Settings > Local diagnostics**. Select live runs, including runs without a saved report, and choose saved report summaries, telemetry readings, and optional run application logs and errors. Set a UTC window as needed. The start is inclusive and the end is exclusive. A saved report summarizes its whole run, so it is included only when its run fits within the window. The preview shows the evidence counts, omissions and estimated size. Download collects the selection again, so active runs can change between preview and download. Both use the authenticated `GET /observe/diagnostics` route and require `report-export`. The application records previews and download requests as distinct actions for each included run.

The local `.tar.gz` includes `manifest.json`, `version.json`, and `observations.json`. Selecting **Run application logs and errors** adds `application-logs.json` and `errors.json`. Logs come from retained, hash-checked bench application events for the selected runs. Older observations may have no retained events. Sample error codes come from the selected runs. The exporter also reports recognized faults from the report and telemetry categories you include. Selecting logs includes recognized faults recorded in those events, even when telemetry is excluded. The manifest records requested and included scope, versions, omissions, missing selections, limits and collection failures. Read it before relying on partial evidence.

The exporter checks stored evidence against a field and value allowlist each time. It projects normalized values and drops saved text, raw vendor responses, general application logs, environment files, account data, pool configuration and private firmware. It replaces run, device, customer, worker and network identifiers with aliases that match within that archive. The archive uses fixed filenames and includes no replacement map. Retained evidence is unchanged. Run times, readings and firmware details can still identify the miner or run. Review the archive and share only the relevant excerpt. Downloads stay local unless you share them.

Select up to 20 runs. Collection reads one database snapshot and limits work to 1,500 sample records and 1,000 application log entries per bundle. It omits individual reports over 1 MiB, readings over 64 KiB and log documents over 16 KiB. It rejects a selection above 16 MiB of input evidence, or a tar or gzip archive above 8 MiB, including archive overhead. Collection and compression have a five-second budget, and the appliance accepts one preview or download at a time. Narrow the scope if it times out or reaches a limit. The server assembles the export in memory and creates no temporary archive files. It releases the export slot after streaming, interruption or expiry. The download window is 30 seconds once the response is ready. The appliance PHP-FPM worker has a process alarm that ends a stalled transfer and releases its export slot. Run metadata retains the full run interval for context.

## Source builds and validation

```sh
python3 scripts/appliance/build-rootfs.py --output /private/debian-rootfs
python3 scripts/appliance/build-mvp.py --rootfs /private/debian-rootfs/rootfs.tar --output /private/boot-candidate --web-image LOCAL_WEB_IMAGE --proxy-image LOCAL_PROXY_IMAGE --observation-image LOCAL_OBSERVATION_IMAGE --database-image LOCAL_APPLIANCE_DATABASE_IMAGE
python3 -B -m unittest discover -s tests -p 'test_mvp_*.py' -v
./scripts/testing/run.sh application
./scripts/testing/run.sh database --filter 'ApplianceAccessTest|DevelopmentMvpTest|AuthenticationTest|ApplianceOperationsTest'
./scripts/testing/run.sh quality
./scripts/testing/run.sh analyse
```

The [development release workflow](../../.github/workflows/development-release.yml) runs `scripts/appliance/build-development-release.sh REVISION OUTPUT_DIRECTORY` on a disposable GitHub-hosted Linux runner. It uses the existing Debian and appliance producers, installs BIOS GRUB directly on the loop-mounted disk image, and checks both filesystems read-only. Packaging verifies the VMDK against the raw disk and checks the archived OVF, disk references and manifest. This procedure performs no guest boot. VirtualBox import and first-boot acceptance remain operator steps.

The disk build writes [the source tree's third-party notices](releases.md#commands) to `/opt/testbench/notices.txt` next to `compose.json`. It requires the bundled web image's Composer lock to match the source tree. Compare the source SHA and image IDs in `build.json` when checking notices against a bundled image. Debian package copyright files remain under `/usr/share/doc`.

The development root filesystem rebuilds CUPS from Debian's authenticated snapshot. Its `definition.json` and package inventory record the printer admission patch and installed package versions. Build a fresh root filesystem before packaging the appliance with the updated bridge.

## Existing issue ownership

This bounded implementation relates to #12/#54 for setup, #16/#108/#59 for the live read boundary, #51/#52 for appliance packaging, #55/#56/#57/#58 for update/backup/recovery, and #66 for development release delivery. Broad firmware, full onboarding, security, reproducibility, publication and hardware acceptance criteria remain open. No production-safe miner control or firmware release is implied.

## Recorded software evidence

The local [update proof](evidence/mvp/update-proof.json) records an actual application container change from `0.1.0-dev.1` to `0.1.0-dev.2`, HTTP/database/version health, unchanged saved-report bytes, and rollback after a deliberately unhealthy test-only image labeled `dev.3`. That test image has a different digest from the current dev.3 appliance image. It uses disposable Ed25519 keys and clearly synthetic metadata for unused image roles, scan and reproducibility statements. This verifies activation and recovery integration, not release security, reproducibility or production signing authority. No signing private key is retained or included in the OVA.

The shared browser verified the real application, a one-minute sample replay, its saved report and a downloaded diagnostics archive. [Before](evidence/mvp/before.png) and [after](evidence/mvp/after.png) are real application captures with labeled synthetic data. The full-page before and after captures use the same 1280 by 2000 viewport.

The historical dev.2 [artifact verification record](evidence/mvp/artifact-verification.json) identifies that earlier OVA and separates archive validation, QEMU BIOS boot, guest initialization, browser functionality and physical hardware evidence. That dev.2 disk booted Debian, mounted persistent data and displayed its DHCP URL and then-required setup code. This evidence does not establish a dev.3 boot. Complete clean-first-boot application acceptance was not obtained here. An initialized test disk completed migrations and started the containers, but PHP-FPM responses exceeded proxy deadlines under QEMU TCG. The native-container browser application and actual update/rollback integration passed. VirtualBox and KVM are unavailable in this environment. Treat the OVA as a development candidate for import testing, not an accepted appliance release.
