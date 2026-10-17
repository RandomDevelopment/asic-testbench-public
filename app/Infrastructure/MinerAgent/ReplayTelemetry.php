<?php

namespace App\Infrastructure\MinerAgent;

use App\Domain\CanonicalJson;
use App\Domain\TargetManifest;
use App\Domain\WorkflowFailure;
use Closure;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ReplayTelemetry
{
    public const VERSION = 'replay-telemetry-1.0';

    /** @return array<string, mixed> */
    public function collect(string $runId, int $remainingMs, Closure $cancelled): array
    {
        if ($remainingMs < 1 || $cancelled()) {
            throw new WorkflowFailure('cancelled', noEffect: true);
        }
        $json = file_get_contents(base_path('tests/fixtures/s21/healthy-pass.json'));
        if ($json === false) {
            throw new WorkflowFailure('malformed_result', noEffect: true);
        }
        $fixture = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        $hash = $fixture['sourceHash'];
        unset($fixture['sourceHash']);
        if ($hash !== Contract::FIXTURE_HASH || hash('sha256', CanonicalJson::encode($fixture)) !== $hash) {
            throw new WorkflowFailure('malformed_result', noEffect: true);
        }
        $action = DB::table('workflow_actions')->where('workflow_id', $runId)->where('operation', 'sample')->where('state', 'running')->first();
        $slot = $action === null ? now()->getTimestampMs() : json_decode($action->input, true, flags: JSON_THROW_ON_ERROR)['sample_at_ms'];
        $first = DB::table('workflow_actions')->where('workflow_id', $runId)->where('operation', 'sample')->orderBy('created_at')->orderBy('id')->first();
        $elapsed = $first === null ? 0 : max(0, $slot - json_decode($first->input, true, flags: JSON_THROW_ON_ERROR)['sample_at_ms']);
        $index = min(29, intdiv($elapsed, 60000));
        $raw = $fixture['replayInputs']['rawArtifacts'][$index];
        if (hash('sha256', CanonicalJson::encode($raw['payload'])) !== $raw['sha256']) {
            throw new WorkflowFailure('malformed_result', noEffect: true);
        }
        // Generate current synthetic state from the slot-selected replay measurements against this workflow's fake runtime.
        $deadlineMs = now()->getTimestampMs() + $remainingMs;
        try {
            $client = app(ReplayMutations::class)->client($runId, $cancelled);
            $observation = $client->read('observation', $runId, (string) Str::uuid(), now()->getTimestampMs(), min(5000, $remainingMs), $cancelled);
            $left = $deadlineMs - now()->getTimestampMs();
            if ($left < 1) {
                throw new WorkflowFailure('timeout', noEffect: true);
            }
            $runtime = $client->read('runtime_status', $runId, (string) Str::uuid(), now()->getTimestampMs(), min(5000, $left), $cancelled);
        } catch (Failure $failure) {
            throw new WorkflowFailure($failure->getMessage() === 'transport_error' ? 'retryable' : $failure->getMessage(), previous: $failure, noEffect: true);
        }
        $status = $raw['payload']['minerStatus'];
        $state = json_decode(DB::table('replay_target_states')->where('workflow_id', $runId)->value('state'), true, flags: JSON_THROW_ON_ERROR);
        $pools = isset($state['encrypted_pools']) ? json_decode(Crypt::decryptString($state['encrypted_pools']), true, flags: JSON_THROW_ON_ERROR) : [];
        if (TargetManifest::payloadHash($pools, (string) config('app.key')) !== $observation['data']['pools_hash']) {
            throw new WorkflowFailure('readback_mismatch', noEffect: true);
        }
        $accepted = 0;
        for ($period = 0; $period < $index; $period++) {
            $accepted += $fixture['replayInputs']['rawArtifacts'][$period]['payload']['minerStatus']['shares']['accepted'];
        }
        $accepted += (int) floor($status['shares']['accepted'] * (($elapsed - $index * 60000) / 60000));
        $potential = $accepted;
        $accepted = 0;
        $previous = DB::table('telemetry_artifacts')->where('workflow_id', $runId)->orderByDesc('collected_at')->orderByDesc('id')->first();
        if ($previous !== null) {
            $prior = json_decode($previous->raw, true);
            $provenance = json_decode($previous->provenance, true);
            $accepted = is_int($prior['shares']['accepted'] ?? null) ? $prior['shares']['accepted'] : 0;
            if ($runtime['data']['mining'] === true && ($prior['mining'] ?? null) === true && is_int($provenance['sampling_slot_ms'] ?? null) && $first !== null) {
                $priorElapsed = max(0, $provenance['sampling_slot_ms'] - json_decode($first->input, true, flags: JSON_THROW_ON_ERROR)['sample_at_ms']);
                $priorIndex = min(29, intdiv($priorElapsed, 60000));
                $priorPotential = 0;
                for ($period = 0; $period < $priorIndex; $period++) {
                    $priorPotential += $fixture['replayInputs']['rawArtifacts'][$period]['payload']['minerStatus']['shares']['accepted'];
                }
                $priorPotential += (int) floor($fixture['replayInputs']['rawArtifacts'][$priorIndex]['payload']['minerStatus']['shares']['accepted'] * (($priorElapsed - $priorIndex * 60000) / 60000));
                $accepted += max(0, $potential - $priorPotential);
            }
        }
        $data = ['hashrate_ths' => $runtime['data']['mining'] === true ? $status['hashrate']['instant_ths'] : 0, 'rolling_hashrate_ths' => $status['hashrate']['rolling_ths'], 'theoretical_hashrate_ths' => $status['hashrate']['theoretical_ths'], 'faults' => $status['faults'], 'source_payload' => $raw['payload'], 'power_w' => $runtime['data']['mining'] === true ? $status['power_w'] : 0, 'temperature_c' => $status['temperature_c'], 'boards' => array_map(fn ($board) => $board + ['active' => $runtime['data']['mining']], $status['boards']), 'shares' => ['accepted' => $accepted, 'rejected' => $status['shares']['rejected']], 'pools' => $pools === [] ? [] : null, 'messages' => $status['messages'], 'mining' => $runtime['data']['mining'], 'paused' => $runtime['data']['paused']];

        return ['raw' => CanonicalJson::encode($data), 'observed_at_ms' => $runtime['observed_at_ms'], 'agent_version' => self::VERSION, 'source_class' => 'synthetic', 'provenance' => ['fixture_sha256' => $hash, 'fixture_api_version' => $raw['payload']['apiVersion'], 'runtime_api_version' => $runtime['api_version'], 'observation_api_version' => $observation['api_version'], 'observation_artifact' => $observation['artifact'], 'original_raw_sha256' => $raw['sha256'], 'fixture_time_ms' => 366000 + $index * 60000, 'source_ref' => $raw['ref'], 'sampling_slot_ms' => $slot, 'mode' => 'synthetic-state-generation', 'pool_semantics' => $pools === [] ? 'generated from hash-verified empty fake configuration' : 'nonempty runtime pool details redacted before persistence', 'board_activity_semantics' => 'generated from fake runtime unless present in source', 'shares_semantics' => 'generated from fixture period counts over consecutive mining sample windows, continuing at the final period rate after fixture end; held while paused or immediately resuming', 'runtime_artifact' => $runtime['artifact']]];
    }
}
