# Development application auto-updates

## Enable automatic updates

On **Appliance status**, turn on **Automatically install development updates**. It starts off on a fresh appliance. While off, the updater does not look up the release, download a bundle or start an activation. The page shows the installed version and the last actual check, or **Never**. The timer first runs two minutes after boot and then every 15 minutes. The opt-in is independent of optional appliance password protection. The existing appliance administrator permission protects the control.

Turning the switch off stops new requests and cancels a download at its next read boundary. If the updater already committed the replacement Compose configuration, it completes the health check and will restore the previous application if needed. Recovery from an earlier interrupted activation also runs with the switch off.

## GitHub release and trust

The appliance checks the `development` prerelease in the public [RandomDevelopment/asic-testbench repository](https://github.com/RandomDevelopment/asic-testbench/releases/tag/development). It uses anonymous HTTPS. GitHub and the people and workflows allowed to publish releases for that repository control the channel.

The updater accepts release metadata only at the exact GitHub API repository and tag endpoint. Bundle downloads use the GitHub asset ID and can redirect only to the allowed GitHub asset hosts over HTTPS. The updater validates the resolved public addresses, actual peer, certificate and hostname. It verifies the asset size and GitHub's SHA-256 digest before extracting it. The bundle contains a manifest and one Linux amd64 OCI application image. The name carries the first-parent commit count and full commit SHA, which must match the manifest. The updater rejects older sequences and lower application versions and checks the OCI manifest, config and layer digests before Docker loads them.

Full CI runs on pushes to `main` as well as its PR, manual and scheduled triggers. After a successful main push run, [Development release](../../.github/workflows/development-release.yml) fetches that exact public revision anonymously and builds the application image. A separate GitHub-hosted job verifies the Full CI gate and checks that the tested commit remains in `main` history. The built-in Actions token has release write permission only in the publisher job and is supplied to the fixed publish step. An older run skips publication if a newer tested revision has already published. The publisher uploads a revision-named bundle before pruning older copies and retains two uploaded bundles. Select an asset by its filename and manifest when inspecting provenance. The `development` release tag identifies the channel and GitHub's generated source archives refer to the commit that created the tag.

Public visibility is an owner action tracked in [#61](https://github.com/RandomDevelopment/asic-testbench/issues/61) and [#65](https://github.com/RandomDevelopment/asic-testbench/issues/65). Development publication and anonymous appliance checks need a public repository. Publication starts after the first successful main push run once the repository is public. GitHub can also rate-limit appliances sharing an outbound IP. These failures leave the installed application running and retry on the timer. The separate [stable and beta](releases.md) release contracts retain their existing verification rules.

## Activation and recovery

Downloads may run during a test. Activation requires at least 60 seconds of sustained idle and a fenced maintenance lease. An active observation or workflow, incomplete final pause, and the other existing maintenance blockers prevent activation. The updater verifies a local backup and compares migration-file hashes before and after loading the candidate. Releases with changed migrations need a separately reviewed upgrade. The updater replaces only the web, worker, scheduler and configured discovery worker images. It preserves persistent data and checks HTTP, database access, version and revision before completing.

An unhealthy candidate restores the retained Compose configuration and image, verifies recovery health, and records `rolled_back`. The timer skips the failed revision. An interrupted activation recovers before checking GitHub. Interrupted backup or failed recovery can hold maintenance with `recovery_required`. The [MVP recovery instructions](mvp.md#development-updates) describe disk-owner access. Inspect the recorded owner, fence, backup and safety state before intervening. Keep the data volumes and any unfinished hardware safety action intact.

The systemd journal records UTC timestamps for checks, downloads, verification, idle admission, backup, activation, health, rollback, wizard flags and failures. **Appliance status > Download debug logs** includes the updater unit in `journal/units.log` and filtered update state in `update-status.json`. A local appliance owner can also use `journalctl -u testbench-update.service --utc`. Review an export before sharing it. Step logs exclude request URLs and subprocess output.

## Wizard contract

The UI overhaul can include `appliance.automatic-updates` in its setup wizard, with the same values and `setAutomaticUpdates` action used by the Appliance page. `DevelopmentUpdatePreferences` reads the opt-in and offers the administrator-authorized update action. Missing preferences mean off.

After a healthy activation, the updater durably records `post_update_pending` as the installed commit SHA. The application reads that flag through `DevelopmentUpdatePreferences::postUpdateRevision()`. The [post-update wizard](operator-setup.md) appears on Bench for administrators and calls `acknowledge($revision)` when the operator completes it. Acknowledging the matching revision hides the wizard immediately, and the next timer run clears the host flag even when automatic updates are off. Acknowledging an older revision leaves a newer flag pending. The Appliance page uses live updater state. Tests use disposable release records.

## Install the updater kit into an existing appliance

An existing guest needs this updater's host helpers and an application image that includes the new control. The delivered dev.5 image predates the discovery-lanes migration on main, so it needs a compatible baseline through a fresh appliance build or a separately reviewed, data-preserving upgrade. The kit changes host helpers and the timer. It preserves the application, configuration and data. An authorized maintenance restart is needed to mount preferences on an existing Compose instance. Confirm the assigned guest, idle state and completed safety actions before any restart. See the [MVP repair instructions](mvp.md#existing-appliance-still-asks-for-first-administrator-setup).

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
