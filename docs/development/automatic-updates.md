# Development application auto-updates

## Enable automatic updates

On **Appliance status**, turn on **Automatically install development updates**. It starts off on a fresh appliance. While off, the updater does not look up the release, download a bundle or start an activation. The page shows the installed version and the last actual check, or **Never**. The timer first runs two minutes after boot and then every 15 minutes. The opt-in is independent of optional appliance password protection. The existing appliance administrator permission protects the control.

Turning the switch off stops new requests and cancels a download at its next read boundary. If the updater already committed the replacement Compose configuration, it completes the health check and will restore the previous application if needed. Recovery from an earlier interrupted activation also runs with the switch off.

## GitHub release and trust

The appliance checks the `development` prerelease in the public [RandomDevelopment/asic-testbench repository](https://github.com/RandomDevelopment/asic-testbench/releases/tag/development). It uses anonymous HTTPS. GitHub and the people and workflows allowed to publish releases for that repository control the channel.

The updater accepts release metadata only at the exact GitHub API repository and tag endpoint. Bundle downloads use the GitHub asset ID and can redirect only to the allowed GitHub asset hosts over HTTPS. The updater uses the shared [destination policy](destination-admission.md) with separate metadata and artifact purposes. Every redirect gets a fresh admitted address snapshot. The updater verifies the actual peer before TLS and checks the certificate and hostname. A bundle can contain up to 1 GiB of payload. It streams within the original five-minute feed budget, with a separate bounded HTTP framing allowance. It verifies the asset size and GitHub's SHA-256 digest before extracting it. Legacy schema version 1 bundles contain the manifest and `web.oci`. Schema version 2 bundles add `observation-agent.oci` and `proxy.oci`. New schema version 3 bundles declare `host_admission: destination-admission-1` in the manifest. The asset filename carries the first-parent commit count and full commit SHA, which must match the manifest. The updater rejects older sequences, lower application versions, extra archive members and mismatched manifest digests, and verifies every OCI config and layer digest before Docker loads the image.

Full CI runs on pushes to `main` as well as its PR, manual and scheduled triggers. After a successful main push run, [Development release](../../.github/workflows/development-release.yml) fetches that exact public revision anonymously and builds the `web.oci`, `observation-agent.oci` and `proxy.oci` images into a schema version 3 bundle. A separate GitHub-hosted job verifies the Full CI gate and checks that the tested commit remains in `main` history. The built-in Actions token has release write permission only in the publisher job and is supplied to the fixed publish step. An older run skips publication if a newer tested revision has already published. The publisher uploads a revision-named bundle before pruning older copies and retains two uploaded bundles. Select an asset by its filename and manifest when inspecting provenance. The `development` release tag identifies the channel and GitHub's generated source archives refer to the commit that created the tag.

Public visibility is an owner action tracked in [#61](https://github.com/RandomDevelopment/asic-testbench/issues/61) and [#65](https://github.com/RandomDevelopment/asic-testbench/issues/65). Development publication and anonymous appliance checks need a public repository. Publication starts after the first successful main push run once the repository is public. GitHub can also rate-limit appliances sharing an outbound IP. These failures leave the installed application running and retry on the timer. The separate [stable and beta](releases.md) release contracts retain their existing verification rules.

## Host upgrade before activation

Older updaters reject schema version 3. A host with the local CUPS bridge needs the patched
appliance root filesystem and host updater before it can activate one of these bundles. An
application-image update leaves the host CUPS packages and updater in place. The updater kit
does not upgrade the local CUPS host packages and refuses installation on an unpatched bridge.
Follow the [IPPS queue migration](printing.md#appliance-ipps-queue-migration) for those appliances.
A compatible host without the bridge can install the updated kit.

On a compatible existing guest, install the matching updater kit before relying on Bench discovery. The kit refreshes the host console helper that publishes the active IPv4 subnet and the debug-log collector that includes a full discovery scan. An image-only update leaves these host helpers in place. A dev.6 guest with an unpatched local CUPS bridge first needs the patched appliance root filesystem described in the [IPPS queue migration](printing.md#appliance-ipps-queue-migration). See [Install the updater kit](#install-the-updater-kit-into-an-existing-appliance).

## Activation and recovery

Downloads may run during a test. Activation requires at least 60 seconds of sustained idle and a fenced maintenance lease. An active observation or workflow, incomplete final pause, and the other existing maintenance blockers prevent activation.

Before acquiring maintenance, the updater compares `{basename: sha256}` of `/workspace/database/migrations/*.php` on the running `web` container against the candidate `web` image (`--network none`). If any existing migration file was modified or removed, the updater rejects the candidate with `destructive_migration_rejected` before acquiring maintenance or loading extra images. If any new migration file was added without a matching SHA-256 and `"classification": "additive"` entry in `config/automatic-update-migrations.json`, the updater rejects it with `unclassified_migration_rejected` before acquiring maintenance. When hashes match with no forward migrations, the updater restarts `web`, `worker`, `scheduler`, optional `discovery-worker`, and (when those images are in the bundle) `observation-agent` and `proxy` when present.

When the candidate adds reviewed additive migrations cleanly, the updater acquires maintenance, creates an application backup, saves `previous-compose.json`, stops `worker`, `scheduler`, optional `discovery-worker` and `web`, and writes an atomic `0600` `instance/pre-update.sql.gz` dump via `mariadb-dump` verified through gzip EOF (`-- Dump completed`). If the update is canceled or disabled before `activating`, the updater restarts the previous services and removes `pre-update.sql.gz` during completion. Otherwise it sets `restart: no` on OVA services (so Docker does not restart candidate containers ahead of boot recovery), records `state='activating'` (with `migrations_applied=True` and `pre_update_dump='pre-update.sql.gz'`) BEFORE writing the new `compose.json`, starts `web`, runs `artisan config:clear`, `migrate --force` and `view:clear`, then starts the remaining services. After HTTP, database, version and revision health pass, the updater persists `release_pending` before unlinking `pre-update.sql.gz` and releasing maintenance (preserving `release_pending` so any transient unlink failure retries cleanly on the next run).

An unhealthy candidate, interrupted activation, or reboot during activation stops any non-database containers and triggers rollback before normal startup launches `web` or runs migrations (`testbench-start` invokes `update.py --recover-only`). The updater restores `previous-compose.json`. If `migrations_applied` was recorded, it stops all updatable services, verifies `pre-update.sql.gz` before dropping and recreating the database, streams the dump back into `mariadb` using deadline-aware non-blocking writes (failing on timeouts or broken pipes), restarts the previous services, verifies prior health, persists `release_pending` before unlinking `pre-update.sql.gz`, and records `rolled_back`. If rollback fails or the dump fails verification, the updater keeps `pre-update.sql.gz` and holds maintenance with `recovery_required` (and `testbench-start` stops app containers and skips launching application services). The timer skips the failed revision. An interrupted backup also holds maintenance with `recovery_required`. The [MVP recovery instructions](mvp.md#development-updates) describe disk-owner access. Inspect the recorded owner, fence, backup and safety state before intervening. Keep the data volumes and any unfinished hardware safety action intact.

The systemd journal records UTC timestamps for checks, downloads, verification, idle admission, backup, dump, migration, activation, health, rollback, wizard flags and failures. **Appliance status > Download debug logs** includes the updater unit in `journal/units.log` and filtered update state in `update-status.json`. A local appliance owner can also use `journalctl -u testbench-update.service --utc`. Review an export before sharing it. Step logs exclude request URLs, bench secrets and subprocess output.

## Wizard contract

The UI overhaul can include `appliance.automatic-updates` in its setup wizard, with the same values and `setAutomaticUpdates` action used by the Appliance page. `DevelopmentUpdatePreferences` reads the opt-in and offers the administrator-authorized update action. Missing preferences mean off.

After a healthy activation, the updater durably records `post_update_pending` as the installed commit SHA. The application reads that flag through `DevelopmentUpdatePreferences::postUpdateRevision()`. The [post-update wizard](operator-setup.md) appears on Bench for administrators and calls `acknowledge($revision)` when the operator completes it. Acknowledging the matching revision hides the wizard immediately, and the next timer run clears the host flag even when automatic updates are off. Acknowledging an older revision leaves a newer flag pending. The Appliance page uses live updater state. Tests use disposable release records.

## Install the updater kit into an existing appliance

An existing guest needs this updater's host helpers and an application image that includes the new control. The delivered `dev.5` OVA predates five migrations on `main` (classified `manual_only` in `config/automatic-update-migrations.json`), so adopting `0.1.0-dev.6` from a pre-migration `dev.5` image requires a fresh appliance installation or a separately reviewed, data-preserving upgrade rather than an automatic update. The kit installs the updater and log collector alongside the timer; older guests upgraded only with the updater kit lack host CUPS and firewall admission and do not advertise the local CUPS bridge. It preserves the application, configuration and data. An authorized maintenance restart is needed to mount preferences on an existing Compose instance. Confirm the assigned guest, idle state and completed safety actions before any restart. See the [MVP repair instructions](mvp.md#existing-appliance-still-asks-for-first-administrator-setup).

To build a kit locally, choose an output directory that does not exist.

```sh
python3 scripts/appliance/package-update.py --kit --output /private/testbench-updater-kit
```

The command creates the directory, its `.tar.gz` and a separate checksum file. Transfer the kit and independently supplied SHA-256 checksum through the assigned appliance's supported maintenance access. Verify the checksum before extracting it into a root-only directory. Run the following as root inside the initialized guest.

```sh
sha256sum -c testbench-updater-kit.tar.gz.sha256
install -d -m 0700 /root/testbench-updater-kit
tar -xzf testbench-updater-kit.tar.gz -C /root/testbench-updater-kit
python3 /root/testbench-updater-kit/install.py
systemctl status testbench-update.timer
```

The installer keeps the previous helper files under `/var/lib/testbench/instance/updater-recovery/`. The new updater ignores legacy connection settings. If a guest was connected to the former private feed, the owner can revoke its legacy repository credential. The log exporter masks a retained legacy credential in old logs while its owner-only file remains available.

## Acceptance still open

Live acceptance requires an owner-approved public repository, a successful post-merge publication, and a separately authorized compatible OVA. Verify default-off operation, anonymous polling, waiting behind a running test or unfinished final pause, a healthy update, saved data and logs, one-time wizard acknowledgment, and recovery from a bad candidate on that OVA. Keep [#55](https://github.com/RandomDevelopment/asic-testbench/issues/55), [#56](https://github.com/RandomDevelopment/asic-testbench/issues/56) and [#66](https://github.com/RandomDevelopment/asic-testbench/issues/66) open. The [dev.5 artifact record](evidence/mvp/artifact-verification-dev5.json), [earlier integration proof](evidence/mvp/automatic-update-proof.json) and [earlier connection-kit record](evidence/mvp/updater-connection-verification.json) document the historical builds and their own verification limits.
