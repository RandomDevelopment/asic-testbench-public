<?php

namespace App\Infrastructure\Firmware;

use App\Application\CatalogFirmwareTransitions;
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

class ReplaySession implements AuditSession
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
        $notBefore = now()->getTimestampMs();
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
        if (($state['firmware_reachable'] ?? true) !== true) {
            throw new WorkflowFailure('unreachable');
        }
        if ($read['observed_at_ms'] < $notBefore || $read['observed_at_ms'] >= $deadlineMs || $read['observed_at_ms'] > now()->getTimestampMs()) {
            throw new WorkflowFailure('stale_data');
        }
        $observation = ['identity' => array_intersect_key($read['data'], $this->document['expected']), 'firmware' => $state['firmware'] ?? null, 'pools_hash' => $read['data']['pools_hash'], 'settings_hash' => $read['data']['settings_hash'],
            'observed_at_ms' => $read['observed_at_ms'], 'not_before_ms' => $notBefore, 'deadline_ms' => $deadlineMs] + $this->readiness($state);
        if ($observation['firmware'] !== null) {
            FirmwarePlan::firmware($observation['firmware']);
        }
        $body = CanonicalJson::encode($observation + ['agent_evidence' => $read['artifact']]);
        $id = (string) Str::ulid();
        $hash = hash('sha256', $body);
        DB::table('target_read_artifacts')->insert(['id' => $id, 'workflow_id' => $this->document['workflow_id'], 'correlation_id' => (string) Str::uuid(), 'operation' => 'firmware_observation', 'document' => $body, 'content_hash' => $hash, 'recorded_at' => now()->format('Y-m-d H:i:s.v')]);
        $this->checkpoint($deadlineMs, $cancelled);

        return $observation + ['evidence' => ['ref' => 'target-read-artifacts/'.$id, 'sha256' => $hash, 'source_class' => 'synthetic', 'parser_version' => ReplayFirmware::VERSION]];
    }

    /** @param array<string, mixed> $state
     * @return array<string, mixed>
     */
    private function readiness(array $state): array
    {
        $boot = array_key_exists('firmware_boot_complete', $state) ? $state['firmware_boot_complete'] : true;
        $capabilities = array_key_exists('firmware_capabilities', $state) ? $state['firmware_capabilities'] : ['pools' => true, 'settings' => true];
        $capabilities = is_array($capabilities) && ! array_diff(array_keys($capabilities), ['pools', 'settings']) ? $capabilities : [];

        return ['boot_complete' => is_bool($boot) ? $boot : null, 'capabilities' => ['pools' => is_bool($capabilities['pools'] ?? null) ? $capabilities['pools'] : null, 'settings' => is_bool($capabilities['settings'] ?? null) ? $capabilities['settings'] : null]];
    }

    public function apply(string $stage, array $plan, array $before, int $deadlineMs, Closure $cancelled): void
    {
        $effect = false;
        $vendorFailure = null;
        try {
            if (! in_array($stage, FirmwarePlan::MUTATIONS, true) || CanonicalJson::encode($plan) !== CanonicalJson::encode($this->plan)) {
                throw new WorkflowFailure('changed_plan');
            }
            $lease = $this->document['lease'];
            app(WorkflowLeases::class)->run($lease['id'], $lease['mac_fence'], $lease['slot_fence'], function () use ($stage, $before, $deadlineMs, $cancelled, &$effect, &$vendorFailure): void {
                $this->guard();
                $this->checkpoint(min($deadlineMs, $this->document['expires_at_ms']), $cancelled);
                app(CatalogFirmwareTransitions::class)->verify($this->plan);
                $row = DB::table('replay_target_states')->where('workflow_id', $this->document['workflow_id'])->lockForUpdate()->first();
                if ($row === null) {
                    throw new WorkflowFailure('unreachable');
                }
                $state = json_decode($row->state, true, flags: JSON_THROW_ON_ERROR);
                TargetManifest::assertMatches($before['identity'], $state['identity']);
                if (CanonicalJson::encode($state['firmware'] ?? null) !== CanonicalJson::encode($before['firmware']) || $state['pools_hash'] !== $before['pools_hash'] || $state['settings_hash'] !== $before['settings_hash']) {
                    throw new WorkflowFailure('readback_mismatch');
                }
                TransitionReadback::assertReady($this->readiness($state));
                if (DB::table('target_evidence')->where('manifest_id', $this->manifest->id)->where('phase', 'firmware_effect')->where('document->stage', $stage)->exists()) {
                    throw new WorkflowFailure('changed_plan');
                }
                $request = $this->plan['request'];
                $vendor = null;
                if (in_array($stage, ['restore_stock', 'install_destination'], true)) {
                    $adapter = $stage === 'restore_stock' ? new BraiinsAdapter(fn () => now()->getTimestampMs()) : new HashcoreAdapter(fn () => now()->getTimestampMs());
                    $observation = array_intersect_key($before, array_flip(['identity', 'firmware', 'pools_hash', 'settings_hash', 'evidence']));
                    $invocation = $adapter->plan($this->document, $this->plan, $observation);
                    $this->record(['schema_version' => VendorAdapter::SCHEMA, 'stage' => $stage, 'tool_version' => $adapter->tool()['version'], 'tool_sha256' => $adapter->tool()['sha256'], 'arguments' => $invocation], 'firmware_diagnostic');
                    $vendor = $adapter->execute($this->document, $this->plan, $observation, app(VendorReplay::class), fn () => $this->guard(), $cancelled, $deadlineMs);
                    $effect = ! $vendor['no_effect'];
                    $this->record($vendor, 'firmware_vendor');
                    if ($vendor['state'] !== 'verified') {
                        // Commit failed-tool diagnostics before propagating dispatch uncertainty.
                        $vendorFailure = new WorkflowFailure($vendor['code'], noEffect: $vendor['no_effect']);

                        return;
                    }
                    $state['firmware'] = $vendor['readback']['firmware'];
                    $state['identity'] = $vendor['readback']['identity'];
                } elseif ($stage === 'pool_replace') {
                    TargetManifest::payload('pool_replace', $request['configuration']['pools']);
                    $state['encrypted_pools'] = Crypt::encryptString(CanonicalJson::encode($request['configuration']['pools']));
                    $state['pools_hash'] = TargetManifest::payloadHash($request['configuration']['pools'], (string) config('app.key'));
                } else {
                    TargetManifest::payload('settings_apply', $request['configuration']['settings']);
                    $state['settings'] = $request['configuration']['settings'];
                    $state['settings_hash'] = TargetManifest::payloadHash($state['settings'], (string) config('app.key'));
                }
                try {
                    DB::transaction(function () use ($state, $stage, $deadlineMs, $cancelled, &$effect): void {
                        $this->checkpoint(min($deadlineMs, $this->document['expires_at_ms']), $cancelled);
                        $effect = true;
                        DB::table('replay_target_states')->where('workflow_id', $this->document['workflow_id'])->update(['state' => CanonicalJson::encode($state)]);
                        $this->record(['schema_version' => FirmwarePlan::VERSION, 'stage' => $stage, 'driver_version' => FirmwarePlan::DRIVER, 'plan_hash' => $this->document['payload_hash']], 'firmware_effect');
                    });
                } catch (Throwable $failure) {
                    if ($vendor === null) {
                        throw $failure;
                    }
                    $vendorFailure = $failure;
                }
            }, allowPostStageLoss: true);
            if ($vendorFailure !== null) {
                throw $vendorFailure;
            }
        } catch (Throwable $failure) {
            throw new WorkflowFailure($failure->getMessage(), previous: $failure, noEffect: ! $effect);
        }
    }

    public function record(array $event, string $phase = 'firmware_stage'): void
    {
        if (! in_array($phase, ['firmware_stage', 'firmware_effect', 'firmware_result', 'firmware_verification', 'firmware_reconciliation', 'firmware_stage_failure', 'firmware_readback', 'firmware_audit', 'firmware_vendor', 'firmware_diagnostic', 'firmware_catalog'], true)) {
            throw new WorkflowFailure('malformed_result');
        }
        if ($phase === 'firmware_vendor') {
            $event = $this->vendorArtifacts($event);
        }
        $body = CanonicalJson::encode(TransitionEvidence::redact($event));
        DB::table('target_evidence')->insert(['id' => (string) Str::ulid(), 'manifest_id' => $this->manifest->id, 'phase' => $phase, 'document' => $body, 'content_hash' => hash('sha256', $body), 'recorded_at' => now()->format('Y-m-d H:i:s.v')]);
    }

    public function recordAudit(array $event, string $phase): void
    {
        $this->record($event, $phase);
    }

    /** @param array<string, mixed> $event
     * @return array<string, mixed>
     */
    private function vendorArtifacts(array $event): array
    {
        $references = [];
        foreach ($event['artifacts'] ?? [] as $artifact) {
            $stream = $artifact['stream'] ?? null;
            $content = $artifact['content'] ?? null;
            if (! in_array($stream, ['stdout', 'stderr'], true) || ! is_string($content) || ! hash_equals(hash('sha256', $content), $artifact['sha256'] ?? '') || ($artifact['source_class'] ?? null) !== 'synthetic' || ! in_array($artifact['parser_version'] ?? null, ['synthetic-hashcore-adapter-1.0', 'synthetic-braiins-adapter-1.0'], true)) {
                throw new WorkflowFailure('malformed_result');
            }
            $safe = in_array($content, ['', 'synthetic: success', 'synthetic: failure', 'synthetic: interrupted', 'synthetic: timeout', 'synthetic: ambiguous'], true) ? $content : '[redacted]';
            $id = (string) Str::ulid();
            $body = CanonicalJson::encode(['schema_version' => 'firmware-tool-stream-1.0', 'stream' => $stream, 'content' => $safe, 'parser_version' => $artifact['parser_version'], 'source_class' => 'synthetic', 'policy' => TransitionEvidence::policy()]);
            $hash = hash('sha256', $body);
            DB::table('target_read_artifacts')->insert(['id' => $id, 'workflow_id' => $this->manifest->workflow_id, 'correlation_id' => (string) Str::uuid(), 'operation' => 'firmware_'.$stream, 'document' => $body, 'content_hash' => $hash, 'recorded_at' => now()->format('Y-m-d H:i:s.v')]);
            $reference = ['ref' => 'target-read-artifacts/'.$id, 'sha256' => $hash, 'source_class' => 'synthetic', 'parser_version' => $artifact['parser_version']];
            FirmwarePlan::evidence($reference);
            $references[] = $reference;
            $event[$stream.'_ref'] = $reference;
        }
        $event['artifacts'] = $references;

        return $event;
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
