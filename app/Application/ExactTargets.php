<?php

namespace App\Application;

use App\Domain\FirmwarePlan;
use App\Domain\HistoryFacts;
use App\Domain\LeaseFailure;
use App\Domain\TargetManifest;
use App\Domain\WorkflowFailure;
use App\Infrastructure\Firmware\ReplayFirmware;
use App\Infrastructure\MinerAgent\Contract;
use App\Infrastructure\MinerAgent\Failure;
use App\Infrastructure\MinerAgent\ReplayMutations;
use App\Models\User;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Throwable;

class ExactTargets
{
    /** @param array<mixed> $payload
     * @param  array<string, mixed>|null  $destination
     */
    public function plan(User $actor, string $runId, string $action, array $payload, string $key, ?array $destination = null): string
    {
        Gate::forUser($actor)->authorize('workflow-approval');
        Gate::forUser($actor)->authorize('replay-mutation');
        TargetManifest::payload($action, $payload);
        Validator::make(['key' => $key], ['key' => 'required|uuid:4|lowercase'])->validate();

        DB::transaction(function () use ($runId): void {
            $this->registry();
            $run = DB::table('workflow_runs')->where('id', $runId)->first();
            abort_unless($run !== null, 404);
            $this->recoverUnresolved($run);
        });

        return DB::transaction(function () use ($actor, $runId, $action, $payload, $key, $destination): string {
            $this->registry();
            $run = DB::table('workflow_runs')->where('id', $runId)->lockForUpdate()->first();
            abort_unless($run !== null, 404);
            $payloadHash = TargetManifest::payloadHash($payload, (string) config('app.key'));
            $previous = DB::table('target_manifests')->where('idempotency_key', $key)->first();
            if ($previous !== null) {
                $document = $this->document($previous);
                if ($document['workflow_id'] !== $runId || $document['action'] !== $action || $document['payload_hash'] !== $payloadHash || $document['authorization']['actor_id'] !== $actor->getKey() || Contract::canonicalJson($document['destination']) !== Contract::canonicalJson($destination)) {
                    throw new WorkflowFailure('changed_plan');
                }

                return $previous->id;
            }
            if ($run->completed_at !== null || $this->unresolved($run)->exists()) {
                throw new WorkflowFailure('unresolved_outcome');
            }
            $this->assertOutsideTimedInterval($run, $action);
            $link = app(MinerIdentity::class)->currentLinks()->firstWhere('miner_id', $run->miner_id);
            $frozen = json_decode($run->target_snapshot, true, flags: JSON_THROW_ON_ERROR);
            if ($link === null || $link->chassis_id !== $run->chassis_id || $link->controller_id !== $frozen['controller_id'] || app(MinerHistory::class)->conflicts($run->miner_id)->isNotEmpty()) {
                throw new WorkflowFailure('target_mismatch');
            }
            $observation = DB::table('miner_observations')->where('decision_id', $link->decision_id)->where('schema_version', HistoryFacts::VERSION)->first();
            if ($observation === null) {
                throw new WorkflowFailure('target_mismatch');
            }
            $expected = app(ReplayFirmware::class)->currentExpected($run, json_decode($link->facts, true, flags: JSON_THROW_ON_ERROR) + ['ip_address' => $observation->ip_address, 'firmware_family' => $observation->firmware_family, 'firmware_version' => $observation->firmware_version]);
            $slot = DB::table('bench_slots')->where('id', $run->slot_id)->first();
            abort_unless($slot !== null, 404);
            if ($slot->site_id !== $frozen['site_id']) {
                throw new WorkflowFailure('target_mismatch');
            }
            app(WorkflowLeases::class)->run($run->lease_claim_id, $run->mac_fence, $run->slot_fence, fn () => null);
            $id = (string) Str::ulid();
            $now = now()->getTimestampMs();
            $document = ['id' => $id, 'schema_version' => TargetManifest::VERSION, 'workflow_id' => $runId, 'workflow_version' => $run->version, 'miner_id' => $run->miner_id, 'chassis_id' => $run->chassis_id, 'controller_id' => $link->controller_id, 'site_id' => $slot->site_id, 'slot_id' => $run->slot_id, 'expected' => $expected, 'action' => $action, 'payload_hash' => $payloadHash, 'destination' => $destination, 'authorization' => ['actor_id' => $actor->getKey(), 'capability' => 'replay-mutation', 'mode' => 'replay'], 'lease' => ['id' => $run->lease_claim_id, 'mac_fence' => $run->mac_fence, 'slot_fence' => $run->slot_fence], 'created_at_ms' => $now, 'expires_at_ms' => $now + 30000, 'idempotency_key' => $key];
            TargetManifest::validate($document);
            if ($action === 'firmware' && $payload !== []) {
                app(ReplayFirmware::class)->driver()->validate($document, $payload);
            }
            DB::table('target_manifests')->insert(['id' => $id, 'workflow_id' => $runId, 'idempotency_key' => $key, 'document' => Contract::canonicalJson($document), 'encrypted_payload' => Crypt::encryptString(Contract::canonicalJson($payload)), 'signature' => TargetManifest::sign($document, (string) config('app.key')), 'created_at' => now()]);
            if ($run->target_manifest === null) {
                DB::table('workflow_runs')->where('id', $runId)->update(['target_manifest' => Contract::canonicalJson(['id' => $id, 'schema_version' => TargetManifest::VERSION, 'sha256' => hash('sha256', Contract::canonicalJson($document))])]);
            }
            app(ReplayMutations::class)->initialize($runId, $expected);
            if ($action === 'firmware' && $payload !== []) {
                app(ReplayFirmware::class)->initialize($runId, $payload);
            }

            return $id;
        });
    }

