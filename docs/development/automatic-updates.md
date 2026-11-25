# Development application auto-updates

Issues #55, #56, #57, #58 and #66. This extends the [development MVP](mvp.md) host executor. It uses the existing signed [manifest](releases.md) and [image evidence](release-builds.md), backup and maintenance contracts. The browser's older release tools still execute replay workflows.

## What the appliance does

The systemd timer checks two minutes after boot and every 15 minutes afterward. It reads the `development` prerelease in the existing private `RandomDevelopment/asic-testbench` GitHub repository. There is no new hosting platform, public repository or telemetry service. The feed assets are `envelope.json` and `testbench-update.tar.gz`. The development channel uses the existing signed `beta` manifest contract.

The downloader verifies HTTPS certificates and hostnames, admits only GitHub API/asset hosts with public DNS answers, and sends the read credential only to the repository's GitHub API path. Redirects cannot send it to the asset CDN. The downloader ignores inherited HTTP proxy settings. A package needs GitHub's SHA-256 asset digest, the separately trusted manifest signature, signed image evidence and matching image bytes. Downloads have a five-minute deadline, a 1 GiB compressed limit and a 2 GiB extracted limit. Extraction admits only the 17 expected regular files. The cache retains three verified candidates and removes its abandoned download folders.

Downloads may run while the application is busy. Activation waits for at least 60 seconds of sustained idle, with no active observation, workflow, unfinished final pause or other existing maintenance blocker. It creates an integrity-verified local backup, updates web, worker, scheduler and any discovery workers, clears persisted compiled views, and checks HTTP, database access and installed version. Persistent data and saved reports remain on their existing volumes. Proxy, database and miner-agent images are outside this executor's update scope. Database migration file hashes must be identical. The dev.2-to-dev.3 schema change therefore requires the separate initial upgrade, not this executor.

