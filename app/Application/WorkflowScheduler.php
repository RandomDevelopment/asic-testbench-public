<?php

namespace App\Application;

use App\Domain\ComponentEvidence;
use App\Domain\LeaseFailure;
use App\Domain\TelemetrySample;
use App\Domain\WorkflowAction;
use App\Domain\WorkflowFailure;
use App\Domain\WorkflowState;
use App\Jobs\ExecuteWorkflowAction;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Throwable;

class WorkflowScheduler
{
    /** @param array<string, mixed> $input */
    public function schedule(string $runId, string $operation, array $input, string $key, Carbon $dueAt): string
    {
        $request = new WorkflowAction($operation, $input);
        Validator::make(['key' => $key], ['key' => ['required', 'string', 'regex:/^(?:[a-f0-9]{64}|[a-f0-9-]{36})\z/']])->validate();

        return DB::transaction(function () use ($runId, $request, $key, $dueAt): string {
            $this->registry();
            $run = DB::table('workflow_runs')->where('id', $runId)->lockForUpdate()->first();
            abort_unless($run !== null, 404);
            $previous = DB::table('workflow_actions')->where('workflow_id', $runId)->where('idempotency_key', $key)->first();
            $hash = hash('sha256', json_encode([$previous->workflow_version ?? $run->version, $request->operation, $request->input, $dueAt->format('Y-m-d H:i:s.v')], JSON_THROW_ON_ERROR));
            if ($previous !== null) {
                if (! hash_equals($previous->request_hash, $hash)) {
                    throw new WorkflowFailure('idempotency_conflict');
                }
                DB::afterCommit(fn () => $this->enqueue($previous->id));

                return $previous->id;
            }
            if ($run->completed_at !== null || $run->schema_version !== WorkflowState::VERSION) {
                throw new WorkflowFailure('inactive_workflow');
            }
            if ($request->mutation && DB::table('workflow_actions')->where('workflow_id', $runId)->where('state', 'unknown')->where('operation', $request->operation === 'print_submit' ? '=' : '!=', 'print_submit')->exists()) {
                throw new WorkflowFailure('unknown_outcome');
            }
            $id = (string) Str::ulid();
            DB::table('workflow_actions')->insert(['id' => $id, 'workflow_id' => $runId, 'workflow_version' => $run->version, 'operation' => $request->operation, 'input' => json_encode($request->input, JSON_THROW_ON_ERROR), 'request_hash' => $hash, 'idempotency_key' => $key, 'transition_key' => (string) Str::uuid(), 'mutation' => $request->mutation, 'state' => 'pending', 'due_at' => $dueAt->format('Y-m-d H:i:s.v'), 'expires_at' => $dueAt->copy()->addSeconds(WorkflowAction::WINDOW_SECONDS)->format('Y-m-d H:i:s.v'), 'created_at' => now()]);
            DB::afterCommit(fn () => $this->enqueue($id));

            return $id;
        });
    }

    public function enqueue(string $actionId): void
    {
        DB::transaction(function () use ($actionId): void {
            $action = DB::table('workflow_actions')->where('id', $actionId)->lockForUpdate()->first();
            if ($action === null || $action->state !== 'pending') {
                return;
            }
            if (Carbon::parse($action->expires_at)->lessThanOrEqualTo(now()) || $action->attempts >= 3) {
                DB::afterCommit(fn () => $this->run($actionId, $action->attempts));

                return;
            }
            $queue = Queue::connection();
            if ($queue instanceof DatabaseQueue) {
                if ($queue->getDatabase() !== DB::connection()) {
                    throw new WorkflowFailure('invalid_queue');
                }
                if (! $queue->getDatabase()->table((string) config('queue.connections.database.table', 'jobs'))->where('payload->workflow_action_id', $actionId)->where('payload->workflow_action_attempt', $action->attempts)->where(function ($query): void {
                    $query->whereNull('reserved_at')->orWhere('reserved_at', '>', now()->subSeconds(15)->getTimestamp());
                })->exists()) {
                    Queue::later(Carbon::parse($action->due_at)->ceilSecond(), (new ExecuteWorkflowAction($actionId, $action->attempts))->beforeCommit());
                }
            } else {
                ExecuteWorkflowAction::dispatch($actionId, $action->attempts)->delay(Carbon::parse($action->due_at)->ceilSecond())->afterCommit();
            }
        });
    }

