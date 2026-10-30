# Core schema conventions

Issue #8 adds only `sites`, `bench_slots`, and `miners`. All have stable application-generated ULIDs, UTC `created_at` and `updated_at` timestamps, and a nullable `source` provenance field. An unknown model remains NULL. A miner row has no IP, MAC, ownership, chassis rating, or controller identifier. Identity history and attributed chassis facts belong to #18 through #22.

A site owns named slots. The pair of site ID and slot name is unique. A slot's nullable `active_miner_id` references at most one miner. Its unique index prevents one miner occupying two slots. Multiple empty slots are valid. Foreign keys restrict deletion of referenced records; this slice has no soft deletion or history rewriting.

Use chronological `YYYY_MM_DD_HHMMSS` migration names. Create referenced tables before dependent tables; reverse that order on rollback. Every schema change needs MariaDB up/down/rebuild behavior tests through the disposable lifecycle. Do not use SQLite to claim MariaDB relationship or uniqueness behavior.

Historical rollback tests install only their migration and its prerequisites before exercising rollback and rebuild. They must not roll back later immutable report history. The current report migration deliberately refuses destructive rollback; disposable full-schema resets use `migrate:fresh` instead. Never use that reset against an existing installation.

User attribution and audit actions belong to #12. Versioned profiles belong to #13. Workflow states and events belong to #23 and #24. Telemetry and artifacts belong to #26 through #28. Firmware records belong to #33 through #40. Reports and print state belong to #41 through #48. Those issues add their own tables and behavior; this migration does not preempt them.

```sh
./scripts/testing/run.sh database --filter CoreSchemaTest
./scripts/testing/run.sh test
```

No migration or schema came from the quarantined archive.

## Firmware catalog and transition evidence

Migration `2026_10_22_000001_create_firmware_catalog.php` adds immutable `firmware_artifacts`, `firmware_artifact_revocations`, and `firmware_artifact_purges`. An admitted manifest has a unique content digest and release identity, canonical metadata hash, keyed integrity signature, approving administrator, and timestamp. Withdrawal and private-byte removal append attributed records. MariaDB triggers reject updates or deletes of these histories. Private bytes remain outside public storage and database exports. See [catalog intake and storage](firmware-catalog.md).

Firmware plans and attempts reuse the existing exact-target tables. Content-hashed `target_evidence` and `target_read_artifacts` retain ordered stages, tool-stream artifacts, readback, catalog-manifest references, original outcomes, and later reconciliation observations. A matching read after an unknown attempt preserves the original unknown record and does not grant another write. [Transition evidence](firmware-transition-evidence.md) defines retention, redaction, and authorized exports. No existing observation, workflow snapshot, target manifest, or release record is rewritten.

## Bench assignment history

Issue #107 adds `bench_assignment_events` for explicit operator assignment and removal. Each immutable row references the slot, miner, optional current identity decision, acting user, action, reason and UTC recorded time. An auto-increment database sequence orders association history and the latest event ID fences stale forms. MariaDB update/delete triggers retain events. The existing unique `bench_slots.active_miner_id` index still prevents one miner occupying two slots. An association transaction updates that current pointer and appends its event atomically under the identity-registry lock. No historical observation or workflow row changes when a miner moves. Legacy assigned slots keep their existing pointer without invented historical events. See [bench setup and assignment](bench-setup.md) for validation and recovery boundaries.

New workflow target snapshots include nullable `assignment_event_id` to identify the current slot placement exactly. The bench also matches miner, chassis, canonical controller and reviewed identity decision before presenting a run's safety as current. Missing association fields remain compatible with legacy placements that have no event history. A later placement or controller review makes the old run historical without rewriting its frozen evidence. No additional column or backfill is required.

## Frozen report history

Issue #41 adds immutable `report_versions` and a serialized `report_heads` pointer per finalized workflow. Versions retain canonical report data, source hashes, schema, issuance time and predecessor. Unique workflow/version and workflow/source keys prevent duplicate issuance. MariaDB triggers reject version updates/deletes and require the head to advance to its own workflow's successor without reducing its safety sequence. Rollback refuses to delete issued history. See [frozen reports](../architecture/reporting.md) for reconciliation, compatibility and forward recovery.

Issue #42 adds `report_artifacts`, keyed by report version, audience and format. It retains exact rendered bytes, byte count, content hash, source snapshot hash and template version. Database triggers reject updates/deletes, and migration rollback refuses to remove issued artifacts. Report jobs retry missing artifacts independently of workflow results and terminal safety. The [text artifact contract](../architecture/reporting.md#text-artifacts) defines authorized exports and reproducibility.

Issue #43 reuses this table for `report-pdf-1.0` without rewriting existing text artifacts. Reconciliation fills missing customer/internal PDF artifacts for historical snapshots as well as new versions. A complete version has one text and one PDF artifact for each audience. Both formats retain their own byte hashes and lengths; [PDF rendering](../architecture/reporting.md#pdf-artifacts) uses the same frozen facts and download authorization.

Issue #44 adds immutable `report_corrections` with unique predecessor/successor report references, workflow, acting user, canonical correction document, hash and timestamp. A correction atomically appends its new snapshot, advances the locked report head and retains attribution. User foreign keys prevent deletion of an attributed account; the frozen actor name remains unchanged after a rename. Rollback refuses to destroy correction history. Corrections amend report physical facts only. They never rewrite inventory facts, evaluation, prior snapshots or artifacts. See [corrections and history](../architecture/reporting.md#attributed-corrections-and-history).

Printer submission adds immutable `printers`, `printer_checks`, and `print_events`
plus retained `print_jobs` with protected request identity and state transitions.
See [printing](printing.md) for migration recovery, capability checks, submission
deadlines and exact-artifact references.

## Print completion and appliance operations

The forward print-lifecycle migration adds immutable parent/copy/policy request
identity, completion deadlines and fenced polling claims. `print_observations`
retains normalized exact-job status and references `print_raw_responses`, whose
payloads use application-key encryption. Both tables reject update/delete. Print
job transitions preserve the original document and external job identity. Reprints
create linked rows; manual confirmation appends evidence.

`appliance_control` is the single seeded maintenance row. `release_candidates`
retains immutable signed envelopes, verified manifest identity and content hashes.
`appliance_backups` and `appliance_updates` retain bounded operation state and
attempt metadata. `appliance_events` is append-only attributed evidence. Update
step tokens/deadlines and maintenance fences prevent stale workers from committing
another attempt. Restore sets a new fence and `recovery_required` instead of
reactivating the saved control state. See [operations](appliance-operations.md).

These migrations retain history and require forward recovery. Disposable schema
reuse restores `appliance_control` alongside the discovery and identity lock rows.
