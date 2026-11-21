# Release, backup and update operations

The [development MVP guide](mvp.md) describes the separate host executor for signed, schema-compatible application images. The [automatic-update guide](automatic-updates.md) covers its private GitHub downloader and one-time guest installation. The existing application controls below remain replay tools.

Issues #55, #57 and #56 share a persisted maintenance gate. The application page at
`/appliance` requires administrator authorization. Release execution uses replay
services. It does not pull images, migrate a deployed database, restart services
or activate a deployed release.

## Signed local candidates

Stage candidate files under `storage/app/private/releases/FOLDER`. The folder name
contains only ASCII letters, numbers, underscores and hyphens. Supply
`envelope.json` and the eight artifacts described in [release verification](releases.md).
Configure trusted Ed25519 public keys, revoked digests, the expected public builder
ID and bootstrap version in `config/appliance.php` through reviewed installation
configuration. Keys and policy come from outside the candidate. A candidate cannot
supply its own trust root, clock, installed version or sequence floor.

Use **Verify local candidate** to check the signature, key lifetime/revocation,
channel, semantic version, sequence, schema compatibility, artifact bytes, image
pins and provenance bindings. A verified candidate and its original signed
envelope are immutable records. The updater repeats verification before each
step. Deleting or changing staged files blocks progress.

The installed sequence and version floors advance only at commit. Changing the
channel requires an attributed administrator action. **Authorize exact replay
recovery** requires a reason and an already retained candidate. It permits only
that candidate to cross a version or channel floor. Current signature, key,
revocation, artifact and compatibility checks still apply. Recovery does not
lower the general acceptance floors or authorize publication or deployment.

After a failed rollback, authorize the exact retained recovery candidate and then
request its replay update. Authorization leaves maintenance held. The request
requires the failed attempt to own the current fence and all activity blockers to
be clear. It records the failed attempt as `rejected` with a `recovery_superseded`
event linking the replacement, increments the fence and transfers maintenance
directly to the replacement attempt. It repeats prefetch, backup and health checks.
No ordinary bench request can run between these attempts. Active updates, stale
owners and isolated restored databases cannot use this recovery path.

Key rotation is an installation procedure. Add a reviewed public key while retaining
keys needed by saved rollback candidates, verify candidates signed by the new key,
and then retire the old signing authority. Revocation overrides retention. Never
copy a private signing key into the application, candidate folder or database.
No application action provisions or rotates signing keys.

## Maintenance and replay updates

`appliance_control` owns the maintenance state, owner ID, monotonic fence, idle
start, channel, schedule, installed manifest and version/sequence floors. Workflow
intake, lease acquisition, discovery, report correction and print requests take
the identity-registry lock before checking this gate. A new request resets the
sustained idle window. Terminal safety is never disabled by this gate.
Matching workflow idempotency keys and print request keys return the existing ID
during maintenance without changing its state, resetting the idle window or
queuing work. Authorization and request-conflict checks still apply. New workflows,
print requests and reprint intents remain blocked.

An update waits for the configured idle window, default 60 seconds. Active or
unsafe workflows, incomplete final pause, active or stale leases, queued work,
discovery, unresolved workflow actions, missing/pending reports, print/recovery
work and running backups block acquisition. Stale leases are blockers, not evidence
of safety. Failure to obtain the gate leaves the update waiting.

Each scheduler invocation executes at most one step per attempt:

1. Acquire the fenced maintenance lease after sustained idle.
2. Verify the candidate and simulate image prefetch.
3. Simulate quiescence.
4. Create and verify a pre-update backup.
5. Simulate migration and candidate health.
6. Commit replay installed state and release maintenance.

Every attempt and step retains its evidence. Worker interruption leaves a step
claim with a deadline. After that deadline, reconciliation enters rollback instead
of repeating an ambiguous activation step. A failed prefetch, backup, migration or
health check enters rollback. Rollback verifies the backup when one exists.
Successful replay rollback retains the prior installed version. Failed rollback
leaves maintenance held and records `recovery_required`; no timer clears it.