    public function reconcile(): void
    {
        app(TerminalSafety::class)->reconcile();
        foreach (DB::table('workflow_actions')->whereIn('state', ['pending', 'running'])->orderBy('id')->cursor() as $action) {
            DB::transaction(function () use ($action): void {
                $this->registry();
                $current = DB::table('workflow_actions')->where('id', $action->id)->lockForUpdate()->first();
                if ($current !== null) {
                    $this->recoverAttempt($current);
                }
            });
            $this->enqueue($action->id);
        }
        foreach (DB::table('workflow_runs')->whereNull('outcome')->where('state', 'evaluation')->orderBy('id')->cursor() as $evaluationRun) {
            app(Evaluations::class)->schedule($evaluationRun->id);
        }
        foreach (DB::table('workflow_runs')->whereNull('outcome')->whereIn('state', ['resuming', 'stabilizing', 'testing'])->orderBy('id')->cursor() as $timedRun) {
            try {
                app(TimedTests::class)->scheduleProgress($timedRun->id);
                app(Telemetry::class)->scheduleNext($timedRun->id);
            } catch (LeaseFailure $failure) {
                report($failure);
            }
        }
        foreach (DB::table('workflow_actions')->join('workflow_runs', 'workflow_runs.id', '=', 'workflow_actions.workflow_id')->where('workflow_actions.state', 'failed')->whereIn('workflow_actions.operation', ['sample', 'evaluate'])->whereNull('workflow_runs.outcome')->whereIn('workflow_runs.state', ['resuming', 'stabilizing', 'testing', 'evaluation'])->whereColumn('workflow_actions.workflow_version', 'workflow_runs.version')->select('workflow_actions.*')->orderBy('workflow_actions.id')->cursor() as $failed) {
            DB::transaction(function () use ($failed): void {
                $this->registry();
                $current = DB::table('workflow_actions')->where('id', $failed->id)->lockForUpdate()->first();
                if ($current === null || $current->state !== 'failed') {
                    return;
                }
                $code = DB::table('workflow_action_rejections')->where('action_id', $current->id)->where('attempt', $current->attempts)->value('code')
                    ?? (DB::table('workflow_action_expirations')->where('action_id', $current->id)->exists() ? 'timeout' : DB::table('workflow_action_results')->where('action_id', $current->id)->orderByDesc('attempt')->value('code'));
                $this->blockFailedStage($current, is_string($code) ? $code : 'internal_error');
            });
        }
        foreach (DB::table('workflow_runs')->whereNull('completed_at')->whereNull('outcome')->whereIn('state', ['draft', 'identity_review'])->orderBy('id')->cursor() as $run) {
            DB::transaction(function () use ($run): void {
                $this->registry();
                $current = DB::table('workflow_runs')->where('id', $run->id)->lockForUpdate()->first();
                if ($current === null || $current->completed_at !== null || $current->outcome !== null || ! in_array($current->state, ['draft', 'identity_review'], true)) {
                    return;
                }
                $operation = $current->state === 'draft' ? 'intake' : 'review_identity';
                $key = hash('sha256', $current->id.':'.$current->version.':'.$operation);
                if (! DB::table('workflow_actions')->where('workflow_id', $current->id)->where('idempotency_key', $key)->exists()) {
                    $this->schedule($current->id, $operation, [], $key, Carbon::now());
                } else {
                    $action = DB::table('workflow_actions')->where('workflow_id', $current->id)->where('idempotency_key', $key)->first();
                    if ($action !== null && $action->state === 'failed') {
                        $code = DB::table('workflow_action_rejections')->where('action_id', $action->id)->where('attempt', $action->attempts)->value('code')
                            ?? (DB::table('workflow_action_expirations')->where('action_id', $action->id)->exists() ? 'timeout' : DB::table('workflow_action_results')->where('action_id', $action->id)->orderByDesc('attempt')->value('code'));
                        $this->blockFailedStage($action, is_string($code) ? $code : 'internal_error');
                    }
                }
            });
        }
    }

