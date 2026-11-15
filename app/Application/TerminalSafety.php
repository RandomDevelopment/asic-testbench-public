<?php

namespace App\Application;

use App\Domain\HistoryFacts;
use App\Domain\LeaseFailure;
use App\Domain\StoppedEvidence;
use App\Domain\TargetManifest;
use App\Domain\WorkflowFailure;
use App\Domain\WorkflowState;
use App\Infrastructure\MinerAgent\Contract;
use App\Infrastructure\MinerAgent\Failure;
use App\Infrastructure\MinerAgent\ReplayMutations;
use App\Jobs\VerifyTerminalSafety;
use App\Models\User;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Throwable;

class TerminalSafety
{
    public const VERSION = 'terminal-safety-1.0';

    public const MAX_ATTEMPTS = 3;

    public function request(string $workflowId): void
    {
        DB::transaction(function () use ($workflowId): void {
            $this->registry();
            $run = DB::table('workflow_runs')->where('id', $workflowId)->lockForUpdate()->first();
            if ($run === null || $run->schema_version !== WorkflowState::VERSION || $run->outcome === null || $run->completed_at !== null || DB::table('terminal_safety_requests')->where('workflow_id', $workflowId)->exists()) {
                return;
            }
            DB::table('terminal_safety_requests')->insert(['workflow_id' => $workflowId, 'schema_version' => self::VERSION, 'actor_id' => $run->actor_id, 'state' => 'pending', 'due_at' => now(), 'expires_at' => now()->addSeconds(120), 'requested_at' => now(), 'updated_at' => now()]);
            $request = DB::table('terminal_safety_requests')->where('workflow_id', $workflowId)->first();
            $this->event($request, 'pending', 'terminal_outcome', ['outcome' => $run->outcome]);
            DB::afterCommit(fn () => $this->enqueue($workflowId));
        });
    }

    public function reconcile(): void
    {
        foreach (DB::table('workflow_runs')->whereNotNull('outcome')->whereNull('completed_at')->orderBy('id')->cursor() as $run) {
            $this->request($run->id);
        }
        foreach (DB::table('terminal_safety_requests')->whereIn('state', ['pending', 'running'])->orderBy('workflow_id')->cursor() as $request) {
            if ($request->state === 'pending' && Carbon::parse($request->expires_at)->lessThanOrEqualTo(now())) {
                DB::transaction(function () use ($request): void {
                    $this->registry();
                    DB::table('workflow_runs')->where('id', $request->workflow_id)->lockForUpdate()->first();
                    $current = DB::table('terminal_safety_requests')->where('workflow_id', $request->workflow_id)->lockForUpdate()->first();
                    if ($current !== null && $current->state === 'pending' && Carbon::parse($current->expires_at)->lessThanOrEqualTo(now())) {
                        $this->finish($current, 'attention_required', 'timeout', []);
                    }
                });
            } elseif ($request->state === 'running' && Carbon::parse($request->deadline_at)->lessThanOrEqualTo(now())) {
                DB::transaction(function () use ($request): void {
                    $this->registry();
                    $current = DB::table('terminal_safety_requests')->where('workflow_id', $request->workflow_id)->lockForUpdate()->first();
                    if ($current === null || $current->state !== 'running' || Carbon::parse($current->deadline_at)->greaterThan(now())) {
                        return;
                    }
                    $attempt = $current->manifest_id === null ? null : DB::table('target_attempts')->where('manifest_id', $current->manifest_id)->first();
                    if ($attempt !== null && $attempt->state !== 'verified') {
                        if ($attempt->state === 'blocked' && $this->retryKnownNoEffect($current, $attempt->code, ['manifest_id' => $current->manifest_id, 'target_state' => $attempt->state])) {
                            return;
                        }
                        $this->finish($current, 'attention_required', 'interrupted', ['target_state' => $attempt->state]);

                        return;
                    }
                    // Only a claim without a linked plan can release its reserved write attempt.
                    DB::table('terminal_safety_requests')->where('workflow_id', $current->workflow_id)->update(['state' => 'pending', 'attempts' => $current->manifest_id === null ? max(0, $current->attempts - 1) : $current->attempts, 'attempt_token' => null, 'due_at' => now(), 'manifest_id' => $attempt === null ? null : $current->manifest_id, 'updated_at' => now()]);
                    $this->event($current, 'pending', 'worker_recovery', ['read_only' => $attempt !== null]);
                });
            }
            $this->enqueue($request->workflow_id);
        }
    }