    /** @return array{state: string, code: string|null, manifest_id: string} */
    public function execute(string $id, ?Closure $cancelled = null, ?int $deadlineMs = null, bool $fresh = false, ?string $jobId = null): array
    {
        $cancelled ??= fn () => false;
        $deadlineMs = min($deadlineMs ?? PHP_INT_MAX, now()->getTimestampMs() + 10000);
        $claimed = DB::transaction(function () use ($id, $deadlineMs, $fresh, $jobId): array {
            $this->registry();
            $manifest = DB::table('target_manifests')->where('id', $id)->first();
            abort_unless($manifest !== null, 404);
            $previous = DB::table('target_attempts')->where('manifest_id', $id)->lockForUpdate()->first();
            if ($previous !== null) {
                $this->recoverAttempt($previous);
                if ($fresh) {
                    return [null, ['state' => 'blocked', 'code' => 'changed_plan', 'manifest_id' => $id]];
                }

                return [null, $this->result($previous)];
            }
            $run = DB::table('workflow_runs')->where('id', $manifest->workflow_id)->first();
            abort_unless($run !== null, 404);
            if ($jobId !== null) {
                $action = DB::table('workflow_actions')->where('attempt_token', $jobId)->where('state', 'running')->where('workflow_id', $run->id)->where('workflow_version', $run->version)->where('input->manifest_id', $id)->first();
                $document = json_decode($manifest->document, true);
                $allowed = $action?->operation === 'configuration' ? ['pool_replace', 'settings_apply'] : [$action?->operation];
                if ($action === null || ! $action->mutation || ! is_array($document) || ($document['workflow_version'] ?? null) !== $action->workflow_version || ! in_array($document['action'] ?? null, $allowed, true)) {
                    throw new WorkflowFailure('changed_plan', noEffect: true);
                }
            }
            $this->assertOutsideTimedInterval($run, json_decode($manifest->document, true, flags: JSON_THROW_ON_ERROR)['action']);
            $this->recoverUnresolved($run);
            $other = $this->unresolved($run)->where('target_attempts.manifest_id', '!=', $id)->first();
            if ($other !== null) {
                $code = $other->state === 'running' ? 'busy' : 'unresolved_outcome';
                DB::table('target_attempts')->insert(['manifest_id' => $id, 'state' => 'blocked', 'code' => $code, 'job_id' => $jobId ?? (string) Str::uuid(), 'started_at' => now(), 'deadline_at' => now()->addSeconds(10), 'finished_at' => now()]);
                $this->evidence($id, 'result', ['state' => 'blocked', 'code' => $code]);

                return [null, ['state' => 'blocked', 'code' => $code, 'manifest_id' => $id]];
            }
            DB::table('target_attempts')->insert(['manifest_id' => $id, 'state' => 'running', 'job_id' => $jobId ?? (string) Str::uuid(), 'started_at' => now(), 'deadline_at' => Carbon::createFromTimestampMs($deadlineMs, now()->getTimezone())]);

            return [$manifest, null, $action->id ?? null];
        });
        [$manifest, $previous] = $claimed;
        if ($manifest === null) {
            return $previous;
        }
        $actionId = $claimed[2] ?? null;
        if ($actionId !== null) {
            $callerCancelled = $cancelled;
            $cancelled = fn () => $callerCancelled() || DB::table('workflow_action_cancellations')->where('action_id', $actionId)->where('attempt_token', $jobId)->exists();
        }
        $sent = false;
        $state = 'verified';
        $code = null;
        try {
            $document = $this->document($manifest);
            $this->guard($document);
            $deadline = min($deadlineMs, $document['expires_at_ms']);
            $client = app(ReplayMutations::class)->client($document['workflow_id'], $cancelled);
            $read = function () use ($client, $document, $deadline, $cancelled): array {
                if ($cancelled()) {
                    throw new WorkflowFailure('cancelled');
                }
                if (now()->getTimestampMs() >= $deadline) {
                    throw new WorkflowFailure('timeout');
                }
                $observations = [];
                foreach (['observation', 'runtime_status'] as $operation) {
                    $remaining = min(1000, $deadline - now()->getTimestampMs());
                    if ($remaining < 1) {
                        throw new WorkflowFailure('timeout');
                    }
                    $observations[$operation] = $client->read($operation, $document['workflow_id'], (string) Str::uuid(), now()->getTimestampMs(), $remaining, $cancelled);
                }

                return $observations;
            };
            $preflight = $read();
            $this->evidence($id, 'preflight', $preflight);
            TargetManifest::assertMatches($document['expected'], $preflight['observation']['data']);
            $payload = json_decode(Crypt::decryptString($manifest->encrypted_payload), true, flags: JSON_THROW_ON_ERROR);
            TargetManifest::payload($document['action'], $payload);
            if (! hash_equals(TargetManifest::payloadHash($payload, (string) config('app.key')), $document['payload_hash'])) {
                throw new WorkflowFailure('invalid_manifest');
            }
            $firmware = $document['action'] === 'firmware';
            if ($firmware) {
                if ($payload === []) {
                    throw new WorkflowFailure('unsupported');
                }
                app(ReplayFirmware::class)->driver()->validate($document, $payload);
            }
            $this->guard($document);
            if ($cancelled()) {
                throw new WorkflowFailure('cancelled');
            }
            $sent = true;
            try {
                $receipt = $firmware
                    ? app(ReplayFirmware::class)->mutate($manifest, $payload, $cancelled, $deadline)
                    : app(ReplayMutations::class)->mutate($manifest, $payload, $cancelled, $deadline);
            } catch (WorkflowFailure $failure) {
                if ($failure->noEffect) {
                    $sent = false;
                    throw $failure->getPrevious() ?? $failure;
                }
                throw $failure;
            }
            $adapterVersion = $firmware ? ReplayFirmware::VERSION : ReplayMutations::VERSION;
            if ($firmware) {
                try {
                    FirmwarePlan::result(is_array($receipt['firmware_result'] ?? null) ? $receipt['firmware_result'] : []);
                } catch (Throwable) {
                    throw new WorkflowFailure('malformed_result');
                }
                if ($receipt['firmware_result']['state'] !== 'verified' || $receipt['firmware_result']['mode'] !== 'synthetic' || array_column($receipt['firmware_result']['stages'], 'stage') !== $payload['stages']) {
                    throw new WorkflowFailure('malformed_result');
                }
            }
            if (array_diff(array_keys($receipt), $firmware ? ['acknowledged', 'manifest_id', 'action', 'adapter_version', 'firmware_result'] : ['acknowledged', 'manifest_id', 'action', 'adapter_version']) || ($receipt['acknowledged'] ?? null) !== true || ($receipt['manifest_id'] ?? null) !== $manifest->id || ($receipt['action'] ?? null) !== $document['action'] || ($receipt['adapter_version'] ?? null) !== $adapterVersion) {
                throw new WorkflowFailure('malformed_result');
            }
            $this->evidence($manifest->id, 'mutation', $receipt);
            $postflight = $read();
            $this->evidence($id, 'postflight', $postflight);
            if ($firmware) {
                app(ReplayFirmware::class)->verify($manifest, $payload, $postflight['observation']['data'], $cancelled, $deadline);
            } else {
                TargetManifest::assertMatches($document['expected'], $postflight['observation']['data']);
            }
            $observed = $postflight['observation']['data'];
            $runtime = $postflight['runtime_status']['data'];
            $matches = match ($document['action']) {
                'firmware' => true,
                'pool_replace' => hash_equals($document['payload_hash'], $observed['pools_hash']),
                'settings_apply' => hash_equals($document['payload_hash'], $observed['settings_hash']),
                'resume' => $runtime['mining'] === true && $runtime['paused'] === false,
                'pause' => $runtime['mining'] === false && $runtime['paused'] === true,
                default => false,
            };
            if (! $matches) {
                throw new WorkflowFailure('readback_mismatch');
            }
        } catch (Throwable $failure) {
            $state = $sent ? 'unknown' : 'blocked';
            $code = $this->failureCode($failure);
        }

        return DB::transaction(function () use ($id, $manifest, $state, $code, $deadlineMs, $cancelled, $jobId): array {
            $this->registry();
            if ($state === 'verified') {
                try {
                    $this->guard($this->document($manifest));
                    if ($cancelled() || ($jobId !== null && ! DB::table('workflow_actions')->where('workflow_id', $manifest->workflow_id)->where('attempt_token', $jobId)->where('state', 'running')->exists())) {
                        throw new WorkflowFailure('cancelled');
                    }
                    if (now()->getTimestampMs() >= $deadlineMs) {
                        throw new WorkflowFailure('timeout');
                    }
                } catch (Throwable $failure) {
                    $state = 'unknown';
                    $code = $this->failureCode($failure);
                }
            }
            $attempt = DB::table('target_attempts')->where('manifest_id', $id)->lockForUpdate()->first();
            if ($attempt === null) {
                throw new WorkflowFailure('unavailable');
            }
            if ($attempt->state === 'running') {
                DB::table('target_attempts')->where('manifest_id', $id)->update(['state' => $state, 'code' => $code, 'finished_at' => now()]);
                $attempt->state = $state;
                $attempt->code = $code;
                if ($code !== null) {
                    $this->evidence($id, 'result', ['state' => $state, 'code' => $code]);
                }
            }

            return $this->result($attempt);
        });
    }