    public function cancel(User $actor, string $actionId): void
    {
        Gate::forUser($actor)->authorize('workflow-approval');
        DB::transaction(function () use ($actionId, $actor): void {
            $this->registry();
            $action = DB::table('workflow_actions')->where('id', $actionId)->lockForUpdate()->first();
            abort_unless($action !== null, 404);
            if (in_array($action->state, ['pending', 'running'], true) && $this->recoverEvaluation($action)) {
                return;
            }
            if ($action->state === 'running' && in_array($action->operation, ['sample', 'read'], true)) {
                $timing = DB::table('test_timing_events')->where('workflow_id', $action->workflow_id)->where('workflow_version', $action->workflow_version)->where('idempotency_key', hash('sha256', $action->id))->first();
                if ($timing !== null) {
                    $document = app(TimedTests::class)->document($timing);
                    $source = $document['input']['source'] ?? null;
                    if (($document['input']['kind'] ?? null) === 'watchdog' && ($document['input']['action_id'] ?? null) === $action->id && $source === null && $action->operation === 'read') {
                        $sample = null;
                    } else {
                        $source = $document['input']['source'] ?? null;
                        if (! is_array($source) || ! str_starts_with($source['ref'] ?? '', 'telemetry-samples/')) {
                            throw new WorkflowFailure('malformed_result');
                        }
                        $sample = DB::table('telemetry_samples')->where('id', substr($source['ref'], strlen('telemetry-samples/')))->where('action_id', $action->id)->where('workflow_id', $action->workflow_id)->first();
                        if ($sample === null || $sample->content_hash !== ($source['sha256'] ?? null)) {
                            throw new WorkflowFailure('malformed_result');
                        }
                    }
                    if ($sample !== null) {
                        app(Telemetry::class)->document($sample);
                    }
                    $evidence = $sample === null ? [] : ['sample_id' => $sample->id, 'sample_sha256' => $sample->content_hash, 'component_id' => app(Components::class)->recorded($sample->id, $source), 'component_sha256' => $source['component']['sha256']];
                    $this->record($action, 'success', ['timing_id' => $timing->id, 'timing_sha256' => $timing->content_hash, 'committed_before_cancellation' => true, 'actor_id' => $actor->getKey()] + $evidence);
                    DB::table('workflow_actions')->where('id', $actionId)->update(['state' => 'completed', 'attempt_token' => null]);
                    DB::afterCommit(function () use ($action): void {
                        app(TimedTests::class)->scheduleProgress($action->workflow_id);
                        app(Telemetry::class)->scheduleNext($action->workflow_id);
                    });

                    return;
                }
            }
            if (in_array($action->state, ['pending', 'running'], true)) {
                $request = DB::table('workflow_action_cancellations')->where('action_id', $actionId)->first();
                if ($request === null) {
                    DB::table('workflow_action_cancellations')->insert(['id' => (string) Str::ulid(), 'action_id' => $actionId, 'actor_id' => $actor->getKey(), 'attempt' => $action->attempts, 'attempt_token' => $action->attempt_token, 'recorded_at' => now()]);
                }
                $attempt = $action->state === 'running' ? $this->targetResult($action) : null;
                if ($attempt?->state === 'running') {
                    return;
                }
                $state = $attempt?->state === 'verified' ? 'completed' : ($action->mutation && $action->state === 'running' && $attempt === null ? 'unknown' : 'cancelled');
                $result = ['actor_id' => $request->actor_id ?? $actor->getKey()];
                if ($action->operation === 'sample') {
                    $sample = DB::table('telemetry_samples')->where('action_id', $action->id)->where('parser_version', TelemetrySample::PARSER)->where('schema_version', TelemetrySample::VERSION)->first();
                    if ($sample !== null) {
                        app(Telemetry::class)->document($sample);
                        $result += ['sample_id' => $sample->id, 'sample_sha256' => $sample->content_hash];
                        $component = DB::table('component_evidence')->where('sample_id', $sample->id)->where('parser_version', ComponentEvidence::PARSER)->where('schema_version', ComponentEvidence::VERSION)->first();
                        if ($component !== null && $component->parser_version === ComponentEvidence::PARSER && $component->schema_version === ComponentEvidence::VERSION) {
                            app(Components::class)->document($component);
                            $result += ['component_id' => $component->id, 'component_sha256' => $component->content_hash];
                        }
                    }
                }
                if ($attempt?->state === 'verified') {
                    $result['verified_manifest_id'] = $attempt->manifest_id;
                } elseif ($attempt?->state === 'unclaimed') {
                    $result += ['no_effect' => true, 'manifest_id' => $attempt->manifest_id, 'before_claim' => true];
                } elseif ($attempt?->state === 'blocked') {
                    $result += ['no_effect' => true, 'manifest_id' => $attempt->manifest_id, 'blocked_code' => $attempt->code, 'target_job_id' => $attempt->job_id];
                }
                $this->record($action, $state === 'completed' ? 'success' : $state, $result);
                DB::table('workflow_actions')->where('id', $actionId)->update(['state' => $state, 'attempt_token' => null]);
                $stage = match ($action->operation) {
                    'intake' => 'draft',
                    'review_identity' => 'identity_review',
                    default => null,
                };
                $run = DB::table('workflow_runs')->where('id', $action->workflow_id)->lockForUpdate()->first();
                if ($stage !== null && $run !== null && $run->state === $stage && $run->version === $action->workflow_version && $run->outcome === null) {
                    $this->renewLease($run);
                    app(Workflows::class)->abort($actor, $run->id, $run->version, $action->transition_key);
                }
            }
        });
    }