    public function run(string $workflowId, ?int $expectedAttempt = null): void
    {
        $request = DB::transaction(function () use ($workflowId, $expectedAttempt): ?\stdClass {
            $this->registry();
            $run = DB::table('workflow_runs')->where('id', $workflowId)->lockForUpdate()->first();
            $request = DB::table('terminal_safety_requests')->where('workflow_id', $workflowId)->lockForUpdate()->first();
            if ($run === null || $run->outcome === null || $run->completed_at !== null || $request === null || $request->schema_version !== self::VERSION || $request->state !== 'pending' || ($expectedAttempt !== null && $request->attempts !== $expectedAttempt) || Carbon::parse($request->due_at)->greaterThan(now())) {
                return null;
            }
            $readOnly = $request->manifest_id !== null && DB::table('target_attempts')->where('manifest_id', $request->manifest_id)->where('state', 'verified')->exists();
            if ((! $readOnly && $request->attempts >= $request->attempt_limit) || Carbon::parse($request->expires_at)->lessThanOrEqualTo(now())) {
                $this->finish($request, 'attention_required', 'timeout', []);

                return null;
            }
            $token = (string) Str::uuid();
            DB::table('terminal_safety_requests')->where('workflow_id', $workflowId)->update(['state' => 'running', 'attempts' => $request->attempts + ($readOnly ? 0 : 1), 'attempt_token' => $token, 'workflow_version' => $run->version, 'deadline_at' => now()->addSeconds(10)->min($request->expires_at), 'updated_at' => now()]);
            $current = DB::table('terminal_safety_requests')->where('workflow_id', $workflowId)->first();
            $this->event($current, 'running', 'attempt_started', ['read_only' => $readOnly, 'deadline_at_ms' => Carbon::parse($current->deadline_at)->getTimestampMs(), 'expires_at_ms' => Carbon::parse($current->expires_at)->getTimestampMs()]);

            return $current;
        });
        if ($request === null) {
            return;
        }
        $evidence = [];
        try {
            $run = DB::table('workflow_runs')->where('id', $workflowId)->first();
            app(WorkflowLeases::class)->renew($run->lease_claim_id, $run->mac_fence, $run->slot_fence, 60);
            if ($run->state !== 'final_pause') {
                app(Workflows::class)->advance($run->id, $run->version, 'final_pause', 'stage_ready', (string) Str::uuid(), [], null, $request->attempt_token);
                $run = DB::table('workflow_runs')->where('id', $workflowId)->first();
            }
            DB::table('terminal_safety_requests')->where('workflow_id', $workflowId)->where('attempt_token', $request->attempt_token)->update(['workflow_version' => $run->version]);
            $request->workflow_version = $run->version;
            $deadline = Carbon::parse($request->deadline_at)->getTimestampMs();
            $cancelled = function () use ($deadline, $workflowId, $request, $run): bool {
                if (now()->getTimestampMs() >= $deadline) {
                    return true;
                }
                $current = DB::table('terminal_safety_requests as request')
                    ->join('workflow_runs as run', 'run.id', '=', 'request.workflow_id')
                    ->where('request.workflow_id', $workflowId)->first(['request.attempt_token', 'run.version']);

                return now()->getTimestampMs() >= $deadline || $current === null || $current->attempt_token !== $request->attempt_token || $current->version !== $run->version;
            };
            $actor = User::query()->findOrFail($request->actor_id);
            if ($request->manifest_id === null) {
                $request->manifest_id = app(ExactTargets::class)->plan($actor, $workflowId, 'pause', [], $request->attempt_token);
                DB::table('terminal_safety_requests')->where('workflow_id', $workflowId)->where('attempt_token', $request->attempt_token)->update(['manifest_id' => $request->manifest_id]);
            }
            $attempt = DB::table('target_attempts')->where('manifest_id', $request->manifest_id)->first();
            $result = $attempt?->state === 'verified' ? ['state' => 'verified', 'code' => null] : app(ExactTargets::class)->execute($request->manifest_id, $cancelled, $deadline);
            $evidence = ['manifest_id' => $request->manifest_id, 'target_state' => $result['state']];
            if ($result['state'] !== 'verified') {
                if ($result['state'] === 'blocked' && $this->retryKnownNoEffect($request, $result['code'], $evidence)) {
                    return;
                }
                $this->finish($request, 'attention_required', $result['code'] ?? 'unknown', $evidence);

                return;
            }
            $manifest = DB::table('target_manifests')->where('id', $request->manifest_id)->first();
            $document = json_decode($manifest->document, true, flags: JSON_THROW_ON_ERROR);
            TargetManifest::validate($document);
            if ($document['action'] !== 'pause' || $document['workflow_id'] !== $workflowId || ! hash_equals(TargetManifest::sign($document, (string) config('app.key')), $manifest->signature)) {
                throw new WorkflowFailure('invalid_manifest');
            }
            $this->guardRead($run, $actor, $document['expected'], $cancelled);
            $notBefore = now()->getTimestampMs();
            $reading = app(ReplayMutations::class)->stopEvidence($workflowId, $cancelled, $deadline);
            $evidence['reading'] = $reading;
            $evidence['not_before_ms'] = $notBefore;
            $evidence['deadline_ms'] = $deadline;
            $decision = StoppedEvidence::assess($reading, $document['expected'], $notBefore, now()->getTimestampMs());
            if ($decision['state'] === 'verified_stopped') {
                $this->assertReadArtifacts($workflowId, $reading, $notBefore, now()->getTimestampMs());
            }
            $this->guardRead($run, $actor, $document['expected'], $cancelled);
            $this->finish($request, $decision['state'], $decision['reason'], $evidence);
        } catch (Throwable $failure) {
            $reason = match (true) {
                $failure instanceof LeaseFailure => 'stale_lease',
                $failure instanceof AuthorizationException => 'unauthorized',
                $failure instanceof WorkflowFailure && in_array($failure->getMessage(), WorkflowFailure::ACTION_CODES, true) => $failure->getMessage(),
                $failure instanceof Failure && in_array($failure->getMessage(), Contract::ERRORS, true) => $failure->getMessage(),
                default => 'internal_error',
            };
            $this->finish($request, 'attention_required', $reason, $evidence);
        }
    }

