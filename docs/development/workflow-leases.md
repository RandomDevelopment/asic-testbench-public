# Miner and bench-slot leases

Issue [#22](https://github.com/RandomDevelopment/asic-testbench/issues/22) adds atomic per-MAC and per-slot leases with retained fencing counters. Both resources belong to one persisted claim. Ordinary acquisition requires workflow approval, a reviewed miner, an exact normalized unicast MAC matching its current canonical identity, and a bench slot already associated with that miner. Unresolved identity conflicts block acquisition and later guarded stages. A controller transfer also retires its source assignment, so both new acquisition and an existing source worker fail identity validation after the transfer.

```php
$claim = app(\App\Application\WorkflowLeases::class)->acquire(
    $actor, $minerId, $slotId, $expectedMac, $workflowId, 30,
);
```

The workflow reference is an application ULID. `Workflows` persists its state separately; the lease service correlates ownership and audit events with that ID. Leases last 1 through 120 seconds. An idempotent acquisition for the same active workflow and target returns its existing claim and fences without extending expiry. A different active target for that workflow fails. Ranges, IPs, placeholder synthetic MAC strings, multicast, broadcast, and unknown MACs fail closed. The current agent's placeholder MAC cannot authorize a hardware workflow.

The existing identity registry row serializes short lease transactions with identity decisions. Acquisition obtains both resource rows, validates both owners, replaces only expired claims, increments both counters, and commits one claim and an audit event. Failure commits neither half of the pair. Separate processes racing for the same target produce one successful claim and one busy rejection. Counters survive release and expiry and cannot be deleted or decreased. Integer exhaustion fails closed.

Workers carry claim ID and both fences in trusted job payloads. `renew` requires unexpired ownership of both resources and current identity/slot metadata. `release` checks the same conditions and preserves the counters. A replaced or expired worker cannot renew, release its replacement, or enter a guarded stage. Duplicate release of an already released claim is harmless.

`run($claimId, $macFence, $slotFence, $stage)` validates both leases before and after a bounded database stage inside one transaction. If the stage outlives its lease, its database effects roll back. This helper is for short persisted stage changes. It must not run a thirty-minute test, sleep, or perform an irreversible external operation inside the transaction. Workflow and scheduler callers retain their own idempotency keys for effects.

All workers must use synchronized trusted application clocks. Expiry is stored with millisecond precision. Canonical identity and fact ordering use database sequences instead of clock-derived ULID order. A restart retains claims, counters, expiry, ownership, and events. The next acquisition can expire at most the claims occupying its two requested resources. It never performs broad cleanup.

The Bench page shows owner, workflow reference, slot, MAC, state, age, and expiry for all active claims and the latest 20 terminal claims. Expired active claims remain available for inspection and recovery regardless of how many newer workflows completed. Administrators can recover one expired active claim with a reason; they cannot force-release a live claim. Operators can inspect ownership but cannot perform administrative recovery. Recovery clears only rows still owned by that claim and retains counters. Acquisition, renewal, release, expiry, recovery, and rejected acquisition are append-only audit events correlated by workflow reference. Authorized requests with a valid workflow ULID also audit invalid MAC or lifetime validation as `invalid_target`, then retain the original validation exception. Raw rejected target text is never stored. Invalid workflow references cannot correlate an event and fail validation without entering the audit table. System renewals/releases have no human actor; the claim retains its acquiring operator.

A lease does not prove hardware identity or grant mutation permission. The safety-mutation gate remains denied. The separate replay-mutation gate authorizes the current synthetic adapters. `ExactTargets` validates fresh identity and both fences immediately before each replay write, then verifies readback. Workflow stages use the paired guard. Live operations remain disabled. Database rollback, backup restoration, and fencing-counter reset must never occur while old workers can still execute.

The lease tests were committed before implementation. The standalone target tests failed with exit 2 for the missing class, then passed after implementation. Canonical tests cover pair acquisition, duplicate dispatch, competing starts, renewal, worker expiry/replacement, stale fencing, changed identity/slot, expired-only administrative recovery, transaction rollback, and audit/counter retention:

```sh
./scripts/testing/run.sh database --filter WorkflowLeaseTest
./scripts/testing/run.sh test
./scripts/testing/run.sh browser
./scripts/testing/run.sh format
./scripts/testing/run.sh analyse
```

Concurrency uses disposable MariaDB and child PHP processes in the private test network. No miner, printer, firmware tool, infrastructure service, or existing database is contacted.

Lease acquisition also checks retained incomplete workflows through the existing lease service's shared query. Miner, chassis and slot ownership are joined with the current canonical controller and every MAC retained for that controller, without an expiry or claim-state exemption for unfinished runs. Bench assignment/removal and duplicate intake use the same query. An expired lease on a controller transferred to another miner cannot authorize a new run there. A separately reviewed replacement controller on the original chassis can run independently of the transferred controller when that chassis and slot have no unfinished workflow. Until a replacement is reviewed, the source retains historical controller and MAC checks even after the transferred controller's lease expires. Once a replacement is reviewed, the removed controller no longer counts as a current resource of its former chassis. Historical links remain evidence. Reacquisition for the same run and unchanged target remains valid for scheduler recovery; retargeting that run ID fails. Completed historical runs do not block ordinary retests.