    public function run(string $actionId, ?int $expectedAttempt = null): void
    {
        $claimed = DB::transaction(function () use ($actionId, $expectedAttempt): ?array {
            $this->registry();
            $action = DB::table('workflow_actions')->where('id', $actionId)->lockForUpdate()->first();
            if ($action === null || $action->state !== 'pending' || ($expectedAttempt !== null && $action->attempts !== $expectedAttempt) || Carbon::parse($action->due_at)->greaterThan(now())) {
                return null;
            }
            $run = DB::table('workflow_runs')->where('id', $action->workflow_id)->lockForUpdate()->first();
            if ($run === null || $run->completed_at !== null || $run->schema_version !== WorkflowState::VERSION || $run->version !== $action->workflow_version) {
                $this->record($action, 'stale', []);
                DB::table('workflow_actions')->where('id', $actionId)->update(['state' => 'cancelled']);

                return null;
            }
            if (Carbon::parse($action->expires_at)->lessThanOrEqualTo(now()) || $action->attempts >= 3) {
                $this->record($action, 'timeout', []);
                DB::table('workflow_actions')->where('id', $actionId)->update(['state' => 'failed']);
                $this->blockFailedStage($action, 'timeout');

                return null;
            }
            foreach (DB::table('workflow_actions')->where('workflow_id', $run->id)->where('state', 'running')->where('id', '!=', $actionId)->lockForUpdate()->get() as $sibling) {
                if (! $this->recoverAttempt($sibling)) {
                    return null;
                }
                DB::afterCommit(fn () => $this->enqueue($sibling->id));
            }
            if ($action->mutation && DB::table('workflow_actions')->where('workflow_id', $run->id)->where('state', 'unknown')->where('operation', $action->operation === 'print_submit' ? '=' : '!=', 'print_submit')->exists()) {
                $this->record($action, 'unknown_outcome', []);
                DB::table('workflow_actions')->where('id', $actionId)->update(['state' => 'failed']);

                return null;
            }
            try {
                $this->renewLease($run);
            } catch (LeaseFailure $failure) {
                $this->record($action, 'identity_conflict', ['lease_reason' => $failure->getMessage()], true);
                DB::table('workflow_actions')->where('id', $actionId)->update(['state' => 'failed']);

                return null;
            }
            $deadline = min(Carbon::parse($action->expires_at), now()->addSeconds(WorkflowAction::ATTEMPT_SECONDS));
            DB::table('workflow_actions')->where('id', $actionId)->update(['state' => 'running', 'attempts' => $action->attempts + 1, 'attempt_token' => (string) Str::uuid(), 'attempt_deadline_at' => $deadline->format('Y-m-d H:i:s.v'), 'lease_claim_id' => $run->lease_claim_id, 'mac_fence' => $run->mac_fence, 'slot_fence' => $run->slot_fence]);

            return [DB::table('workflow_actions')->where('id', $actionId)->first(), $run];
        });
        if ($claimed === null) {
            return;
        }
        [$action, $run] = $claimed;
        $code = 'success';
        $result = [];
        $noEffect = false;
        try {
            $remainingMs = max(0, (int) now()->diffInMilliseconds(Carbon::parse($action->attempt_deadline_at), false));
            $result = app(WorkflowExecutor::class)->execute($action, $run, $remainingMs, fn () => Carbon::parse($action->attempt_deadline_at)->lessThanOrEqualTo(now()) || DB::table('workflow_actions')->where('id', $actionId)->value('attempt_token') !== $action->attempt_token || DB::table('workflow_runs')->where('id', $action->workflow_id)->value('version') !== $action->workflow_version);
        } catch (WorkflowFailure $failure) {
            $noEffect = $failure->noEffect;
            $code = in_array($failure->getMessage(), WorkflowFailure::ACTION_CODES, true) ? $failure->getMessage() : 'internal_error';
            if ($action->mutation && $code === 'cancelled' && ! $failure->noEffect) {
                $code = 'unknown';
            }
        } catch (Throwable) {
            $code = $action->mutation ? 'unknown' : 'internal_error';
        }
        DB::transaction(function () use ($action, $result, $noEffect, &$code): void {
            $this->registry();
            $current = DB::table('workflow_actions')->where('id', $action->id)->lockForUpdate()->first();
            if ($current === null || $current->state !== 'running' || $current->attempt_token !== $action->attempt_token) {
                return;
            }
            $manifestId = $result['verified_manifest_id'] ?? null;
            $attempt = $this->targetResult($current);
            $verified = $code === 'success' && ($result['state'] ?? null) === null && is_string($manifestId) && $attempt?->state === 'verified' && $attempt->manifest_id === $manifestId;
            if ($code === 'success' && Carbon::parse($current->attempt_deadline_at)->lessThanOrEqualTo(now())) {
                try {
                    if ($this->recoverEvaluation($current)) {
                        return;
                    }
                } catch (LeaseFailure|AuthorizationException|ModelNotFoundException) {
                    return;
                }
            }
            if ($code === 'success' && in_array($current->operation, ['sample', 'read'], true) && Carbon::parse($current->attempt_deadline_at)->lessThanOrEqualTo(now()) && DB::table('test_timing_events')->where('workflow_id', $current->workflow_id)->where('workflow_version', $current->workflow_version)->where('idempotency_key', hash('sha256', $current->id))->exists()) {
                $this->recoverAttempt($current);
                DB::afterCommit(function () use ($current): void {
                    app(TimedTests::class)->scheduleProgress($current->workflow_id);
                    app(Telemetry::class)->scheduleNext($current->workflow_id);
                    app(Evaluations::class)->schedule($current->workflow_id);
                });

                return;
            }
            if ($code === 'success' && Carbon::parse($current->attempt_deadline_at)->lessThanOrEqualTo(now()) && $this->recoverDuplicateSample($current)) {
                return;
            }
            if (! $verified && (! $current->mutation || ! $noEffect) && Carbon::parse($current->attempt_deadline_at)->lessThanOrEqualTo(now())) {
                $code = $current->mutation ? 'unknown' : 'timeout';
            }
            if ($verified) {
                // A committed readback is historical proof, never authority to advance the run.
                $this->record($current, 'success', $result);
            } elseif ($code === 'success') {
                try {
                    DB::transaction(function () use ($action, $current, $result): void {
                        $currentRun = DB::table('workflow_runs')->where('id', $action->workflow_id)->lockForUpdate()->first();
                        if ($currentRun === null || $currentRun->completed_at !== null || $currentRun->version !== $action->workflow_version || $currentRun->lease_claim_id !== $action->lease_claim_id || $currentRun->mac_fence !== $action->mac_fence || $currentRun->slot_fence !== $action->slot_fence) {
                            throw new WorkflowFailure('stale');
                        }
                        if ($action->operation === 'review_identity' && ($result['state'] ?? null) === 'ready' && ! app(WorkflowExecutor::class)->identityMatches($currentRun)) {
                            throw new WorkflowFailure('identity_conflict');
                        }
                        $artifact = $this->record($current, 'success', $result);
                        if (($result['state'] ?? null) !== null) {
                            app(Workflows::class)->advance($action->workflow_id, $action->workflow_version, $result['state'], $result['reason'], $action->transition_key, [$artifact], $result['outcome'], $action->attempt_token, $result['safety_state']);
                        } else {
                            app(WorkflowLeases::class)->run($action->lease_claim_id, $action->mac_fence, $action->slot_fence, fn () => null);
                        }
                    });
                } catch (LeaseFailure|WorkflowFailure $failure) {
                    $identityFailure = in_array($current->operation, ['intake', 'review_identity'], true) && ($failure instanceof LeaseFailure || in_array($failure->getMessage(), ['identity_conflict', 'stale_lease'], true));
                    $code = $current->mutation ? 'unknown' : ($identityFailure ? 'identity_conflict' : 'stale');
                }
            }
            if ($code !== 'success') {
                $this->record($current, $code, ['no_effect' => $noEffect]);
            }
            $retry = ! $current->mutation && in_array($code, ['retryable', 'timeout'], true) && $current->attempts < 3 && Carbon::parse($current->expires_at)->greaterThan(now()->addSeconds(2));
            $state = $code === 'success' ? 'completed' : ($code === 'unknown' ? 'unknown' : ($retry ? 'pending' : ($code === 'cancelled' || $code === 'stale' ? 'cancelled' : 'failed')));
            DB::table('workflow_actions')->where('id', $current->id)->update(['state' => $state, 'attempt_token' => null, 'due_at' => $retry ? now()->addSeconds(2) : $current->due_at]);
            if ($state === 'completed' && in_array($current->operation, ['read', 'sample'], true)) {
                DB::afterCommit(function () use ($current): void {
                    app(TimedTests::class)->scheduleProgress($current->workflow_id);
                    app(Telemetry::class)->scheduleNext($current->workflow_id);
                    app(Evaluations::class)->schedule($current->workflow_id);
                });
            }
            if ($retry) {
                DB::afterCommit(fn () => $this->enqueue($current->id));
            } elseif ($state === 'failed') {
                $this->blockFailedStage($current, $code);
            }
        });
    }

