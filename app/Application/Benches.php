<?php

namespace App\Application;

use App\Domain\WorkflowFailure;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class Benches
{
    public function createSite(User $actor, string $name, string $timezone): string
    {
        Gate::forUser($actor)->authorize('administrative-configuration');
        $name = trim($name);
        Validator::make(['siteName' => $name, 'timezone' => $timezone], ['siteName' => 'required|string|max:255', 'timezone' => 'required|timezone'])->validate();
        $id = (string) Str::ulid();
        DB::table('sites')->insert(['id' => $id, 'name' => $name, 'timezone' => $timezone, 'source' => 'operator:'.$actor->getKey(), 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    public function createSlot(User $actor, string $siteId, string $name): string
    {
        Gate::forUser($actor)->authorize('administrative-configuration');
        $name = trim($name);

        return DB::transaction(function () use ($actor, $siteId, $name): string {
            $this->lockRegistry();
            Validator::make(['siteId' => $siteId, 'slotName' => $name], ['siteId' => 'required|exists:sites,id', 'slotName' => ['required', 'string', 'max:255', Rule::unique('bench_slots', 'name')->where('site_id', $siteId)]])->validate();
            $id = (string) Str::ulid();
            DB::table('bench_slots')->insert(['id' => $id, 'site_id' => $siteId, 'name' => $name, 'source' => 'operator:'.$actor->getKey(), 'created_at' => now(), 'updated_at' => now()]);

            return $id;
        });
    }

    public function assign(User $actor, string $decisionId, string $slotId, ?string $expectedEvent, string $reason): string
    {
        Gate::forUser($actor)->authorize('operator-facts');

        return DB::transaction(function () use ($actor, $decisionId, $slotId, $expectedEvent, $reason): string {
            $this->lockRegistry();
            $summary = app(DuplicateDetection::class)->inspect($decisionId);
            if ($summary['blocked'] || $summary['miner_id'] === null) {
                throw new WorkflowFailure('unreviewed_target');
            }
            $minerId = $summary['miner_id'];
            $slot = $this->availableSlot($slotId, $minerId, $expectedEvent);
            if ($slot->active_miner_id !== null || DB::table('bench_slots')->where('active_miner_id', $minerId)->exists()) {
                throw new WorkflowFailure('occupied_slot');
            }

            return $this->record($actor, $slotId, $minerId, $decisionId, 'assigned', $reason);
        });
    }

    public function unassign(User $actor, string $slotId, string $minerId, ?string $expectedEvent, string $reason): string
    {
        Gate::forUser($actor)->authorize('operator-facts');

        return DB::transaction(function () use ($actor, $slotId, $minerId, $expectedEvent, $reason): string {
            $this->lockRegistry();
            $slot = $this->availableSlot($slotId, $minerId, $expectedEvent);
            if ($slot->active_miner_id !== $minerId) {
                throw new WorkflowFailure('stale_assignment');
            }
            $link = app(MinerIdentity::class)->currentLinks()->firstWhere('miner_id', $minerId);

            return $this->record($actor, $slotId, $minerId, $link->decision_id ?? null, 'unassigned', $reason);
        });
    }

    private function lockRegistry(): void
    {
        if (DB::table('identity_registry')->where('id', 1)->lockForUpdate()->first() === null) {
            throw new WorkflowFailure('registry_unavailable');
        }
    }

    private function availableSlot(string $slotId, string $minerId, ?string $expectedEvent): \stdClass
    {
        $current = app(MinerIdentity::class)->currentLinks()->firstWhere('miner_id', $minerId);
        $links = DB::table('miner_identity_links');
        if ($current === null) {
            $links->where('miner_id', $minerId);
        } else {
            $links->where('controller_id', $current->controller_id);
        }
        $links = $links->get();
        $macs = $links->map(fn ($link) => json_decode($link->facts, true, flags: JSON_THROW_ON_ERROR)['mac_address'] ?? null)->filter()->unique()->all();
        if (app(WorkflowLeases::class)->incompleteRuns([$minerId], [$slotId])->lockForUpdate()->first() !== null
            || app(WorkflowLeases::class)->liveConflicts([$slotId], array_values($macs))->exists()) {
            throw new WorkflowFailure('active_workflow');
        }
        // Both lease resources share the registry lock with workflow creation and workers.
        $keys = array_merge(['slot:'.$slotId], array_map(fn ($mac) => 'mac:'.$mac, $macs));
        $leases = DB::table('workflow_leases')->whereIn('key', $keys)->orderBy('key')->lockForUpdate()->get();
        if ($leases->contains(fn ($lease) => $lease->claim_id !== null && ($lease->expires_at === null || Carbon::parse($lease->expires_at)->greaterThan(now()))) || DB::table('workflow_lease_claims')->where('state', 'active')->where('expires_at', '>', now())->where(function ($query) use ($slotId, $minerId, $macs): void {
            $query->where('slot_id', $slotId)->orWhere('miner_id', $minerId)->orWhereIn('mac_address', $macs);
        })->exists()) {
            throw new WorkflowFailure('active_lease');
        }
        $slot = DB::table('bench_slots')->where('id', $slotId)->lockForUpdate()->first();
        abort_unless($slot !== null, 404);
        $latest = DB::table('bench_assignment_events')->where('slot_id', $slotId)->orderByDesc('sequence')->value('id');
        if ($latest !== $expectedEvent) {
            throw new WorkflowFailure('stale_assignment');
        }

        return $slot;
    }

    private function record(User $actor, string $slotId, string $minerId, ?string $decisionId, string $action, string $reason): string
    {
        $reason = trim($reason);
        Validator::make(['assignmentReason' => $reason], ['assignmentReason' => 'required|string|max:1000'])->validate();
        $id = (string) Str::ulid();
        DB::table('bench_assignment_events')->insert(['id' => $id, 'slot_id' => $slotId, 'miner_id' => $minerId, 'decision_id' => $decisionId, 'action' => $action, 'reason' => $reason, 'actor_id' => $actor->getKey(), 'recorded_at' => now()]);
        DB::table('bench_slots')->where('id', $slotId)->update(['active_miner_id' => $action === 'assigned' ? $minerId : null, 'updated_at' => now()]);

        return $id;
    }
}
