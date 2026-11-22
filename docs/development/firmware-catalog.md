# Firmware catalog and private intake

Issues #33 and #37 add reviewed immutable manifests selected by exact profile versions. Catalog admission does not establish driver or hardware support. The current driver still accepts only its explicit synthetic firmware versions, S21 model and synthetic-board control board. An operator may admit private firmware or vendor-tool bytes for review and storage. The current driver rejects their use as unsupported.

Administrators use the Firmware catalog page to upload a local file and metadata, explicitly authorize its verification policy, inspect verification evidence, publish a profile version containing the exact manifest ID, revoke an artifact and remove revoked private bytes. Choose the new version for a site on the Profiles page. Existing profile versions remain unchanged. The page and every component action require `administrative-configuration` permission. Selection for a workflow also requires `workflow-approval` permission and membership in that workflow's exact profile version.

## Manifest version 1

`App\Domain\FirmwareArtifact` validates `firmware-catalog-1.0`. All fields below are required. Unknown keys, including nested credential values, fail validation. References use two identifier segments, such as `operator/source-20261022`. They cannot contain URLs, query strings, credentials or paths outside that reference format. Use a private source-record reference when the original location is private. This application never fetches it.

A future downloader must enforce the separate `artifact_acquisition` purpose in [destination admission](destination-admission.md) before fetching bytes or obtaining credentials. Catalog approval does not admit a network destination. Download admission also does not replace the catalog's provenance, hash, signature-policy or private-storage checks. Network acquisition remains outside this local intake contract.

The following example describes harmless synthetic text. The declared digest and size match the text file created by this command. Confirm them locally before admission. It is not an example for real firmware.

```sh
printf '%s\n' 'Harmless synthetic firmware catalog test bytes.' > /tmp/catalog-synthetic.txt
sha256sum /tmp/catalog-synthetic.txt
wc -c < /tmp/catalog-synthetic.txt
```

```json
{
  "schema_version": "firmware-catalog-1.0",
  "kind": "firmware",
  "family": "vnish",
  "distributor": "synthetic",
  "version": "synthetic-2.0",
  "models": ["S21"],
  "control_boards": ["synthetic-board"],
  "source_class": "synthetic",
  "origin_ref": "synthetic/origin",
  "notices_ref": "synthetic/notices",
  "notices": "Synthetic text only. No vendor firmware is included.",
  "license": "Unlicense",
  "redistribution": "private",
  "acquired_at": "2026-10-22T00:00:00Z",
  "released_at": "2026-10-21T00:00:00Z",
  "sha256": "76335279d148ba9ba02c3ad2d92434764aff70fee6a58f99fb1f1ae44bfe6bb2",
  "size_bytes": 48,
  "verification_policy": "synthetic-only-1.0",
  "support_status": "synthetic-only",
  "transition_requirements": {
    "source_families": ["stock", "braiins", "vnish"],
    "requires_stock": true,
    "credentials": [],
    "physical_preparation": []
  }
}
```

`kind` accepts `firmware` or `vendor-tool`. `family` accepts stock, braiins, vnish, luxos or other. Compatibility lists contain distinct model and board identifiers. Version identifiers must include a number. Mutable release labels, URLs, and common firmware filenames cannot identify a release. The release identity binds kind, family, distributor, version and sorted compatibility sets. A different hash cannot replace that identity. An existing SHA-256 cannot be admitted under another name, even after revocation or removal of its bytes.

Both UTC timestamps use `YYYY-MM-DDTHH:MM:SSZ`. Release time cannot follow acquisition time; acquisition time cannot be in the future at intake. SHA-256 and byte size must match the actual copied bytes. Intake accepts at most 12 MiB. Notice text is mandatory, limited to 8192 bytes, and retained with its reference and license identifier. No notice or license is inferred from a filename or vendor label. The redistribution field is `private` or `permitted`; neither value enables export or bundling.

`source_class: user-supplied` requires `verification_policy: operator-sha256-1.0` and `support_status: unsupported`. This policy permits unsigned bytes only after an administrator explicitly reviews and authorizes the declared digest, provenance, compatibility and notices. `synthetic-only-1.0` is restricted to synthetic provenance and distributor. Unknown policies and policies requiring signatures are rejected. There is no signature-required policy implementation or implicit signature waiver. A future signature policy must add its actual verification before admission or use, as [ADR-0011](../adr/ADR-0011-third-party-provenance-outside-executable-code.md) requires.

Transition requirements declare source families, whether a stock intermediate is required, and symbolic credential and physical-preparation requirements. They never contain credential values. Current driver resolution accepts only its implemented synthetic requirement set, empty credential and preparation requirements, and exact synthetic firmware versions. Other requirement combinations remain unsupported. Catalog compatibility declarations never replace the [exact-target checks](exact-targets.md), current driver capability checks, source detection, fencing or post-transition readback.

## Admission, integrity and revocation

`FirmwareCatalog::intake($actor, $metadata, $localFile, true)` calculates SHA-256 from private copied bytes and checks the declared size before inserting a manifest. Original filenames and temporary source paths are discarded. The server records the reviewing administrator and review time. The canonical document has a SHA-256 hash and an HMAC using the application key. Retain that key with protected backups. Rotating it without an explicit catalog migration causes previous approvals to fail verification.