    public function retry(User $actor, string $workflowId, string $reason): void
    {
        Gate::forUser($actor)->authorize('workflow-approval');
        Gate::forUser($actor)->authorize('replay-mutation');
        Validator::make(['reason' => $reason], ['reason' => 'required|string|max:1000'])->validate();
        DB::transaction(function () use ($actor, $workflowId, $reason): void {
            $this->registry();
            $run = DB::table('workflow_runs')->where('id', $workflowId)->lockForUpdate()->first();
            $request = DB::table('terminal_safety_requests')->where('workflow_id', $workflowId)->lockForUpdate()->first();
            if ($run === null || $run->completed_at !== null || $request === null || $request->state !== 'attention_required') {
                throw new WorkflowFailure('inactive_workflow');
            }
            $attempt = $request->manifest_id === null ? null : DB::table('target_attempts')->where('manifest_id', $request->manifest_id)->first();
            if ($attempt !== null && in_array($attempt->state, ['running', 'unknown'], true)) {
                throw new WorkflowFailure('unresolved_outcome');
            }
            $snapshot = json_decode($run->target_snapshot, true, flags: JSON_THROW_ON_ERROR);
            $lease = app(WorkflowLeases::class)->acquire($actor, $run->miner_id, $run->slot_id, $snapshot['identity']['mac_address'], $workflowId, 60);
            app(WorkflowLeases::class)->renew($lease['id'], $lease['mac_fence'], $lease['slot_fence'], 60);
            DB::table('workflow_runs')->where('id', $workflowId)->update(['lease_claim_id' => $lease['id'], 'mac_fence' => $lease['mac_fence'], 'slot_fence' => $lease['slot_fence']]);
            DB::table('terminal_safety_requests')->where('workflow_id', $workflowId)->update(['actor_id' => $actor->getKey(), 'state' => 'pending', 'attempt_limit' => $request->attempts + self::MAX_ATTEMPTS, 'attempt_token' => null, 'manifest_id' => $attempt?->state === 'verified' ? $request->manifest_id : null, 'due_at' => now(), 'expires_at' => now()->addSeconds(120), 'updated_at' => now()]);
            $request = DB::table('terminal_safety_requests')->where('workflow_id', $workflowId)->first();
            $this->event($request, 'pending', 'operator_retry', ['operator_reason' => $reason, 'read_only' => $attempt?->state === 'verified']);
            DB::afterCommit(fn () => $this->enqueue($workflowId));
        });
    }