    /** @return array<string, mixed> */
    private function document(\stdClass $manifest): array
    {
        $document = json_decode($manifest->document, true, flags: JSON_THROW_ON_ERROR);
        TargetManifest::validate($document);
        if ($document['id'] !== $manifest->id || $document['workflow_id'] !== $manifest->workflow_id || ! hash_equals(TargetManifest::sign($document, (string) config('app.key')), $manifest->signature)) {
            throw new WorkflowFailure('invalid_manifest');
        }

        return $document;
    }

    /** @param array<string, mixed> $document */
    public function guard(array $document): void
    {
        DB::transaction(function () use ($document): void {
            $this->registry();
            if (now()->getTimestampMs() >= $document['expires_at_ms']) {
                throw new WorkflowFailure('expired');
            }
            $actor = User::query()->find($document['authorization']['actor_id']);
            if ($actor === null) {
                throw new WorkflowFailure('unauthorized');
            }
            Gate::forUser($actor)->authorize('workflow-approval');
            Gate::forUser($actor)->authorize('replay-mutation');
            $run = DB::table('workflow_runs')->where('id', $document['workflow_id'])->first();
            if ($run === null || $run->completed_at !== null || $run->version !== $document['workflow_version'] || $run->miner_id !== $document['miner_id'] || $run->chassis_id !== $document['chassis_id'] || $run->slot_id !== $document['slot_id'] || $run->lease_claim_id !== $document['lease']['id'] || $run->mac_fence !== $document['lease']['mac_fence'] || $run->slot_fence !== $document['lease']['slot_fence']) {
                throw new WorkflowFailure('changed_plan');
            }
            $slot = DB::table('bench_slots')->where('id', $run->slot_id)->first();
            if ($slot === null || $slot->site_id !== $document['site_id']) {
                throw new WorkflowFailure('target_mismatch');
            }
            $link = app(MinerIdentity::class)->currentLinks()->firstWhere('miner_id', $run->miner_id);
            if ($link === null || $link->controller_id !== $document['controller_id'] || $link->chassis_id !== $document['chassis_id']) {
                throw new WorkflowFailure('target_mismatch');
            }
            $observation = DB::table('miner_observations')->where('decision_id', $link->decision_id)->where('schema_version', HistoryFacts::VERSION)->first();
            if ($observation === null) {
                throw new WorkflowFailure('target_mismatch');
            }
            TargetManifest::assertMatches($document['expected'], app(ReplayFirmware::class)->currentExpected($run, json_decode($link->facts, true, flags: JSON_THROW_ON_ERROR) + ['ip_address' => $observation->ip_address, 'firmware_family' => $observation->firmware_family, 'firmware_version' => $observation->firmware_version]));
            app(WorkflowLeases::class)->run($document['lease']['id'], $document['lease']['mac_fence'], $document['lease']['slot_fence'], fn () => null);
        });
    }