    private function registry(): void
    {
        if (DB::table('identity_registry')->where('id', 1)->lockForUpdate()->first() === null) {
            throw new WorkflowFailure('registry_unavailable');
        }
    }

    private function recoverAttempt(\stdClass $action): bool
    {
        $expired = ($action->state === 'pending' && Carbon::parse($action->expires_at)->lessThanOrEqualTo(now())) || ($action->state === 'running' && Carbon::parse($action->attempt_deadline_at)->lessThanOrEqualTo(now()));
        if ($expired) {
            try {
                if ($this->recoverEvaluation($action)) {
                    return true;
                }
            } catch (LeaseFailure|AuthorizationException|ModelNotFoundException) {
                return true;
            }
        }
        if ($expired && in_array($action->operation, ['sample', 'read'], true)) {
            $timing = DB::table('test_timing_events')->where('workflow_id', $action->workflow_id)->where('workflow_version', $action->workflow_version)->where('idempotency_key', hash('sha256', $action->id))->first();
            if ($timing !== null) {
                $document = app(TimedTests::class)->document($timing);
                $evidence = [];
                if (($document['input']['source'] ?? null) !== null) {
                    $source = $document['input']['source'] ?? null;
                    if (! is_array($source) || ! str_starts_with($source['ref'] ?? '', 'telemetry-samples/')) {
                        throw new WorkflowFailure('malformed_result');
                    }
                    $sample = DB::table('telemetry_samples')->where('id', substr($source['ref'], strlen('telemetry-samples/')))->where('action_id', $action->id)->where('workflow_id', $action->workflow_id)->first();
                    if ($sample === null || $sample->content_hash !== ($source['sha256'] ?? null)) {
                        throw new WorkflowFailure('malformed_result');
                    }
                    app(Telemetry::class)->document($sample);
                    $evidence = ['sample_id' => $sample->id, 'sample_sha256' => $sample->content_hash, 'component_id' => app(Components::class)->recorded($sample->id, $source), 'component_sha256' => $source['component']['sha256']];
                } elseif (($document['input']['action_id'] ?? null) !== $action->id) {
                    throw new WorkflowFailure('malformed_result');
                } elseif ($action->operation === 'sample') {
                    throw new WorkflowFailure('malformed_result');
                }
                $this->record($action, 'success', ['timing_id' => $timing->id, 'timing_sha256' => $timing->content_hash, 'committed_before_recovery' => true] + $evidence);
                DB::table('workflow_actions')->where('id', $action->id)->update(['state' => 'completed', 'attempt_token' => null]);

                return true;
            }
        }
        if ($expired && $this->recoverDuplicateSample($action)) {
            return true;
        }
        if ($action->state === 'pending' && Carbon::parse($action->expires_at)->lessThanOrEqualTo(now())) {
            $this->record($action, 'timeout', []);
            DB::table('workflow_actions')->where('id', $action->id)->update(['state' => 'failed']);
            $this->blockFailedStage($action, 'timeout');

            return true;
        }
        if ($action->state !== 'running' || Carbon::parse($action->attempt_deadline_at)->greaterThan(now())) {
            return false;
        }
        $attempt = $this->targetResult($action);
        if ($attempt !== null && in_array($attempt->state, ['verified', 'blocked', 'unclaimed'], true)) {
            if ($attempt->state === 'verified') {
                $code = 'success';
                $state = 'completed';
                $result = ['verified_manifest_id' => $attempt->manifest_id, 'recovered' => true];
            } elseif ($attempt->state === 'unclaimed') {
                $code = 'timeout';
                $state = 'failed';
                $result = ['manifest_id' => $attempt->manifest_id, 'no_effect' => true, 'before_claim' => true, 'recovered' => true];
            } else {
                $code = in_array($attempt->code, WorkflowFailure::ACTION_CODES, true) ? $attempt->code : 'internal_error';
                $state = $code === 'cancelled' ? 'cancelled' : 'failed';
                $result = ['manifest_id' => $attempt->manifest_id, 'no_effect' => true, 'recovered' => true, 'target_job_id' => $attempt->job_id];
            }
            $this->record($action, $code, $result);
            DB::table('workflow_actions')->where('id', $action->id)->update(['state' => $state, 'attempt_token' => null]);

            return true;
        }
        $this->record($action, 'interrupted', []);
        $state = $action->mutation ? 'unknown' : ($action->attempts >= 3 || Carbon::parse($action->expires_at)->lessThanOrEqualTo(now()) ? 'failed' : 'pending');
        DB::table('workflow_actions')->where('id', $action->id)->update(['state' => $state, 'attempt_token' => null, 'due_at' => now()]);
        if ($state === 'failed') {
            $this->blockFailedStage($action, Carbon::parse($action->expires_at)->lessThanOrEqualTo(now()) ? 'timeout' : 'interrupted');
        }

        return true;
    }