    /** @param list<array{ref: string, sha256: string}> $evidence */
    public function hasVerifiedProof(\stdClass $run, string $jobId, array $evidence): bool
    {
        $request = DB::table('terminal_safety_requests')->where('workflow_id', $run->id)->lockForUpdate()->first();
        if ($request === null || $request->schema_version !== self::VERSION || $request->state !== 'running' || $request->attempt_token !== $jobId || $request->workflow_version !== $run->version - ($run->state === 'verifying_stopped' ? 1 : 0) || $request->deadline_at === null || Carbon::parse($request->deadline_at)->lessThanOrEqualTo(now()) || count($evidence) !== 1 || ! str_starts_with($evidence[0]['ref'], 'terminal-safety-events/')) {
            return false;
        }
        $event = DB::table('terminal_safety_events')->where('id', substr($evidence[0]['ref'], strlen('terminal-safety-events/')))->where('workflow_id', $run->id)->where('attempt_token', $jobId)->where('attempt', $request->attempts)->where('actor_id', $request->actor_id)->where('manifest_id', $request->manifest_id)->where('state', 'verified_stopped')->where('reason', 'stop_verified')->first();
        if ($event === null || ! hash_equals($event->content_hash, $evidence[0]['sha256']) || $request->manifest_id === null || ! DB::table('target_attempts')->where('manifest_id', $request->manifest_id)->where('state', 'verified')->exists()) {
            return false;
        }
        try {
            $this->document($event);
        } catch (WorkflowFailure|\JsonException) {
            return false;
        }

        return true;
    }

    private function enqueue(string $workflowId): void
    {
        DB::transaction(function () use ($workflowId): void {
            $request = DB::table('terminal_safety_requests')->where('workflow_id', $workflowId)->lockForUpdate()->first();
            if ($request === null || $request->state !== 'pending') {
                return;
            }
            $queue = Queue::connection();
            if ($queue instanceof DatabaseQueue) {
                if ($queue->getDatabase() !== DB::connection()) {
                    throw new WorkflowFailure('invalid_queue');
                }
                if ($queue->getDatabase()->table((string) config('queue.connections.database.table', 'jobs'))->where('payload->terminal_safety_id', $workflowId)->where('payload->terminal_safety_attempt', $request->attempts)->where(function ($query): void {
                    $query->whereNull('reserved_at')->orWhere('reserved_at', '>', now()->subSeconds(15)->getTimestamp());
                })->exists()) {
                    return;
                }
                Queue::later(Carbon::parse($request->due_at)->ceilSecond(), (new VerifyTerminalSafety($workflowId, $request->attempts))->beforeCommit());
            } else {
                VerifyTerminalSafety::dispatch($workflowId, $request->attempts)->delay(Carbon::parse($request->due_at)->ceilSecond())->afterCommit();
            }
        });
    }