`complete_replay` and `rolled_back_replay` describe simulations. They are not
claims that an appliance was updated or restored. A deployed transport must have
separate authorization, destination admission, exact candidate verification,
platform-specific reconciliation and security review before it can replace the
replay runtime. The scheduler does not dispatch an update onto its own database
queue, which would otherwise conflict with the empty-queue gate.

## Local backups and isolated restore

Backups are compressed local archives with SHA256 integrity checks. They are not
encrypted and require no separate backup key. Files include instance credentials
and remain private to the appliance account. New directories use mode `0700` and
archive files use `0600`; they are not exposed through a download endpoint.

A backup requires exclusive idle maintenance. It captures a consistent MariaDB
transaction, database-backed reports/artifacts, reviewed local firmware artifacts,
the application encryption key and configured printer credentials. The archive
uses the versioned `ASICBACKUP2` format with a checksum and gzip payload. Its private
local file must be written, flushed, synchronized and hashed before the database
records `verified`. A successful write alone is insufficient. Failed attempts keep
a failure record. Acquiring standalone maintenance and recording `creating` commit
together. Creation has a 30-second deadline. The minute scheduler marks
expired `creating` attempts `interrupted` and records the interruption. A standalone
backup then releases only its own maintenance lease; an update retains its lease
until rollback completes. A late writer must still own the original fence and an
unexpired `creating` row before it can record `verified`. Reconciliation never
accepts or restores a partial archive. Files left by a killed process remain
subject to manual retention and cleanup.

Metadata binds the source database fingerprint, migration set, installed manifest,
application version, reason, actor and archive hash. The private archive directory
is configured by `appliance.backup_root`; the default is
`storage/app/private/backups`. Metadata and diagnostic pages never expose keys or
configuration values. Retain verified backups until a newer
backup has passed an isolated restore and every linked update/rollback retention
requirement has expired. This implementation does not automatically delete backups.
External storage, externally managed secrets, printer hardware state and the
signing-key store need separate operator backup procedures. This is a bounded
logical snapshot, not point-in-time recovery. Snapshots have a conservative 64 MiB buffering budget and a 100,000-row limit
per table. Archives are also limited to 64 MiB;
a larger installation needs a reviewed streaming backup implementation.
Firmware payloads count toward the cumulative snapshot budget, including Base64
encoding and entry overhead, before each file is read into memory.

`Backups::restoreIsolated` only restores into a different, freshly migrated,
guarded disposable MariaDB database under `APP_ENV=testing`. It verifies the
archive and migration set, refuses populated targets and unsafe workflow/lease/
print snapshots, restores data transactionally, checks foreign-key references and
writes private artifact/configuration files to a new temporary directory. The
restored control row is fenced and set to `recovery_required`. No lease or workflow
resumes automatically. Appliance audit records and prior attempts are retained.
Interrupted backups and updates cannot resume; historical verified backup records
require fresh storage/integrity verification before use. Previous archive files remain
subject to their separate operator retention policy. A failed or interrupted restore target must be discarded;
it must never replace a running database.

Earlier pre-release encrypted `ASICBACKUP1` archives are not accepted by the
keyless reader. Create a new verified backup before an update; existing archives
are not rewritten or deleted.

The container `backup-restore` scenario creates its restore schema and user only inside
its own disposable MariaDB container. The probe explicitly returns a failure exit
code on verification errors and verifies representative table counts and the blocked
restored state. The separate `persistence` scenario exercises disk-backed database
replacement. No production connection or external backup service is used.

## Checks

```sh
./scripts/testing/run.sh unit --filter 'SignedReleaseTest|BackupArchiveTest'
./scripts/testing/run.sh database --filter ApplianceOperationsTest
./scripts/testing/containers.sh backup-restore
./scripts/testing/containers.sh persistence
./scripts/testing/run.sh quality
./scripts/testing/run.sh analyse
```

The tests cover keyless round trips, checksums, corruption, maintenance exclusion,
sustained idle, interrupted backups and steps, late writers, health failure,
successful replay rollback and failed rollback. Actual deployed updates, live backup
destinations and production restore remain operator-controlled operations.