    private function recoverEvaluation(\stdClass $action): bool
    {
        if (! in_array($action->operation, ['sample', 'read', 'evaluate'], true)) {
            return false;
        }
        $row = DB::table('test_evaluations')->where('action_id', $action->id)->where('workflow_id', $action->workflow_id)->where('workflow_version', $action->workflow_version)->whereNotNull('outcome')->orderByDesc('recorded_at')->orderByDesc('id')->first();
        if ($row === null) {
            return false;
        }
        $document = app(Evaluations::class)->document($row);
        $result = app(Evaluations::class)->transition($document['result'] + ['evaluation_id' => $row->id, 'evaluation_sha256' => $row->content_hash]) + ['committed_before_recovery' => true];
        $hashes = array_column($document['input_refs'], 'sha256', 'ref');
        $sampleIds = array_map(fn ($ref) => substr($ref, strlen('telemetry-samples/')), array_filter(array_keys($hashes), fn ($ref) => str_starts_with($ref, 'telemetry-samples/')));
        $sample = DB::table('telemetry_samples')->whereIn('id', $sampleIds)->where('action_id', $action->id)->where('workflow_id', $action->workflow_id)->orderBy('sequence')->first();
        if ($action->operation === 'sample' && $sample === null && ! $document['inputs']['evidence_limit_exceeded']) {
            throw new WorkflowFailure('malformed_result');
        }
        if ($sample !== null) {
            if ($sample->content_hash !== $hashes['telemetry-samples/'.$sample->id]) {
                throw new WorkflowFailure('malformed_result');
            }
            $componentIds = array_map(fn ($ref) => substr($ref, strlen('component-evidence/')), array_filter(array_keys($hashes), fn ($ref) => str_starts_with($ref, 'component-evidence/')));
            $component = DB::table('component_evidence')->whereIn('id', $componentIds)->where('sample_id', $sample->id)->orderBy('id')->first();
            if ($component === null || $component->content_hash !== $hashes['component-evidence/'.$component->id]) {
                throw new WorkflowFailure('malformed_result');
            }
            if (! $document['inputs']['evidence_limit_exceeded']) {
                app(Telemetry::class)->document($sample);
                app(Components::class)->document($component);
            }
            $result += ['sample_id' => $sample->id, 'sample_sha256' => $sample->content_hash, 'component_id' => $component->id, 'component_sha256' => $component->content_hash];
        }
        $run = DB::table('workflow_runs')->where('id', $action->workflow_id)->lockForUpdate()->first();
        if ($run !== null && $run->version === $action->workflow_version && $run->outcome === null) {
            $this->renewLease($run);
            $artifact = $this->record($action, 'success', $result);
            app(Workflows::class)->advance($run->id, $run->version, $result['state'], $result['reason'], $action->transition_key, [$artifact, ['ref' => 'test-evaluations/'.$row->id, 'sha256' => $row->content_hash]], $result['outcome'], $action->attempt_token ?? (string) Str::uuid());
        } else {
            $this->record($action, 'success', $result);
        }
        DB::table('workflow_actions')->where('id', $action->id)->update(['state' => 'completed', 'attempt_token' => null]);

        return true;
    }