    /** @param array<string, mixed> $expected */
    private function guardRead(\stdClass $run, User $actor, array $expected, Closure $cancelled): void
    {
        Gate::forUser($actor)->authorize('workflow-approval');
        Gate::forUser($actor)->authorize('replay-mutation');
        if ($cancelled()) {
            throw new WorkflowFailure('cancelled', noEffect: true);
        }
        app(WorkflowLeases::class)->run($run->lease_claim_id, $run->mac_fence, $run->slot_fence, function () use ($run, $expected): void {
            $link = app(MinerIdentity::class)->currentLinks()->firstWhere('miner_id', $run->miner_id);
            $snapshot = json_decode($run->target_snapshot, true, flags: JSON_THROW_ON_ERROR);
            $observation = $link === null ? null : DB::table('miner_observations')->where('decision_id', $link->decision_id)->where('schema_version', HistoryFacts::VERSION)->first();
            if ($observation === null || $link->chassis_id !== $run->chassis_id || $link->controller_id !== $snapshot['controller_id'] || app(MinerHistory::class)->conflicts($run->miner_id)->isNotEmpty()) {
                throw new WorkflowFailure('target_mismatch');
            }
            $identity = array_intersect_key($expected, array_flip(['model', 'mac_address', 'serial_number', 'controller_id', 'ip_address']));
            TargetManifest::assertMatches($identity, json_decode($link->facts, true, flags: JSON_THROW_ON_ERROR) + ['ip_address' => $observation->ip_address]);
            // The unchanged intake observation may predate a verified firmware transition.
            if ($observation->id !== ($snapshot['observation_id'] ?? null)) {
                TargetManifest::assertMatches(
                    array_intersect_key($expected, array_flip(['firmware_family', 'firmware_version'])),
                    ['firmware_family' => $observation->firmware_family, 'firmware_version' => $observation->firmware_version],
                );
            }
        });
    }

    /** @param array<string, mixed> $reading */
    private function assertReadArtifacts(string $workflowId, array $reading, int $notBeforeMs, int $nowMs): void
    {
        $times = [];
        foreach (['observation', 'runtime_status', 'stop_metrics'] as $index => $operation) {
            $reference = $reading['read_refs'][$index];
            $artifact = DB::table('target_read_artifacts')->where('id', substr($reference['ref'], strlen('target-read-artifacts/')))->first();
            if ($artifact === null || $artifact->workflow_id !== $workflowId || $artifact->operation !== $operation || ! hash_equals($reference['sha256'], $artifact->content_hash) || ! hash_equals($artifact->content_hash, hash('sha256', $artifact->document))) {
                throw new WorkflowFailure('malformed_result');
            }
            $observedAt = Carbon::parse($artifact->recorded_at)->getTimestampMs();
            if ($observedAt < $notBeforeMs || $observedAt > $nowMs) {
                throw new WorkflowFailure('stale_data');
            }
            $times[] = $observedAt;
            if ($operation !== 'stop_metrics') {
                $expected = $reading[$operation === 'observation' ? 'identity' : 'runtime'];
            } else {
                $raw = json_decode($artifact->document, true, flags: JSON_THROW_ON_ERROR);
                if (! is_array($raw) || ! in_array($raw['basis'] ?? null, ['runtime_model', 'replay_state'], true)) {
                    throw new WorkflowFailure('malformed_result');
                }
                $expected = ['schema_version' => ReplayMutations::STOP_METRICS_VERSION, 'source_class' => 'synthetic', 'observed_at_ms' => $observedAt, 'basis' => $raw['basis'], 'runtime_ref' => $reading['read_refs'][1]] + array_intersect_key($reading, array_flip(['capabilities', 'hashrate_ths', 'power_w', 'fan_rpm']));
            }
            if (! hash_equals($artifact->document, Contract::canonicalJson($expected))) {
                throw new WorkflowFailure('malformed_result');
            }
        }
        if ($reading['source_class'] !== 'synthetic' || $reading['observed_at_ms'] !== min($times)) {
            throw new WorkflowFailure('stale_data');
        }
    }

