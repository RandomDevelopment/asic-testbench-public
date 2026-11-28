<?php

namespace App\Application;

use App\Domain\LeaseTarget;
use App\Domain\WorkflowFailure;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

class DuplicateDetection
{
    public static function classify(string $identity, int $matches, int $attempts, bool $active, bool $stale): string
    {
        if (! in_array($identity, ['new', 'matched', 'ambiguous', 'conflicting'], true) || $matches < 0 || $attempts < 0) {
            throw new InvalidArgumentException('invalid_identity');
        }
        if ($stale || $identity === 'conflicting' || ($identity === 'ambiguous' && $matches !== 1)) {
            return 'conflicting_identity';
        }
        if ($identity === 'ambiguous') {
            return 'probable_match';
        }
        if ($active) {
            return 'duplicate_active';
        }
        if ($attempts > 0) {
            return 'same_device_retest';
        }

        return $identity === 'new' ? 'new_equipment' : 'seen_before';
    }

    /** @return array<string, mixed> */
    public function inspect(string $decisionId): array
    {
        $decision = DB::table('identity_decisions')->where('id', $decisionId)->first();
        abort_unless($decision !== null, 404);
        $ids = $decision->miner_id === null ? json_decode($decision->candidates, true, flags: JSON_THROW_ON_ERROR) : [$decision->miner_id];
        $links = app(MinerIdentity::class)->currentLinks()->whereIn('miner_id', $ids);
        $previousLink = DB::table('miner_identity_links')->where('decision_id', $decisionId)->first();
        $current = $decision->miner_id === null ? null : $links->firstWhere('miner_id', $decision->miner_id);
        $latestDecision = DB::table('identity_decisions')->where('candidate_id', $decision->candidate_id)->orderByDesc('sequence')->value('id');
        $stale = $latestDecision !== $decisionId || ($decision->miner_id !== null && ($current === null || $current->decision_id !== $decisionId || $previousLink === null || $previousLink->chassis_id !== $current->chassis_id || $previousLink->controller_id !== $current->controller_id));
        if ($previousLink !== null && $current !== null) {
            $old = json_decode($previousLink->facts, true, flags: JSON_THROW_ON_ERROR);
            $now = json_decode($current->facts, true, flags: JSON_THROW_ON_ERROR);
            foreach (['mac_address', 'serial_number', 'controller_id', 'model'] as $field) {
                $stale = $stale || (isset($old[$field]) && $old[$field] !== ($now[$field] ?? null));
            }
        }
        foreach ($ids as $minerId) {
            $stale = $stale || app(MinerHistory::class)->conflicts($minerId)->where('id', '!=', $decisionId)->isNotEmpty();
        }
        $unusableTarget = false;
        if ($current !== null) {
            $currentFacts = json_decode($current->facts, true, flags: JSON_THROW_ON_ERROR);
            try {
                new LeaseTarget(is_string($currentFacts['mac_address'] ?? null) ? $currentFacts['mac_address'] : '', $decisionId, 60);
            } catch (InvalidArgumentException) {
                $unusableTarget = true;
            }
        }
        $chassis = $links->pluck('chassis_id')->all();
        $macs = $links->map(fn ($link) => json_decode($link->facts, true, flags: JSON_THROW_ON_ERROR)['mac_address'])->filter()->unique()->values()->all();
        $slots = DB::table('bench_slots')->whereIn('active_miner_id', $ids)->pluck('id')->all();
        $runs = DB::table('workflow_runs')->where(function ($query) use ($ids, $chassis): void {
            $query->whereIn('miner_id', $ids)->orWhereIn('chassis_id', $chassis);
        })->orderByDesc('created_at')->orderByDesc('id')->get();
        $active = app(WorkflowLeases::class)->incompleteRuns($ids, $slots)->exists()
            || app(WorkflowLeases::class)->liveConflicts(array_values($slots), array_values($macs))->exists() || DB::table('workflow_lease_claims')->where('state', 'active')->where('expires_at', '>', now())->where(function ($query) use ($ids, $macs, $slots): void {
                $query->whereIn('miner_id', $ids)->orWhereIn('mac_address', $macs)->orWhereIn('slot_id', $slots);
            })->exists();
        $kind = self::classify($decision->outcome, count($ids), $runs->count(), $active, $stale);
        $latest = $decision->miner_id === null ? null : $runs->whereNotNull('result_at')->sortByDesc('result_at')->first();
        $snapshot = $latest === null ? [] : json_decode($latest->target_snapshot, true, flags: JSON_THROW_ON_ERROR);
        $chassisFacts = $current === null ? null : app(ChassisFacts::class)->current($current->chassis_id);

        return ['kind' => $kind, 'blocked' => $unusableTarget || in_array($kind, ['conflicting_identity', 'probable_match', 'duplicate_active'], true), 'miner_id' => $decision->miner_id, 'target' => $current === null ? null : json_decode($current->facts, true, flags: JSON_THROW_ON_ERROR), 'chassis_facts' => $chassisFacts === null ? [] : json_decode($chassisFacts->facts, true, flags: JSON_THROW_ON_ERROR), 'previous_count' => $runs->count(), 'result_count' => $runs->whereNotNull('result_at')->count(), 'latest' => $latest === null ? null : ['id' => $latest->id, 'outcome' => $latest->outcome, 'date' => $latest->result_at ?? $latest->created_at, 'firmware_family' => $snapshot['firmware_family'] ?? null, 'firmware_version' => $snapshot['firmware_version'] ?? null, 'safety_state' => $latest->safety_state]];
    }

    public function start(User $actor, string $decisionId, string $slotId, string $profileVersionId, string $key): string
    {
        Gate::forUser($actor)->authorize('workflow-approval');

        return DB::transaction(function () use ($actor, $decisionId, $slotId, $profileVersionId, $key): string {
            DB::table('identity_registry')->where('id', 1)->lockForUpdate()->first();
            $summary = $this->inspect($decisionId);
            if ($summary['miner_id'] === null) {
                throw new WorkflowFailure('identity_conflict');
            }
            if (DB::table('workflow_runs')->where('idempotency_key', $key)->exists()) {
                return app(Workflows::class)->create($actor, $summary['miner_id'], $slotId, $profileVersionId, $key);
            }
            if ($summary['blocked']) {
                throw new WorkflowFailure($summary['kind']);
            }

            return app(Workflows::class)->create($actor, $summary['miner_id'], $slotId, $profileVersionId, $key);
        });
    }
}