    private function recoverDuplicateSample(\stdClass $action): bool
    {
        if ($action->operation !== 'sample') {
            return false;
        }
        $sample = DB::table('telemetry_samples')->where('action_id', $action->id)->where('workflow_id', $action->workflow_id)->where('workflow_version', $action->workflow_version)->where('parser_version', TelemetrySample::PARSER)->where('schema_version', TelemetrySample::VERSION)->where('ordering', 'duplicate')->first();
        if ($sample === null || $sample->parser_version !== TelemetrySample::PARSER || $sample->schema_version !== TelemetrySample::VERSION) {
            return false;
        }
        app(Telemetry::class)->document($sample);
        $component = DB::table('component_evidence')->where('sample_id', $sample->id)->where('parser_version', ComponentEvidence::PARSER)->where('schema_version', ComponentEvidence::VERSION)->first();
        if ($component === null || $component->parser_version !== ComponentEvidence::PARSER || $component->schema_version !== ComponentEvidence::VERSION) {
            return false;
        }
        app(Components::class)->document($component);
        $this->record($action, 'success', ['sample_id' => $sample->id, 'sample_sha256' => $sample->content_hash, 'component_id' => $component->id, 'component_sha256' => $component->content_hash, 'duplicate_noop' => true, 'committed_before_recovery' => true]);
        DB::table('workflow_actions')->where('id', $action->id)->update(['state' => 'completed', 'attempt_token' => null]);
        DB::afterCommit(function () use ($action): void {
            app(TimedTests::class)->scheduleProgress($action->workflow_id);
            app(Telemetry::class)->scheduleNext($action->workflow_id);
        });

        return true;
    }

    private function targetResult(\stdClass $action): ?\stdClass
    {
        $input = json_decode($action->input, true);
        $manifestId = is_array($input) ? ($input['manifest_id'] ?? null) : null;
        if (! $action->mutation || ! is_string($action->attempt_token) || ! is_string($manifestId)) {
            return null;
        }
        $allowed = $action->operation === 'configuration' ? ['pool_replace', 'settings_apply'] : [$action->operation];

        $attempt = DB::table('target_attempts')->join('target_manifests', 'target_manifests.id', '=', 'target_attempts.manifest_id')->where('target_attempts.manifest_id', $manifestId)->where('target_manifests.workflow_id', $action->workflow_id)->whereIn('target_manifests.document->action', $allowed)->select('target_attempts.*', 'target_manifests.document')->first();
        if ($attempt === null && DB::table('target_manifests')->where('id', $manifestId)->where('workflow_id', $action->workflow_id)->whereIn('document->action', $allowed)->exists() && ! DB::table('target_attempts')->where('manifest_id', $manifestId)->exists()) {
            return (object) ['manifest_id' => $manifestId, 'state' => 'unclaimed'];
        }
        if ($attempt !== null && $attempt->job_id !== $action->attempt_token) {
            // The unique foreign manifest claim excludes dispatch by this fresh action.
            return (object) ['manifest_id' => $attempt->manifest_id, 'job_id' => $attempt->job_id, 'state' => 'blocked', 'code' => 'changed_plan'];
        }

        $document = $attempt === null ? null : json_decode($attempt->document, true);

        return is_array($document) && ($document['workflow_version'] ?? null) === $action->workflow_version && in_array($attempt->state, ['running', 'verified', 'blocked'], true) ? $attempt : null;
    }