    private function recoverUnresolved(\stdClass $run): void
    {
        foreach ($this->unresolved($run)->lockForUpdate()->get() as $attempt) {
            $this->recoverAttempt($attempt);
        }
    }

    private function recoverAttempt(\stdClass $attempt): void
    {
        if ($attempt->state === 'running' && Carbon::parse($attempt->deadline_at)->lessThanOrEqualTo(now())) {
            DB::table('target_attempts')->where('manifest_id', $attempt->manifest_id)->update(['state' => 'unknown', 'code' => 'interrupted', 'finished_at' => now()]);
            $this->evidence($attempt->manifest_id, 'result', ['state' => 'unknown', 'code' => 'interrupted']);
            $attempt->state = 'unknown';
            $attempt->code = 'interrupted';
        }
    }

    private function unresolved(\stdClass $run): Builder
    {
        $snapshot = json_decode($run->target_snapshot, true, flags: JSON_THROW_ON_ERROR);

        return DB::table('target_attempts')->join('target_manifests', 'target_manifests.id', '=', 'target_attempts.manifest_id')->whereIn('target_attempts.state', ['running', 'unknown'])->where(function ($query) use ($run, $snapshot): void {
            $query->where('target_manifests.document->miner_id', $run->miner_id)->orWhere('target_manifests.document->chassis_id', $run->chassis_id)->orWhere('target_manifests.document->expected->mac_address', $snapshot['identity']['mac_address']);
        });
    }