    /** @param array<string, mixed> $evidence */
    private function finish(\stdClass $request, string $state, string $reason, array $evidence): void
    {
        DB::transaction(function () use ($request, $state, $reason, $evidence): void {
            $this->registry();
            $run = DB::table('workflow_runs')->where('id', $request->workflow_id)->lockForUpdate()->first();
            $current = DB::table('terminal_safety_requests')->where('workflow_id', $request->workflow_id)->lockForUpdate()->first();
            if ($run === null || $run->completed_at !== null || $current === null || $current->state === 'verified_stopped' || $current->attempt_token !== $request->attempt_token) {
                return;
            }
            if ($state === 'verified_stopped' && ($run->version !== $request->workflow_version || Carbon::parse($current->deadline_at)->lessThanOrEqualTo(now()))) {
                throw new WorkflowFailure('stale');
            }
            if ($state === 'verified_stopped') {
                // Keep exact-target and authorization checks locked until the proof commits.
                $this->guardRead($run, User::query()->findOrFail($current->actor_id), $evidence['reading']['identity'], fn () => Carbon::parse($current->deadline_at)->lessThanOrEqualTo(now()));
            }
            $artifact = $this->event($current, $state, $reason, $evidence);
            $job = $request->attempt_token ?? (string) Str::uuid();
            if ($state === 'verified_stopped') {
                app(Workflows::class)->advance($run->id, $run->version, 'verifying_stopped', 'stage_verified', (string) Str::uuid(), [$artifact], null, $job);
                app(Workflows::class)->advance($run->id, $run->version + 1, 'complete', 'stop_verified', (string) Str::uuid(), [$artifact], null, $job, 'verified_stopped');
            } elseif ($run->state !== 'safety_attention') {
                app(Workflows::class)->advance($run->id, $run->version, 'safety_attention', 'safety_unresolved', (string) Str::uuid(), [$artifact], null, $job, 'attention_required');
            }
            DB::table('terminal_safety_requests')->where('workflow_id', $run->id)->update(['state' => $state, 'attempt_token' => null, 'updated_at' => now()]);
        });
    }

    /** @param array<string, mixed> $evidence */
    private function retryKnownNoEffect(\stdClass $request, ?string $reason, array $evidence): bool
    {
        return DB::transaction(function () use ($request, $reason, $evidence): bool {
            $this->registry();
            $current = DB::table('terminal_safety_requests')->where('workflow_id', $request->workflow_id)->lockForUpdate()->first();
            if ($current === null || $current->attempt_token !== $request->attempt_token || $current->state !== 'running' || ! in_array($reason, ['transport_error', 'timeout', 'busy'], true) || $current->attempts >= $current->attempt_limit || Carbon::parse($current->expires_at)->lessThanOrEqualTo(now()->addSeconds(2))) {
                return false;
            }
            $this->event($current, 'pending', $reason, ['no_effect' => true] + $evidence);
            DB::table('terminal_safety_requests')->where('workflow_id', $request->workflow_id)->update(['state' => 'pending', 'attempt_token' => null, 'manifest_id' => null, 'due_at' => now()->addSeconds(2), 'updated_at' => now()]);
            DB::afterCommit(fn () => $this->enqueue($request->workflow_id));

            return true;
        });
    }

    /** @param array<string, mixed> $evidence
     * @return array{ref: string, sha256: string}
     */
    private function event(\stdClass $request, string $state, string $reason, array $evidence): array
    {
        $id = (string) Str::ulid();
        $document = Contract::canonicalJson(['schema_version' => self::VERSION, 'workflow_id' => $request->workflow_id, 'attempt' => $request->attempts, 'attempt_token' => $request->attempt_token, 'actor_id' => $request->actor_id, 'manifest_id' => $request->manifest_id, 'state' => $state, 'reason' => $reason] + $evidence);
        $hash = hash('sha256', $document);
        DB::table('terminal_safety_events')->insert(['id' => $id, 'workflow_id' => $request->workflow_id, 'attempt' => $request->attempts, 'attempt_token' => $request->attempt_token, 'actor_id' => $request->actor_id, 'manifest_id' => $request->manifest_id, 'state' => $state, 'reason' => $reason, 'document' => $document, 'content_hash' => $hash, 'recorded_at' => now()]);

        return ['ref' => 'terminal-safety-events/'.$id, 'sha256' => $hash];
    }

    /** @return array<string, mixed> */
    public function document(\stdClass $event): array
    {
        $document = json_decode($event->document, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($document) || ($document['schema_version'] ?? null) !== self::VERSION || ! hash_equals(hash('sha256', $event->document), $event->content_hash)) {
            throw new WorkflowFailure('malformed_result');
        }
        foreach (['workflow_id', 'attempt', 'attempt_token', 'actor_id', 'manifest_id', 'state', 'reason'] as $field) {
            if (! array_key_exists($field, $document) || $document[$field] !== $event->{$field}) {
                throw new WorkflowFailure('malformed_result');
            }
        }

        return $document;
    }

    private function registry(): void
    {
        if (DB::table('identity_registry')->where('id', 1)->lockForUpdate()->first() === null) {
            throw new WorkflowFailure('registry_unavailable');
        }
    }
}