MariaDB triggers reject updates and deletes on manifests, revocations and cleanup records. Revocation appends a withdrawal reason, actor and time. It blocks future selection and verification, including a previously frozen plan. Revocation never edits the old plan or profile. Reading historical profile configuration still works, so reports can explain an earlier selection. Publishing or selecting it again verifies all referenced catalog entries and blocks withdrawn or missing bytes.

`resolve($actor, $profileVersionId, $manifestId, $model, $controlBoard)` returns `artifact` and `revision`. The artifact retains the driver's existing field shape and uses `firmware-artifacts/<ULID>` as its reference. The revision contains schema version, manifest ID, manifest hash, complete metadata and the server review record. Freeze this exact revision with each transition.

`verify($artifact, $revision)` authenticates the complete artifact against the stored manifest, verifies the HMAC, metadata hash, declared digest, stored byte size, compatibility and current revocation, and compares the frozen revision. It returns the stored revision. Call it before planning, before staging and immediately before each use. It returns no bytes or storage paths. Internal workers may call it without a browser session; the exact-target executor still owns mutation authorization. Verification failures throw `WorkflowFailure` with `invalid_destination`, `unsupported` or `changed_plan`. Missing firmware-artifacts references must not gain a synthetic fallback.

`revision($manifestId)` performs catalog verification independently of driver support. The administrator UI uses it to display valid private user-supplied metadata while driver resolution remains unsupported. It never returns bytes or filenames. Outside an explicit transaction its lock lasts only for the read. Call verification inside the same guarded transaction as a synthetic effect to retain the manifest row lock. Withdrawal lookup then uses a current locking read, so an earlier REPEATABLE-READ snapshot cannot hide a committed revocation. Revocation takes the same manifest lock, so it cannot race an in-progress guarded effect. Planning and execution acquire the identity-registry lock before any catalog artifact lock. Planning keeps exact-target authorization, catalog approval and frozen evidence in one transaction, so failed approval rolls back the proposed manifest and synthetic initial state. Selection, approval and execution acquire multiple catalog rows in ascending manifest-ID order. Real worker staging and use will require an equivalent separately reviewed byte-handoff contract.

## Storage, access and cleanup

Bytes live at `storage/firmware-private/<manifest ULID>`, outside the served local and public filesystem roots. The directory requires mode `0700`; files require `0600`. Symlinks and changed permissions fail verification. Intake uses exclusive file creation and a restrictive creation mask. Files have no supplied extension or name. There is no artifact download route. The Docker build allowlist excludes all storage contents, including private artifacts, temporary uploads and filename sidecars. Dockerfiles create the required writable directories themselves. Restrict the storage volume and backups to the application account. Do not symlink this directory into the web root, include it in images, export it as a report artifact, or publish it through general diagnostic bundles.

Livewire stores browser uploads before the admission action runs. `config/livewire.php` pins these uploads to the local `firmware-temporary` disk at `storage/firmware-private/tmp/livewire-tmp`. `FILESYSTEM_DISK` and `LIVEWIRE_TEMPORARY_FILE_UPLOAD_DISK` cannot redirect this storage to public or remote disks. `config/filesystems.php` gives Livewire's reserved `tmp-for-tests` disk the same private configuration, so real browser uploads under `APP_ENV=testing` work without a storage fake. Temporary directories use `0700`; upload bytes and their `.json` original-filename sidecars use `0600`. Both disks stay outside served roots and have no public file serving. File previews are disabled. The signed temporary-upload endpoint also requires an authenticated administrator and retains its request throttle. Do not override these private disk definitions in deployments.

The file limit is 12 MiB in Livewire, the catalog action and PHP. PHP's request-body limit and nginx's body limit are 13 MiB to allow multipart overhead. The PHP settings are in `docker/uploads.ini`; the proxy setting is in `docker/nginx.conf`.

A failed admission removes its copied file. The Livewire action deletes both its temporary bytes and filename sidecar after successful admission, rejected policy authorization, invalid metadata or digest, or lost administrator permission. Livewire's temporary-upload retention removes abandoned bytes and sidecars older than 24 hours when a subsequent upload finishes. `purge($actor, $manifestId)` requires revocation and removes private bytes while retaining the immutable manifest, review, revocation and cleanup event. It is safe to repeat. A crash after file deletion can leave the cleanup event absent; retry records it. `cleanupOrphans($actor)` removes regular ULID-named files older than one hour only when their IDs have no manifest row. Its page action requires administrator permission. Registered artifacts, recent uploads, symlinks and unrelated filenames remain untouched. Revoked bytes remain private until explicit cleanup; there is no automatic deletion of historical metadata.

## Focused validation

```sh
./scripts/testing/run.sh test --filter 'FirmwareArtifactTest|FirmwareCatalogTest|FirmwareCatalogMigrationTest'
./scripts/testing/run.sh database --filter ProfileTest
./scripts/testing/run.sh test --filter FirmwareCatalogUploadTest
```

The catalog tests use harmless text in disposable storage and isolated MariaDB. They cover private intake, explicit authorization, profile membership, exact compatibility, wrong/truncated/replaced/missing bytes, frozen revision changes, duplicate digests, replacement release identities, missing notices, unknown secret-bearing fields, unsupported private firmware, revocation, cleanup, SQL immutability and Livewire selection. They do not prove physical firmware compatibility, vendor signatures, vendor tools or hardware behavior. The parent integration registers the route and navigation and calls verification at actual plan/staging/use boundaries. Canonical commands run the final integrated tree; catalog unit and database checks do not replace those integration checks.
