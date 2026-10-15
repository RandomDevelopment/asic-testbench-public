<?php

namespace App\Infrastructure\MinerAgent;

use App\Application\ExactTargets;
use App\Application\WorkflowLeases;
use App\Domain\StoppedEvidence;
use App\Domain\TargetManifest;
use App\Domain\WorkflowFailure;
use App\Models\User;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

class ReplayMutations
{
    public const VERSION = 'replay-mutations-1.0';

    public const STOP_METRICS_VERSION = 'replay-stop-metrics-1.0';

    /** @param array<string, mixed> $expected */
    public function initialize(string $runId, array $expected): void
    {
        $row = DB::table('replay_target_states')->where('workflow_id', $runId)->lockForUpdate()->first();
        if ($row === null) {
            DB::table('replay_target_states')->insert(['workflow_id' => $runId, 'state' => Contract::canonicalJson(['identity' => $expected, 'reviewed_identity' => $expected, 'runtime' => ['mining' => false, 'paused' => true], 'pools_hash' => TargetManifest::payloadHash([], (string) config('app.key')), 'settings_hash' => TargetManifest::payloadHash([], (string) config('app.key'))])]);
        } else {
            $state = json_decode($row->state, true, flags: JSON_THROW_ON_ERROR);
            if (Contract::canonicalJson($state['reviewed_identity'] ?? $state['identity']) !== Contract::canonicalJson($expected)) {
                $reviewed = $state['reviewed_identity'] ?? $state['identity'];
                foreach ($expected as $field => $value) {
                    if (array_key_exists($field, $state['identity']) && array_key_exists($field, $reviewed) && $state['identity'][$field] === $reviewed[$field]) {
                        $state['identity'][$field] = $value;
                    }
                }
                $state['reviewed_identity'] = $expected;
                DB::table('replay_target_states')->where('workflow_id', $runId)->update(['state' => Contract::canonicalJson($state)]);
            }
        }
    }

    public function client(string $runId, Closure $cancelled): Client
    {
        $credential = bin2hex(random_bytes(32));
        $clock = fn () => now()->getTimestampMs();
        $transport = function (string $json, string $authorization, int $timeoutMs) use ($runId, $credential, $cancelled, $clock): string {
            if (! hash_equals('Bearer '.$credential, $authorization)) {
                throw new Failure('unauthenticated');
            }
            $request = Contract::decode($json, 32768, 'invalid_request');
            Contract::request($request, $clock());
            Contract::checkpoint($request, $clock(), $cancelled());
            if ($request['api_version'] !== Contract::TARGET_VERSION || $request['target'] !== $runId) {
                throw new Failure('unsupported_target');
            }
            $state = $this->state($runId);
            $data = $request['operation'] === 'runtime_status' ? $state['runtime'] : array_merge($state['identity'], ['pools_hash' => $state['pools_hash'], 'settings_hash' => $state['settings_hash']]);
            if ($request['operation'] === 'observation') {
                $data['mac_address'] = str_replace(':', '', $data['mac_address']);
            }
            Contract::data($request['operation'], $data, true);
            $id = (string) Str::ulid();
            $document = Contract::canonicalJson($data);
            $hash = hash('sha256', $document);
            $observedAt = $clock();
            DB::table('target_read_artifacts')->insert(['id' => $id, 'workflow_id' => $runId, 'correlation_id' => $request['correlation_id'], 'operation' => $request['operation'], 'document' => $document, 'content_hash' => $hash, 'recorded_at' => Carbon::createFromTimestampMs($observedAt, now()->getTimezone())->format('Y-m-d H:i:s.v')]);
            Contract::checkpoint($request, $clock(), $cancelled());

            return Contract::canonicalJson(['api_version' => Contract::TARGET_VERSION, 'agent_version' => Contract::TARGET_AGENT_VERSION, 'correlation_id' => $request['correlation_id'], 'operation' => $request['operation'], 'replayed' => true, 'data' => $data, 'artifact' => ['ref' => 'target-read-artifacts/'.$id, 'sha256' => $hash, 'source_class' => 'synthetic', 'parser_version' => 'replay-target-read-1.0'], 'observed_at_ms' => $observedAt, 'error' => null]);
        };

        return new Client($transport, $credential, $clock, Contract::TARGET_VERSION);
    }

