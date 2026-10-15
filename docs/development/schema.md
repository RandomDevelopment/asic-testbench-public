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

Issue #107 adds `bench_assignment_events` for explicit operator assignment and removal. Each immutable row references the slot, miner, optional current identity decision, acting user, action, reason and UTC recorded time. An auto-increment database sequence orders association history and the latest event ID fences stale forms. MariaDB update/delete triggers retain events. The existing unique `bench_slots.active_miner_id` index still prevents one miner occupying two slots. An association transaction updates that current pointer and appends its event atomically under the identity-registry lock. No historical observation or workflow row changes when a miner moves. Legacy assigned slots keep their existing pointer without invented historical events. See [bench setup and assignment](bench-setup.md) for validation and recovery boundaries.

New workflow target snapshots include nullable `assignment_event_id` to identify the current slot placement exactly. The bench also matches miner, chassis, canonical controller and reviewed identity decision before presenting a run's safety as current. Missing association fields remain compatible with legacy placements that have no event history. A later placement or controller review makes the old run historical without rewriting its frozen evidence. No additional column or backfill is required.