    private function failureCode(Throwable $failure): string
    {
        return match (true) {
            $failure instanceof WorkflowFailure => in_array($failure->getMessage(), WorkflowFailure::ACTION_CODES, true) ? $failure->getMessage() : 'internal_error',
            $failure instanceof LeaseFailure => 'stale_lease',
            $failure instanceof AuthorizationException => 'unauthorized',
            $failure instanceof Failure => in_array($failure->getMessage(), Contract::ERRORS, true) ? $failure->getMessage() : 'malformed_result',
            default => 'internal_error',
        };
    }

    private function registry(): void
    {
        if (DB::table('identity_registry')->where('id', 1)->lockForUpdate()->first() === null) {
            throw new WorkflowFailure('unavailable');
        }
    }

    /** @return array{state: string, code: string|null, manifest_id: string} */
    private function result(\stdClass $attempt): array
    {
        return ['state' => $attempt->state, 'code' => $attempt->code, 'manifest_id' => $attempt->manifest_id];
    }

    /** @param array<string, mixed> $document */
    private function evidence(string $manifestId, string $phase, array $document): void
    {
        $body = Contract::canonicalJson($document);
        DB::table('target_evidence')->insert(['id' => (string) Str::ulid(), 'manifest_id' => $manifestId, 'phase' => $phase, 'document' => $body, 'content_hash' => hash('sha256', $body), 'recorded_at' => now()]);
    }

    private function assertOutsideTimedInterval(\stdClass $run, string $action): void
    {
        if ($run->outcome !== null) {
            if ($action !== 'pause') {
                throw new WorkflowFailure('changed_plan', noEffect: true);
            }

            return;
        }
        $timing = DB::table('test_timing_events')->where('workflow_id', $run->id)->orderByDesc('sequence')->first();
        $state = $timing === null ? null : app(TimedTests::class)->document($timing)['state'];
        if ($action === 'resume' && ($state['status'] ?? null) === 'waiting' && ($state['resume_after_ms'] ?? null) !== null && ($state['started_at_ms'] ?? null) === null && ($state['stabilizing_at_ms'] ?? null) === null) {
            return;
        }
        $resumed = $run->state === 'resuming' && DB::table('target_attempts')->join('target_manifests', 'target_manifests.id', '=', 'target_attempts.manifest_id')->where('target_manifests.workflow_id', $run->id)->where('target_manifests.document->workflow_version', $run->version)->where('target_manifests.document->action', 'resume')->where('target_attempts.state', 'verified')->exists();
        if ($resumed || in_array($run->state, ['stabilizing', 'testing', 'evaluation'], true) || ($run->state === 'resuming' && ($state['stabilizing_at_ms'] ?? null) !== null)) {
            throw new WorkflowFailure('changed_plan', noEffect: true);
        }
    }
}