    /** @return array<string, mixed> */
    public function stopEvidence(string $runId, Closure $cancelled, int $deadlineMs): array
    {
        $client = $this->client($runId, $cancelled);
        $reads = [];
        foreach (['observation', 'runtime_status'] as $operation) {
            $remaining = min(1000, $deadlineMs - now()->getTimestampMs());
            if ($remaining < 1 || $cancelled()) {
                throw new WorkflowFailure('timeout', noEffect: true);
            }
            $reads[$operation] = $client->read($operation, $runId, (string) Str::uuid(), now()->getTimestampMs(), $remaining, $cancelled);
        }
        $runtime = $reads['runtime_status']['data'];
        $configured = $this->state($runId)['stop_metrics'] ?? null;
        $metrics = $configured ?? ['capabilities' => ['hashrate' => true, 'power' => true, 'fans' => true], 'hashrate_ths' => $runtime['mining'] ? 200.0 : 0.0, 'power_w' => $runtime['mining'] ? 3500 : 0, 'fan_rpm' => $runtime['mining'] ? [5000, 5000] : [1500, 1500]];
        $references = array_map(fn ($read) => ['ref' => $read['artifact']['ref'], 'sha256' => $read['artifact']['sha256']], array_values($reads));
        $observedAt = now()->getTimestampMs();
        if ($observedAt >= $deadlineMs) {
            throw new WorkflowFailure('timeout', noEffect: true);
        }
        $raw = Contract::canonicalJson(['schema_version' => self::STOP_METRICS_VERSION, 'source_class' => 'synthetic', 'observed_at_ms' => $observedAt, 'basis' => $configured === null ? 'runtime_model' : 'replay_state', 'runtime_ref' => $references[1], 'capabilities' => $metrics['capabilities'] ?? null, 'hashrate_ths' => $metrics['hashrate_ths'] ?? null, 'power_w' => $metrics['power_w'] ?? null, 'fan_rpm' => $metrics['fan_rpm'] ?? null]);
        $id = (string) Str::ulid();
        $hash = hash('sha256', $raw);
        DB::table('target_read_artifacts')->insert(['id' => $id, 'workflow_id' => $runId, 'correlation_id' => (string) Str::uuid(), 'operation' => 'stop_metrics', 'document' => $raw, 'content_hash' => $hash, 'recorded_at' => Carbon::createFromTimestampMs($observedAt, now()->getTimezone())->format('Y-m-d H:i:s.v')]);
        $references[] = ['ref' => 'target-read-artifacts/'.$id, 'sha256' => $hash];

        return ['schema_version' => StoppedEvidence::VERSION, 'source_class' => 'synthetic', 'observed_at_ms' => min($reads['observation']['observed_at_ms'], $reads['runtime_status']['observed_at_ms'], $observedAt), 'identity' => $reads['observation']['data'], 'runtime' => $runtime, 'capabilities' => $metrics['capabilities'] ?? null, 'hashrate_ths' => $metrics['hashrate_ths'] ?? null, 'power_w' => $metrics['power_w'] ?? null, 'fan_rpm' => $metrics['fan_rpm'] ?? null, 'read_refs' => $references];
    }