An unhealthy candidate restores the retained Compose file and previous application image, checks recovery health, and records `rolled_back`. That exact failed candidate is not activated repeatedly. Interrupted activation resumes recovery before contacting GitHub. Interrupted backup or failed recovery holds maintenance with `recovery_required`. Inspect the recorded owner/fence, backup and safety state before manual recovery. Never delete data volumes or clear an unfinished hardware safety action to make an update proceed. The [MVP recovery instructions](mvp.md#development-updates) describe disk-owner access.

Open **Appliance** to see installed and available versions, automatic-update configuration, last check, status and errors. The page refreshes status every ten seconds. `unconfigured` means the release connection is missing. `download_failed` leaves the installed application running. `waiting_idle` means activation is blocked by activity or the sustained idle window. `current` means the installed signed sequence is current. The browser's replay release forms do not configure or trigger the host updater.

## Install into an existing dev.3 guest

An existing appliance needs the one-time updater kit. It does not need another OVA or replacement data disk. The installer preserves instance configuration, volumes and separately supplied release trust. It also installs the corrected appliance startup helper for persisted pre-dev.3 configuration. Installing the kit does not restart application containers. Apply that startup correction only after the existing image upgrade and idle/safety checks, as described in the [MVP repair instructions](mvp.md#existing-appliance-still-asks-for-first-administrator-setup). It retains prior helper/unit files under `/var/lib/testbench/instance/updater-recovery/` and enables the timer. It changes no host networking or hypervisor settings.

The guest operator must confirm the actual assigned guest identity and dev.3 installation first. Coordinate with any upgrade already in progress. This document supplies no new access or lifecycle authority.

Transfer the kit and its independently supplied SHA-256 checksum through the operator's existing supported guest access. Inside that guest, as root:

```sh
sha256sum -c testbench-updater-kit.tar.gz.sha256
install -d -m 0700 /root/testbench-updater-kit
tar -xzf testbench-updater-kit.tar.gz -C /root/testbench-updater-kit
python3 /root/testbench-updater-kit/install.py
systemctl status testbench-update.timer
```

Use the actual delivered filename if it differs. Verify the archive checksum before extraction. The kit's internal checksums detect accidental changes but do not substitute for the externally verified archive identity. The installer refuses an uninitialized non-appliance layout. Remove the extracted kit after verifying installation. Retain its recovery backup.

When the owner has supplied approved release access, replace the plain `install.py` command above with:

```sh
python3 /root/testbench-updater-kit/install.py --connect /root/approved-update-access
```

The separate access directory must belong to root, have mode `0700`, and contain only `trusted-keys.json`, `policy.json` and `github-read-token`. The public-key and policy files must belong to root and must not be writable by other users. The token must be a regular root-owned file with mode `0600`, not a symlink. A fine-grained GitHub token should select only `RandomDevelopment/asic-testbench` and grant **Contents: read-only**. The installer cannot verify that remote scope offline. Never include this directory in the updater kit, source tree, diagnostics or a public artifact. No private signing key belongs there.

The installer verifies Ed25519 key fingerprints and validity windows, requires at least one currently usable key, validates the expected HTTPS builder identifier and digest revocations, and checks the kit's reviewed build lock. It creates the root-only feed configuration, copies the read credential and approved public trust, and enables automatic checks. It refuses any existing release configuration, including partially configured installations; those use the existing reviewed operator procedure. Running without `--connect` preserves that configuration. No key rotation, release publication or credential creation occurs.

Invalid inputs fail before helper or trust files change. A failed file installation restores prior helpers and their permissions and removes newly installed connection files. Prior helpers remain in the recovery directory. The timer starts after the installer releases its lock so its first check can run. Neither installer command restarts application containers. An automatic check can subsequently activate a valid release only after the existing idle and safety checks.

This command validates local configuration. It cannot prove the supplied credential's remote scope, approve signing authority or publish a release. The next timer check reports authentication, missing-publication, signature or download failures without replacing the running application. The original dev.4 OVA is unchanged; this connection command is delivered in the revised one-time updater kit.

Build a kit locally with:

```sh
python3 scripts/appliance/package-update.py --kit --output /private/testbench-updater-kit
```

The output directory must not exist. This creates the directory, `.tar.gz` and `.tar.gz.sha256`. Packaging does not install it on the development host or guest.

## Connect the release feed once

No live release signing authority, feed assets or appliance read credential has been provisioned. Those are still required before unattended remote updates work. No test signing key, broad developer credential or unsigned fallback is included.

The repository owner must approve the exact release publication to the private `RandomDevelopment/asic-testbench` repository, tag `development`, marked prerelease. Existing source, normal CI, independent review and release-security gates still apply. Publish only reviewed signed manifest/image evidence and image bytes. The packaging command below does not sign, create a release, upload or approve anything. Disposable proof candidates are never publication inputs.

```sh
python3 scripts/appliance/package-update.py --candidate /private/approved-candidate --trust /private/approved-trust --installed-version 0.1.0-dev.3 --output /private/development-feed-assets
```

Publish the exact resulting `envelope.json` and `testbench-update.tar.gz` together. Candidate layout matches the existing image builder: `image-envelope.json` plus `web`, `proxy`, `miner-agent` and `database` directories, each containing `image-1.oci`, `sbom.spdx.json`, `scan.json` and `provenance.json`. Keep complete immutable release evidence separately. Signed image references remain digest-bound even though this executor obtains the bytes from the GitHub release archive instead of a registry.

For the one-command connection above, the release owner independently supplies the public keyring, builder/revocation policy and scoped read credential. The kit supplies the reviewed build lock and exact development-feed configuration. These release inputs do not exist yet; the command does not create an authority or accept a candidate's own trust.

Manual installation remains available. The guest owner independently installs these root-owned files under `/etc/testbench-release/`:

- `trusted-keys.json`, using the existing keyring contract. Public keys only.
- `policy.json`, with the approved `builder_id` and `revoked_digests` list.
- `build-lock.json`, matching the reviewed release image lock.
- `github-read-token`, mode `0600`, containing a credential limited to reading this private repository's releases. Use supported private secret delivery. Never paste it into chat or copy a developer's broad GitHub CLI token.
- `feed.json`, mode `0600`, with this exact configuration:

```json
{"release_tag":"development","automatic":true,"token_file":"/etc/testbench-release/github-read-token"}
```

Keep private signing keys outside the guest, images, source tree and download assets. The root-only token file cannot be a symlink. Set `automatic` to `false` to check available versions without downloading or installing. To check immediately after provisioning, run:

```sh
systemctl start testbench-update.service
systemctl status testbench-update.service
journalctl -u testbench-update.service --no-pager -n 30
```

The detailed root-owned state is `/var/lib/testbench/instance/update-status.json`. The application receives a read-only, filtered status file with no token. Disconnecting or breaking the feed does not stop the application. Normal checks retry after 15 minutes; the application must remain idle before activation.

## Current dev.5 kit

Fresh dev.5 appliances already include the current updater helpers. The separately packaged kit is `/opt/t3code/artifacts/asic-testbench-mvp/consolidated-dev5-87f9e78c/testbench-updater-kit-dev5-87f9e78c.tar.gz`, 31,381 bytes, SHA-256 `dc52b8e2a22fb8afade6b904ddfcf269200692a1b7c60f436334ced80891e80f`. Its installer and ten payloads match accepted source `87f9e78c784002844d5b14864fb266ac3779ba16`; archive members and payload checksums passed validation. The [dev.5 record](evidence/mvp/artifact-verification-dev5.json) binds those actual bytes.

This was packaging and hash validation, without an installation or new connection proof. Use the existing installation procedure only from an already authorized maintenance shell in an initialized appliance. The kit creates no maintenance access. It preserves previous helpers and application data and does not replace application images or restart the application. Real signing trust, release assets and repository-read credentials remain separate approved inputs. No live release, guest update or rollback is claimed. Historical fixture proofs below retain their original scope.

## Verification limits

[The recorded integration proof](evidence/mvp/automatic-update-proof.json) distinguishes an actual HTTPS fixture download and Docker version change from a live GitHub publication or guest/VirtualBox test. Disposable test-only Ed25519 signatures exercise authentication, while unused role, scan and reproducibility metadata remain synthetic. They establish no production release authority. The assigned guest and physical miner are outside this local proof.

The [connection-kit record](evidence/mvp/updater-connection-verification.json) identifies revision `dev.4-connection-r1`, at `/opt/t3code/artifacts/asic-testbench-mvp/updater-connection-dev4-r1/testbench-updater-kit.tar.gz`, SHA-256 `dcc494ea691dbb44b961f5e2ab68170b39a7c48019fd0eea41e1e5a81f7b6bb9`. All 40 MVP checks and the complete 501-case canonical Python discovery passed locally. The initial repository wrapper was interrupted with exit 143 and is not counted as passing; its contract and 19-fixture validation had passed before the separate complete discovery run. This does not replace required hosted CI/review acceptance.

The actual archive was extracted and installed into a disposable filesystem root with independent test-only access inputs. Its installed downloader made real HTTPS requests, verified a signed synthetic available-version manifest and retained the installed version/configuration/saved report when the package was unavailable. It ran no Docker command. Public status omitted the disposable credential. Test signing/trust/TLS/credential material was removed. This connection proof is separate from the earlier actual application-version transition, and neither is VM261110 or live GitHub evidence. The normal downloader/executor bytes and existing OVA remain unchanged.
