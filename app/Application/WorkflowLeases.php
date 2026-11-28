<?php

namespace App\Application;

use App\Domain\LeaseFailure;
use App\Domain\LeaseTarget;
use App\Models\User;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class WorkflowLeases
{
    /** @return array<string, mixed> */
    public function acquire(User $actor, ?string $minerId, string $slotId, string $mac, string $workflowId, int $ttlSeconds): array
    {
        Gate::forUser($actor)->authorize('workflow-approval');
        try {
            $target = new LeaseTarget($mac, $workflowId, $ttlSeconds);

            return DB::transaction(function () use ($actor, $minerId, $slotId, $target): array {
                $this->lockRegistry();
                app(Maintenance::class)->assertAvailable();
                $this->identity($minerId, $slotId, $target->mac, $target->workflowId);
                $run = DB::table('workflow_runs')->where('id', $target->workflowId)->first();
                if ($run !== null && ($run->miner_id !== $minerId || $run->slot_id !== $slotId || (json_decode($run->target_snapshot, true, flags: JSON_THROW_ON_ERROR)['identity']['mac_address'] ?? null) !== $target->mac)) {
                    throw new LeaseFailure('workflow_target_conflict');
                }
                if ($this->incompleteRuns($minerId === null ? [] : [$minerId], [$slotId])->where('id', '!=', $target->workflowId)->exists()
                    || $this->liveConflicts([$slotId], [$target->mac])->where('id', '!=', $target->workflowId)->exists()) {
                    throw new LeaseFailure('active_workflow');
                }
                $previous = DB::table('workflow_lease_claims')->where('workflow_id', $target->workflowId)->where('state', 'active')->first();
                if ($previous !== null) {
                    if (Carbon::parse($previous->expires_at)->lessThanOrEqualTo(now())) {
                        $this->expire($previous, 'expired');
                    } elseif ($previous->miner_id === $minerId && $previous->slot_id === $slotId && $previous->mac_address === $target->mac) {
                        $this->guard($previous->id, $previous->mac_fence, $previous->slot_fence);

                        return (array) $previous;
                    } else {
                        throw new LeaseFailure('workflow_target_conflict');
                    }
                }
                $keys = ['mac:'.$target->mac, 'slot:'.$slotId];
                foreach ($keys as $key) {
                    DB::table('workflow_leases')->insertOrIgnore(['key' => $key, 'fencing_token' => 0]);
                }
                foreach (DB::table('workflow_leases')->whereIn('key', $keys)->orderBy('key')->lockForUpdate()->get() as $lease) {
                    if ($lease->claim_id !== null) {
                        $claim = DB::table('workflow_lease_claims')->where('id', $lease->claim_id)->first();
                        if ($claim === null || Carbon::parse($claim->expires_at)->greaterThan(now())) {
                            throw new LeaseFailure('busy');
                        }
                        $this->expire($claim, 'expired');
                    }
                }
                $macCounter = (int) DB::table('workflow_leases')->where('key', $keys[0])->value('fencing_token');
                $slotCounter = (int) DB::table('workflow_leases')->where('key', $keys[1])->value('fencing_token');
                if ($macCounter >= PHP_INT_MAX || $slotCounter >= PHP_INT_MAX) {
                    throw new LeaseFailure('counter_exhausted');
                }
                $macFence = $macCounter + 1;
                $slotFence = $slotCounter + 1;
                $id = (string) Str::ulid();
                $timestamp = now();
                $expires = $timestamp->copy()->addSeconds($target->ttlSeconds)->format('Y-m-d H:i:s.v');
                DB::table('workflow_lease_claims')->insert(['id' => $id, 'workflow_id' => $target->workflowId, 'miner_id' => $minerId, 'slot_id' => $slotId, 'mac_address' => $target->mac, 'mac_fence' => $macFence, 'slot_fence' => $slotFence, 'state' => 'active', 'actor_id' => $actor->getKey(), 'acquired_at' => $timestamp->format('Y-m-d H:i:s.v'), 'renewed_at' => $timestamp->format('Y-m-d H:i:s.v'), 'expires_at' => $expires]);
                foreach ([$keys[0] => $macFence, $keys[1] => $slotFence] as $key => $fence) {
                    DB::table('workflow_leases')->where('key', $key)->update(['claim_id' => $id, 'fencing_token' => $fence, 'expires_at' => $expires]);
                }
                $claim = DB::table('workflow_lease_claims')->where('id', $id)->first();
                if ($claim === null) {
                    throw new LeaseFailure('registry_unavailable');
                }
                $this->event($claim, 'acquired', $actor->getKey());

                return (array) $claim;
            });
        } catch (LeaseFailure|InvalidArgumentException $failure) {
            if (preg_match('/^[0-7][0-9A-HJKMNP-TV-Z]{25}$/D', $workflowId)) {
                DB::table('workflow_lease_events')->insert(['id' => (string) Str::ulid(), 'workflow_id' => $workflowId, 'action' => 'rejected', 'reason' => $failure instanceof LeaseFailure ? $failure->getMessage() : 'invalid_target', 'actor_id' => $actor->getKey(), 'recorded_at' => now()]);
            }
            throw $failure;
        }
    }

    /** @param list<string> $minerIds
     * @param  list<string>  $slotIds
     */
    public function incompleteRuns(array $minerIds, array $slotIds): Builder
    {
        $links = app(MinerIdentity::class)->currentLinks()->whereIn('miner_id', $minerIds);
        $unreviewed = array_diff($minerIds, $links->pluck('miner_id')->all());
        if ($unreviewed !== []) {
            $links = $links->concat(DB::table('miner_identity_links')->whereIn('miner_id', $unreviewed)->get());
        }
        $macs = DB::table('miner_identity_links')->whereIn('controller_id', $links->pluck('controller_id')->all())
            ->pluck('facts')->map(fn ($facts) => json_decode($facts, true, flags: JSON_THROW_ON_ERROR)['mac_address'] ?? null)->filter()->unique()->all();

        return DB::table('workflow_runs')->whereNull('completed_at')->where(function ($query) use ($minerIds, $slotIds, $links, $macs): void {
            $query->whereIn('miner_id', $minerIds)->orWhereIn('slot_id', $slotIds)
                ->orWhereIn('chassis_id', $links->pluck('chassis_id')->all())
                ->orWhereIn('target_snapshot->controller_id', $links->pluck('controller_id')->all())
                ->orWhereIn('id', DB::table('workflow_lease_claims')->select('workflow_id')->whereIn('mac_address', $macs));
        });
    }

    /** @param list<string> $slotIds
     * @param  list<string>  $macs
     */
    public function liveConflicts(array $slotIds, array $macs): Builder
    {
        return DB::table('observation_runs')->whereIn('state', ['active', 'safety_attention'])->whereNotNull('bench_slot_id')
            ->where(fn ($query) => $query->whereIn('bench_slot_id', $slotIds)->orWhereIn('mac', $macs));
    }

    public function run(string $claimId, int $macFence, int $slotFence, Closure $stage, bool $allowPostStageLoss = false): mixed
    {
        $postStageFailure = null;
        $result = DB::transaction(function () use ($claimId, $macFence, $slotFence, $stage, $allowPostStageLoss, &$postStageFailure): mixed {
            $this->lockRegistry();
            $this->guard($claimId, $macFence, $slotFence);

            $result = $stage();
            try {
                $this->guard($claimId, $macFence, $slotFence);
            } catch (LeaseFailure $failure) {
                if (! $allowPostStageLoss) {
                    throw $failure;
                }
                $postStageFailure = $failure;
            }

            return $result;
        });
        if ($postStageFailure !== null) {
            throw $postStageFailure;
        }

        return $result;
    }

    public function renew(string $claimId, int $macFence, int $slotFence, int $ttlSeconds): void
    {
        DB::transaction(function () use ($claimId, $macFence, $slotFence, $ttlSeconds): void {
            $this->lockRegistry();
            $claim = $this->guard($claimId, $macFence, $slotFence);
            $target = new LeaseTarget($claim->mac_address, $claim->workflow_id, $ttlSeconds);
            $timestamp = now();
            $expires = $timestamp->copy()->addSeconds($target->ttlSeconds)->format('Y-m-d H:i:s.v');
            DB::table('workflow_leases')->where('claim_id', $claimId)->update(['expires_at' => $expires]);
            DB::table('workflow_lease_claims')->where('id', $claimId)->update(['renewed_at' => $timestamp->format('Y-m-d H:i:s.v'), 'expires_at' => $expires]);
            $this->event($claim, 'renewed');
        });
    }

    public function release(string $claimId, int $macFence, int $slotFence): void
    {
        DB::transaction(function () use ($claimId, $macFence, $slotFence): void {
            $this->lockRegistry();
            $claim = DB::table('workflow_lease_claims')->where('id', $claimId)->first();
            if ($claim !== null && $claim->state === 'released') {
                return;
            }
            $claim = $this->guard($claimId, $macFence, $slotFence);
            DB::table('workflow_leases')->where('claim_id', $claimId)->update(['claim_id' => null, 'expires_at' => null]);
            DB::table('workflow_lease_claims')->where('id', $claimId)->update(['state' => 'released']);
            $this->event($claim, 'released');
        });
    }

    public function recover(User $actor, string $claimId, string $reason): void
    {
        Gate::forUser($actor)->authorize('administrative-configuration');
        if (trim($reason) === '' || mb_strlen($reason) > 1000) {
            throw ValidationException::withMessages(['leaseReason' => 'Record why this expired lease needs recovery.']);
        }
        DB::transaction(function () use ($actor, $claimId, $reason): void {
            $this->lockRegistry();
            $claim = DB::table('workflow_lease_claims')->where('id', $claimId)->lockForUpdate()->first();
            if ($claim === null || $claim->state !== 'active' || Carbon::parse($claim->expires_at)->greaterThan(now())) {
                throw new LeaseFailure('not_expired');
            }
            if ($claim->miner_id === null && $this->liveConflicts([$claim->slot_id], [$claim->mac_address])->where('id', $claim->workflow_id)->exists()) {
                throw new LeaseFailure('active_workflow');
            }
            $this->expire($claim, 'recovered', $actor->getKey(), trim($reason));
        });
    }

    private function guard(string $claimId, int $macFence, int $slotFence): \stdClass
    {
        $claim = DB::table('workflow_lease_claims')->where('id', $claimId)->lockForUpdate()->first();
        if ($claim === null || $claim->state !== 'active' || $claim->mac_fence !== $macFence || $claim->slot_fence !== $slotFence || Carbon::parse($claim->expires_at)->lessThanOrEqualTo(now())) {
            throw new LeaseFailure('stale');
        }
        $expected = ['mac:'.$claim->mac_address => $macFence, 'slot:'.$claim->slot_id => $slotFence];
        $leases = DB::table('workflow_leases')->whereIn('key', array_keys($expected))->orderBy('key')->lockForUpdate()->get();
        if ($leases->count() !== 2) {
            throw new LeaseFailure('stale');
        }
        foreach ($leases as $lease) {
            if ($lease->claim_id !== $claimId || $lease->fencing_token !== $expected[$lease->key] || $lease->expires_at !== $claim->expires_at) {
                throw new LeaseFailure('stale');
            }
        }
        $this->identity($claim->miner_id, $claim->slot_id, $claim->mac_address, $claim->workflow_id);

        return $claim;
    }

    private function identity(?string $minerId, string $slotId, string $mac, string $runId): void
    {
        $slot = DB::table('bench_slots')->where('id', $slotId)->lockForUpdate()->first();
        if ($minerId === null) {
            $run = DB::table('observation_runs')->where('id', $runId)->first();
            if ($run === null || $run->bench_slot_id !== $slotId || $run->mac !== $mac ||
                ! in_array($run->state, ['active', 'safety_attention'], true) || $slot === null) {
                throw new LeaseFailure('identity_conflict');
            }
            app(BenchTests::class)->verifyRegistry($run, $slot);

            return;
        }
        if ($slot === null || $slot->active_miner_id !== $minerId) {
            throw new LeaseFailure('slot_mismatch');
        }
        $link = app(MinerIdentity::class)->currentLinks()->firstWhere('miner_id', $minerId);
        $facts = $link === null ? [] : json_decode($link->facts, true, flags: JSON_THROW_ON_ERROR);
        if (($facts['mac_address'] ?? null) !== $mac || app(MinerHistory::class)->conflicts($minerId)->isNotEmpty()) {
            throw new LeaseFailure('identity_conflict');
        }
    }

    private function lockRegistry(): void
    {
        if (DB::table('identity_registry')->where('id', 1)->lockForUpdate()->first() === null) {
            throw new LeaseFailure('registry_unavailable');
        }
    }

    private function expire(\stdClass $claim, string $state, ?int $actorId = null, ?string $reason = null): void
    {
        if ($claim->state !== 'active') {
            return;
        }
        DB::table('workflow_leases')->where('claim_id', $claim->id)->update(['claim_id' => null, 'expires_at' => null]);
        DB::table('workflow_lease_claims')->where('id', $claim->id)->update(['state' => $state]);
        $this->event($claim, $state, $actorId, $reason);
    }

    private function event(\stdClass $claim, string $action, ?int $actorId = null, ?string $reason = null): void
    {
        DB::table('workflow_lease_events')->insert(['id' => (string) Str::ulid(), 'workflow_id' => $claim->workflow_id, 'claim_id' => $claim->id, 'actor_id' => $actorId, 'action' => $action, 'reason' => $reason, 'recorded_at' => now()]);
    }
}