    /** @param array<mixed> $payload
     * @return array<string, mixed>
     */
    public function mutate(\stdClass $manifest, array $payload, Closure $cancelled, int $deadlineMs): array
    {
        $invoked = false;
        try {
            $document = json_decode($manifest->document, true, flags: JSON_THROW_ON_ERROR);
            TargetManifest::validate($document);
            TargetManifest::payload($document['action'], $payload);
            $key = (string) config('app.key');
            if ($document['id'] !== $manifest->id || $document['workflow_id'] !== $manifest->workflow_id || ! hash_equals(TargetManifest::sign($document, $key), $manifest->signature) || ! hash_equals(TargetManifest::payloadHash($payload, $key), $document['payload_hash'])) {
                throw new WorkflowFailure('invalid_manifest');
            }
            if (! in_array($document['action'], ['pool_replace', 'settings_apply', 'resume', 'pause'], true)) {
                throw new WorkflowFailure('unsupported');
            }
            $actor = User::query()->findOrFail($document['authorization']['actor_id']);
            Gate::forUser($actor)->authorize('workflow-approval');
            Gate::forUser($actor)->authorize('replay-mutation');

            return app(WorkflowLeases::class)->run($document['lease']['id'], $document['lease']['mac_fence'], $document['lease']['slot_fence'], function () use ($manifest, $document, $payload, $cancelled, $deadlineMs, $key, &$invoked): array {
                app(ExactTargets::class)->guard($document);
                if ($cancelled() || now()->getTimestampMs() >= min($deadlineMs, $document['expires_at_ms'])) {
                    throw new WorkflowFailure('cancelled');
                }
                $run = DB::table('workflow_runs')->where('id', $document['workflow_id'])->lockForUpdate()->first();
                if ($run === null || $run->version !== $document['workflow_version'] || $run->lease_claim_id !== $document['lease']['id'] || $run->mac_fence !== $document['lease']['mac_fence'] || $run->slot_fence !== $document['lease']['slot_fence']) {
                    throw new WorkflowFailure('changed_plan');
                }
                $previous = DB::table('replay_mutation_effects')->where('manifest_id', $manifest->id)->first();
                if ($previous !== null) {
                    $invoked = true;

                    return json_decode($previous->receipt, true, flags: JSON_THROW_ON_ERROR);
                }
                $row = DB::table('replay_target_states')->where('workflow_id', $document['workflow_id'])->lockForUpdate()->first();
                if ($row === null) {
                    throw new WorkflowFailure('unreachable');
                }
                $state = json_decode($row->state, true, flags: JSON_THROW_ON_ERROR);
                TargetManifest::assertMatches($document['expected'], $state['identity']);
                if ($document['action'] === 'pool_replace') {
                    $state['encrypted_pools'] = Crypt::encryptString(Contract::canonicalJson($payload));
                    $state['pools_hash'] = TargetManifest::payloadHash($payload, $key);
                } elseif ($document['action'] === 'settings_apply') {
                    $state['settings'] = $payload;
                    $state['settings_hash'] = TargetManifest::payloadHash($payload, $key);
                } else {
                    $mining = $document['action'] === 'resume';
                    $state['runtime'] = ['mining' => $mining, 'paused' => ! $mining];
                }
                $invoked = true;
                DB::table('replay_target_states')->where('workflow_id', $document['workflow_id'])->update(['state' => Contract::canonicalJson($state)]);
                $receipt = ['acknowledged' => true, 'manifest_id' => $manifest->id, 'action' => $document['action'], 'adapter_version' => self::VERSION];
                DB::table('replay_mutation_effects')->insert(['manifest_id' => $manifest->id, 'receipt' => Contract::canonicalJson($receipt), 'recorded_at' => now()]);

                return $receipt;
            }, allowPostStageLoss: true);
        } catch (\Throwable $failure) {
            if (! $invoked) {
                throw new WorkflowFailure($failure->getMessage(), previous: $failure, noEffect: true);
            }
            throw $failure;
        }
    }

    /** @return array<string, mixed> */
    private function state(string $runId): array
    {
        $row = DB::table('replay_target_states')->where('workflow_id', $runId)->first();
        if ($row === null) {
            throw new Failure('transport_error');
        }

        return json_decode($row->state, true, flags: JSON_THROW_ON_ERROR);
    }
}
