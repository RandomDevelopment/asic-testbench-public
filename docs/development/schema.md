# Core schema conventions

Issue #8 adds only `sites`, `bench_slots`, and `miners`. All have stable application-generated ULIDs, UTC `created_at` and `updated_at` timestamps, and a nullable `source` provenance field. An unknown model remains NULL. A miner row has no IP, MAC, ownership, chassis rating, or controller identifier. Identity history and attributed chassis facts belong to #18 through #22.

A site owns named slots. The pair of site ID and slot name is unique. A slot's nullable `active_miner_id` references at most one miner. Its unique index prevents one miner occupying two slots. Multiple empty slots are valid. Foreign keys restrict deletion of referenced records; this slice has no soft deletion or history rewriting.

Use chronological `YYYY_MM_DD_HHMMSS` migration names. Create referenced tables before dependent tables; reverse that order on rollback. Every schema change needs MariaDB up/down/rebuild behavior tests through the disposable lifecycle. Do not use SQLite to claim MariaDB relationship or uniqueness behavior.

User attribution and audit actions belong to #12. Versioned profiles belong to #13. Workflow states and events belong to #23 and #24. Telemetry and artifacts belong to #26 through #28. Firmware records belong to #33 through #40. Reports and print state belong to #41 through #48. Those issues add their own tables and behavior; this migration does not preempt them.

```sh
./scripts/testing/run.sh database --filter CoreSchemaTest
./scripts/testing/run.sh test
```

No migration or schema came from the quarantined archive.

## Firmware catalog and transition evidence

Migration `2026_10_22_000001_create_firmware_catalog.php` adds immutable `firmware_artifacts`, `firmware_artifact_revocations`, and `firmware_artifact_purges`. An admitted manifest has a unique content digest and release identity, canonical metadata hash, keyed integrity signature, approving administrator, and timestamp. Withdrawal and private-byte removal append attributed records. MariaDB triggers reject updates or deletes of these histories. Private bytes remain outside public storage and database exports. See [catalog intake and storage](firmware-catalog.md).

Firmware plans and attempts reuse the existing exact-target tables. Content-hashed `target_evidence` and `target_read_artifacts` retain ordered stages, tool-stream artifacts, readback, catalog-manifest references, original outcomes, and later reconciliation observations. A matching read after an unknown attempt preserves the original unknown record and does not grant another write. [Transition evidence](firmware-transition-evidence.md) defines retention, redaction, and authorized exports. No existing observation, workflow snapshot, target manifest, or release record is rewritten.
