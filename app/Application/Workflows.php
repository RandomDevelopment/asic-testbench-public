<?php

namespace App\Application;

use App\Domain\HistoryFacts;
use App\Domain\LeaseFailure;
use App\Domain\TestTiming;
use App\Domain\WorkflowFailure;
use App\Domain\WorkflowState;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use InvalidArgumentException;

class Workflows
{
    public function create(User $actor, string $minerId, string $slotId, string $profileVersionId, string $idempotencyKey): string
    {
        Gate::forUser($actor)->authorize('workflow-approval');
        Validator::make(['key' => $idempotencyKey], ['key' => 'required|uuid'])->validate();
        $configuration = app(Profiles::class)->configuration($profileVersionId);

        return DB::transaction(function () use ($actor, $minerId, $slotId, $profileVersionId, $idempotencyKey, $configuration): string {
            DB::table('identity_registry')->where('id', 1)->lockForUpdate()->first();
            $previous = DB::table('workflow_runs')->where('idempotency_key', $idempotencyKey)->first();
            if ($previous !== null) {
                if ($previous->actor_id !== $actor->getKey() || $previous->miner_id !== $minerId || $previous->slot_id !== $slotId || $previous->profile_version_id !== $profileVersionId) {
                    throw new WorkflowFailure('idempotency_conflict');
                }

                return $previous->id;
            }
            app(Maintenance::class)->assertAvailable();
            if (($configuration['test_policy']['version'] ?? null) !== TestTiming::VERSION) {
                throw new WorkflowFailure('unsupported', noEffect: true);
            }
            if (DB::table('workflow_runs')->whereNull('completed_at')->where(function ($query) use ($minerId, $slotId): void {
                $query->where('miner_id', $minerId)->orWhere('slot_id', $slotId);
            })->exists()) {
                throw new WorkflowFailure('active_workflow');
            }
            $link = app(MinerIdentity::class)->currentLinks()->firstWhere('miner_id', $minerId);
            $slot = DB::table('bench_slots')->where('id', $slotId)->first();
            if ($link === null || $slot === null || $slot->active_miner_id !== $minerId) {
                throw new WorkflowFailure('unreviewed_target');
            }
            $facts = json_decode($link->facts, true, flags: JSON_THROW_ON_ERROR);
            if (! is_string($facts['mac_address'] ?? null)) {
                throw new WorkflowFailure('unreviewed_target');
            }
            $id = (string) Str::ulid();
            $claim = app(WorkflowLeases::class)->acquire($actor, $minerId, $slotId, $facts['mac_address'], $id, 60);
            $observation = DB::table('miner_observations')->where('decision_id', $link->decision_id)->where('schema_version', HistoryFacts::VERSION)->first();
            if ($observation === null) {
                throw new WorkflowFailure('unreviewed_target');
            }
            $snapshot = ['identity' => $facts, 'decision_id' => $link->decision_id, 'assignment_event_id' => DB::table('bench_assignment_events')->where('slot_id', $slotId)->orderByDesc('sequence')->value('id'), 'controller_id' => $link->controller_id, 'site_id' => $slot->site_id, 'observation_id' => $observation->id, 'ip_address' => $observation->ip_address, 'firmware_family' => $observation->firmware_family, 'firmware_version' => $observation->firmware_version];
            DB::table('workflow_runs')->insert(['id' => $id, 'miner_id' => $minerId, 'chassis_id' => $link->chassis_id, 'slot_id' => $slotId, 'profile_version_id' => $profileVersionId, 'actor_id' => $actor->getKey(), 'idempotency_key' => $idempotencyKey, 'schema_version' => WorkflowState::VERSION, 'target_snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR), 'lease_claim_id' => $claim['id'], 'mac_fence' => $claim['mac_fence'], 'slot_fence' => $claim['slot_fence'], 'state' => 'draft', 'created_at' => now(), 'updated_at' => now()]);
            $run = DB::table('workflow_runs')->where('id', $id)->first();
            if ($run === null) {
                throw new WorkflowFailure('unavailable');
            }
            $this->event($run, $idempotencyKey, hash('sha256', $idempotencyKey), true, 'draft', 'created', [], $actor->getKey(), null);

            return $id;
        });
    }

    public function abort(User $actor, string $id, int $expectedVersion, string $key): void
    {
        Gate::forUser($actor)->authorize('workflow-approval');
        $this->transition($id, $expectedVersion, 'finalizing', 'operator_abort', $key, [], 'ABORTED', $actor->getKey(), null, null);
    }

    /** Trusted application jobs call this method; no browser action exposes stage advancement.
     * @param  list<array{ref: string, sha256: string}>  $evidence
     */
    public function advance(string $id, int $expectedVersion, string $to, string $reason, string $key, array $evidence, ?string $outcome, string $jobId, ?string $safetyState = null): void
    {
        Validator::make(['job' => $jobId], ['job' => 'required|uuid'])->validate();
        $this->transition($id, $expectedVersion, $to, $reason, $key, $evidence, $outcome, null, $jobId, $safetyState);
    }

    /** @param list<array{ref: string, sha256: string}> $evidence */
    private function transition(string $id, int $expectedVersion, string $to, string $reason, string $key, array $evidence, ?string $outcome, ?int $actorId, ?string $jobId, ?string $safetyState): void
    {
        Validator::make(['key' => $key, 'reason' => $reason, 'evidence' => $evidence], ['key' => 'required|uuid', 'reason' => 'required|in:stage_ready,stage_verified,terminal_fault,identity_conflict,timeout,internal_error,operator_abort,continuity_lost,stop_verified,safety_unresolved', 'evidence' => 'array|list|max:20', 'evidence.*' => 'array:ref,sha256', 'evidence.*.ref' => 'required|string|regex:/^[a-zA-Z0-9._\/-]{1,160}\z/', 'evidence.*.sha256' => 'required|string|regex:/^[a-f0-9]{64}\z/'])->validate();
        $requestHash = hash('sha256', json_encode([$expectedVersion, $to, $reason, $evidence, $outcome, $actorId, $safetyState], JSON_THROW_ON_ERROR));
        $failure = DB::transaction(function () use ($id, $expectedVersion, $to, $reason, $key, $evidence, $outcome, $actorId, $jobId, $safetyState, $requestHash): ?string {
            // Match the identity-before-workflow lock order used by paired leases.
            DB::table('identity_registry')->where('id', 1)->lockForUpdate()->first();
            $run = DB::table('workflow_runs')->where('id', $id)->lockForUpdate()->first();
            abort_unless($run !== null, 404);
            $previous = DB::table('workflow_events')->where('workflow_id', $id)->where('idempotency_key', $key)->orderBy('sequence')->first();
            if ($previous !== null && hash_equals($previous->request_hash, $requestHash)) {
                return $previous->accepted ? null : $previous->reason;
            }
            $rejection = $previous !== null ? 'idempotency_conflict' : ($run->version !== $expectedVersion ? 'stale_version' : null);
            $safety = $safetyState ?? $run->safety_state;
            try {
                WorkflowState::assertTransition($run->state, $to, $outcome ?? $run->outcome, $safety);
                if (($outcome === 'ABORTED' && ($actorId === null || $reason !== 'operator_abort')) || ($to === 'safety_attention' && $reason === 'stop_verified') || $run->schema_version !== WorkflowState::VERSION || ($outcome !== null && $to !== 'finalizing') || ($run->outcome !== null && $outcome !== null && $outcome !== $run->outcome) || ($safety !== $run->safety_state && ! in_array($to, ['complete', 'safety_attention'], true)) || ($safety === 'verified_stopped' && ($reason !== 'stop_verified' || $evidence === [])) || ($to === 'finalizing' && $outcome !== 'ABORTED' && $evidence === [])) {
                    throw new InvalidArgumentException('invalid_transition');
                }
                if (in_array($to, ['verifying_stopped', 'complete'], true) && ($jobId === null || ! app(TerminalSafety::class)->hasVerifiedProof($run, $jobId, $evidence))) {
                    throw new InvalidArgumentException('invalid_transition');
                }
            } catch (InvalidArgumentException) {
                $rejection ??= 'invalid_transition';
            }
            if ($rejection === null) {
                try {
                    DB::transaction(function () use ($run, $to, $outcome, $safety): void {
                        $update = function () use ($run, $to, $outcome, $safety): void {
                            DB::table('workflow_runs')->where('id', $run->id)->update(['state' => $to, 'version' => $run->version + 1, 'outcome' => $outcome ?? $run->outcome, 'safety_state' => $to === 'safety_attention' ? 'attention_required' : $safety, 'result_at' => $run->result_at ?? ($to === 'finalizing' ? now() : null), 'completed_at' => $to === 'complete' ? now() : null, 'updated_at' => now()]);
                        };
                        if ($to === 'safety_attention') {
                            // Recording an unresolved stop must survive loss of target ownership.
                            $update();
                        } else {
                            app(WorkflowLeases::class)->run($run->lease_claim_id, $run->mac_fence, $run->slot_fence, $update);
                        }
                        if ($to === 'complete') {
                            app(WorkflowLeases::class)->release($run->lease_claim_id, $run->mac_fence, $run->slot_fence);
                        }
                        if ($to === 'finalizing') {
                            DB::afterCommit(fn () => app(TerminalSafety::class)->request($run->id));
                        }
                    });
                } catch (LeaseFailure) {
                    $rejection = 'stale_lease';
                }
            }
            $this->event($run, $key, $requestHash, $rejection === null, array_key_exists($to, WorkflowState::TRANSITIONS) ? $to : 'invalid', $rejection ?? $reason, $evidence, $actorId, $jobId);

            return $rejection;
        });
        if ($failure !== null) {
            throw new WorkflowFailure($failure);
        }
    }

    /** @param list<array{ref: string, sha256: string}> $evidence */
    private function event(\stdClass $run, string $key, string $requestHash, bool $accepted, string $to, string $reason, array $evidence, ?int $actorId, ?string $jobId): void
    {
        DB::table('workflow_events')->insert(['id' => (string) Str::ulid(), 'workflow_id' => $run->id, 'idempotency_key' => $key, 'request_hash' => $requestHash, 'accepted' => $accepted, 'from_state' => $run->state, 'to_state' => $to, 'version' => $run->version + ($accepted && $reason !== 'created' ? 1 : 0), 'reason' => $reason, 'actor_id' => $actorId, 'job_id' => $jobId, 'evidence' => json_encode($evidence, JSON_THROW_ON_ERROR), 'recorded_at' => now()]);
    }
}