    private function renewLease(\stdClass $run): void
    {
        $actor = User::query()->findOrFail($run->actor_id);
        $snapshot = json_decode($run->target_snapshot, true, flags: JSON_THROW_ON_ERROR);
        $lease = app(WorkflowLeases::class)->acquire($actor, $run->miner_id, $run->slot_id, $snapshot['identity']['mac_address'], $run->id, 60);
        app(WorkflowLeases::class)->renew($lease['id'], $lease['mac_fence'], $lease['slot_fence'], 60);
        DB::table('workflow_runs')->where('id', $run->id)->update(['lease_claim_id' => $lease['id'], 'mac_fence' => $lease['mac_fence'], 'slot_fence' => $lease['slot_fence']]);
        $run->lease_claim_id = $lease['id'];
        $run->mac_fence = $lease['mac_fence'];
        $run->slot_fence = $lease['slot_fence'];
    }

    private function blockFailedStage(\stdClass $action, string $code): void
    {
        if ($action->mutation || ! in_array($action->operation, ['intake', 'review_identity', 'sample', 'evaluate'], true)) {
            return;
        }
        $run = DB::table('workflow_runs')->where('id', $action->workflow_id)->lockForUpdate()->first();
        $stage = match ($action->operation) {
            'intake' => 'draft', 'review_identity' => 'identity_review', 'evaluate' => 'evaluation',
            default => $run !== null && in_array($run->state, ['resuming', 'stabilizing', 'testing'], true) ? $run->state : null,
        };
        if ($run === null || $stage === null || $run->completed_at !== null || $run->outcome !== null || $run->schema_version !== WorkflowState::VERSION || $run->version !== $action->workflow_version || $run->state !== $stage) {
            return;
        }
        try {
            DB::transaction(function () use ($action, $run, $code): void {
                $this->renewLease($run);
                $claimRejected = $code === 'identity_conflict' && DB::table('workflow_action_rejections')->where('action_id', $action->id)->where('attempt', $action->attempts)->exists();
                $artifact = $this->record($action, $code, [], $claimRejected);
                $reason = in_array($code, ['retryable', 'timeout', 'interrupted'], true) ? 'timeout' : ($code === 'identity_conflict' ? 'identity_conflict' : 'internal_error');
                app(Workflows::class)->advance($run->id, $action->workflow_version, 'finalizing', $reason, $action->transition_key, [$artifact], 'BLOCKED', $action->attempt_token ?? (string) Str::uuid());
            });
        } catch (LeaseFailure|WorkflowFailure|ModelNotFoundException) {
            // Retain the failure until reviewed target ownership permits finalization.
        }
    }

    /** @param array<string, mixed> $result
     * @return array{ref: string, sha256: string}
     */
    private function record(\stdClass $action, string $code, array $result, bool $claimRejected = false): array
    {
        $table = $claimRejected ? 'workflow_action_rejections' : 'workflow_action_results';
        $prefix = $claimRejected ? 'workflow-action-rejections/' : 'workflow-action-results/';
        $existing = DB::table($table)->where('action_id', $action->id)->where('attempt', $action->attempts)->first();
        if (! $claimRejected && $existing !== null && $code === 'timeout' && Carbon::parse($action->expires_at)->lessThanOrEqualTo(now())) {
            $table = 'workflow_action_expirations';
            $prefix = 'workflow-action-expirations/';
            $existing = DB::table($table)->where('action_id', $action->id)->first();
        }
        if ($existing !== null) {
            return ['ref' => $prefix.$existing->id, 'sha256' => $existing->content_hash];
        }
        if (! $claimRejected && $code !== 'success' && $action->operation === 'sample' && ! isset($result['sample_id'])) {
            $sample = DB::table('telemetry_samples')->where('action_id', $action->id)->where('workflow_id', $action->workflow_id)->where('workflow_version', $action->workflow_version)->where('parser_version', TelemetrySample::PARSER)->where('schema_version', TelemetrySample::VERSION)->first();
            if ($sample !== null && $sample->parser_version === TelemetrySample::PARSER && $sample->schema_version === TelemetrySample::VERSION) {
                $result += ['sample_id' => $sample->id, 'sample_sha256' => $sample->content_hash];
                $component = DB::table('component_evidence')->where('sample_id', $sample->id)->where('parser_version', ComponentEvidence::PARSER)->where('schema_version', ComponentEvidence::VERSION)->first();
                if ($component !== null && $component->parser_version === ComponentEvidence::PARSER && $component->schema_version === ComponentEvidence::VERSION) {
                    $result += ['component_id' => $component->id, 'component_sha256' => $component->content_hash];
                }
            }
        }
        $id = (string) Str::ulid();
        $document = json_encode(['operation' => $action->operation, 'attempt' => $action->attempts, 'code' => $code, 'result' => $result], JSON_THROW_ON_ERROR);
        $hash = hash('sha256', $document);
        DB::table($table)->insert(['id' => $id, 'action_id' => $action->id, 'attempt' => $action->attempts, 'attempt_token' => $action->attempt_token, 'code' => $code, 'document' => $document, 'content_hash' => $hash, 'recorded_at' => now()]);

        return ['ref' => $prefix.$id, 'sha256' => $hash];
    }
}
