<?php

namespace App\Infrastructure\Firmware;

use App\Application\ExactTargets;
use App\Application\WorkflowLeases;
use App\Domain\CanonicalJson;
use App\Domain\FirmwarePlan;
use App\Domain\TargetManifest;
use App\Domain\WorkflowFailure;
use App\Infrastructure\MinerAgent\ReplayMutations;
use Closure;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class ReplaySession implements Session
{
    /** @var array<string, mixed> */
    private array $document;

    /** @param array<string, mixed> $plan */
    public function __construct(private \stdClass $manifest, private array $plan)
    {
        $this->document = json_decode($manifest->document, true, flags: JSON_THROW_ON_ERROR);
        $this->authenticate();
    }

    private function authenticate(): void
    {
        $key = (string) config('app.key');
        TargetManifest::validate($this->document);
        FirmwarePlan::validate($this->plan);
        if ($this->document['id'] !== $this->manifest->id || $this->document['workflow_id'] !== $this->manifest->workflow_id || ! hash_equals(TargetManifest::sign($this->document, $key), $this->manifest->signature) || ! hash_equals(TargetManifest::payloadHash($this->plan, $key), $this->document['payload_hash'])) {
            throw new WorkflowFailure('invalid_manifest', noEffect: true);
        }
        (new FakeDriver)->validate($this->document, $this->plan);
    }

    public function guard(): void
    {
        $this->authenticate();
        app(ExactTargets::class)->guard($this->document);
    }

    public function observe(int $deadlineMs, Closure $cancelled): array
    {
        $this->checkpoint($deadlineMs, $cancelled);
        $remaining = min(1000, $deadlineMs - now()->getTimestampMs());
        if ($remaining < 1) {
            throw new WorkflowFailure('timeout');
        }
        $read = app(ReplayMutations::class)->client($this->document['workflow_id'], $cancelled)->read('observation', $this->document['workflow_id'], (string) Str::uuid(), now()->getTimestampMs(), $remaining, $cancelled);
        $row = DB::table('replay_target_states')->where('workflow_id', $this->document['workflow_id'])->first();
        if ($row === null) {
            throw new WorkflowFailure('unreachable');
        }
        $state = json_decode($row->state, true, flags: JSON_THROW_ON_ERROR);
        $observation = ['identity' => array_intersect_key($read['data'], $this->document['expected']), 'firmware' => $state['firmware'] ?? null, 'pools_hash' => $read['data']['pools_hash'], 'settings_hash' => $read['data']['settings_hash']];
        FirmwarePlan::firmware($observation['firmware']);
        $body = CanonicalJson::encode($observation + ['agent_evidence' => $read['artifact']]);
        $id = (string) Str::ulid();
        $hash = hash('sha256', $body);
        DB::table('target_read_artifacts')->insert(['id' => $id, 'workflow_id' => $this->document['workflow_id'], 'correlation_id' => (string) Str::uuid(), 'operation' => 'firmware_observation', 'document' => $body, 'content_hash' => $hash, 'recorded_at' => now()]);
        $this->checkpoint($deadlineMs, $cancelled);

        return $observation + ['evidence' => ['ref' => 'target-read-artifacts/'.$id, 'sha256' => $hash, 'source_class' => 'synthetic', 'parser_version' => ReplayFirmware::VERSION]];
    }

    public function apply(string $stage, array $plan, array $before, int $deadlineMs, Closure $cancelled): void
    {
        $effect = false;
        try {
            if (! in_array($stage, FirmwarePlan::MUTATIONS, true) || CanonicalJson::encode($plan) !== CanonicalJson::encode($this->plan)) {
                throw new WorkflowFailure('changed_plan');
            }
            $lease = $this->document['lease'];
            app(WorkflowLeases::class)->run($lease['id'], $lease['mac_fence'], $lease['slot_fence'], function () use ($stage, $before, $deadlineMs, $cancelled, &$effect): void {
                $this->guard();
                $this->checkpoint(min($deadlineMs, $this->document['expires_at_ms']), $cancelled);
                $row = DB::table('replay_target_states')->where('workflow_id', $this->document['workflow_id'])->lockForUpdate()->first();
                if ($row === null) {
                    throw new WorkflowFailure('unreachable');
                }
                $state = json_decode($row->state, true, flags: JSON_THROW_ON_ERROR);
                TargetManifest::assertMatches($before['identity'], $state['identity']);
                if (CanonicalJson::encode($state['firmware'] ?? null) !== CanonicalJson::encode($before['firmware']) || $state['pools_hash'] !== $before['pools_hash'] || $state['settings_hash'] !== $before['settings_hash']) {
                    throw new WorkflowFailure('readback_mismatch');
                }
                if (DB::table('target_evidence')->where('manifest_id', $this->manifest->id)->where('phase', 'firmware_effect')->where('document->stage', $stage)->exists()) {
                    throw new WorkflowFailure('changed_plan');
                }
                $request = $this->plan['request'];
                if (in_array($stage, ['restore_stock', 'install_destination'], true)) {
                    $artifact = $request[$stage === 'restore_stock' ? 'intermediate' : 'destination'];
                    FirmwarePlan::artifact($artifact);
                    $state['firmware'] = array_intersect_key($artifact, array_flip(['family', 'version', 'distributor', 'control_board', 'sha256']));
                    $state['identity']['firmware_family'] = $artifact['family'];
                    $state['identity']['firmware_version'] = $artifact['version'];
                } elseif ($stage === 'pool_replace') {
                    TargetManifest::payload('pool_replace', $request['configuration']['pools']);
                    $state['encrypted_pools'] = Crypt::encryptString(CanonicalJson::encode($request['configuration']['pools']));
                    $state['pools_hash'] = TargetManifest::payloadHash($request['configuration']['pools'], (string) config('app.key'));
                } else {
                    TargetManifest::payload('settings_apply', $request['configuration']['settings']);
                    $state['settings'] = $request['configuration']['settings'];
                    $state['settings_hash'] = TargetManifest::payloadHash($state['settings'], (string) config('app.key'));
                }
                $this->checkpoint(min($deadlineMs, $this->document['expires_at_ms']), $cancelled);
                $effect = true;
                DB::table('replay_target_states')->where('workflow_id', $this->document['workflow_id'])->update(['state' => CanonicalJson::encode($state)]);
                $this->record(['schema_version' => FirmwarePlan::VERSION, 'stage' => $stage, 'driver_version' => FirmwarePlan::DRIVER, 'plan_hash' => $this->document['payload_hash']], 'firmware_effect');
            }, allowPostStageLoss: true);
        } catch (Throwable $failure) {
            throw new WorkflowFailure($failure->getMessage(), previous: $failure, noEffect: ! $effect);
        }
    }

    public function record(array $event, string $phase = 'firmware_stage'): void
    {
        $body = CanonicalJson::encode($event);
        DB::table('target_evidence')->insert(['id' => (string) Str::ulid(), 'manifest_id' => $this->manifest->id, 'phase' => $phase, 'document' => $body, 'content_hash' => hash('sha256', $body), 'recorded_at' => now()]);
    }

    private function checkpoint(int $deadlineMs, Closure $cancelled): void
    {
        if ($cancelled()) {
            throw new WorkflowFailure('cancelled');
        }
        if (now()->getTimestampMs() >= $deadlineMs) {
            throw new WorkflowFailure('timeout');
        }
    }
}
