<?php

namespace Tests\Unit;

use App\Domain\TargetManifest;
use App\Domain\WorkflowFailure;
use App\Infrastructure\MinerAgent\Client;
use App\Infrastructure\MinerAgent\Contract;
use App\Infrastructure\MinerAgent\Failure;
use App\Infrastructure\MinerAgent\ReplayMutations;
use PHPUnit\Framework\TestCase;

class TargetManifestTest extends TestCase
{
    public function test_adapter_manifest_rejection_proves_no_effect(): void
    {
        try {
            (new ReplayMutations)->mutate((object) ['document' => '{}'], [], fn () => false, 1000);
            $this->fail('An invalid manifest reached a write.');
        } catch (WorkflowFailure $failure) {
            $this->assertSame('invalid_manifest', $failure->getMessage());
            $this->assertTrue($failure->noEffect);
        }
    }

    public function test_targeted_observations_preserve_legacy_model_labels(): void
    {
        $data = ['model' => 'Antminer S21 Pro', 'mac_address' => '020000000001', 'serial_number' => 'synthetic-serial', 'controller_id' => 'synthetic-controller', 'ip_address' => '192.0.2.1', 'firmware_family' => 'vnish', 'firmware_version' => 'synthetic-1.0', 'pools_hash' => str_repeat('0', 64), 'settings_hash' => str_repeat('1', 64)];
        Contract::data('observation', $data, true);
        TargetManifest::assertMatches($data, $data);
        $this->expectException(WorkflowFailure::class);
        TargetManifest::assertMatches($data, array_replace($data, ['model' => 'Antminer S21']));
    }

    public function test_targeted_observations_reject_malformed_legacy_labels(): void
    {
        $data = ['model' => 'S21', 'mac_address' => '020000000001', 'serial_number' => 'synthetic-serial', 'controller_id' => 'synthetic-controller', 'ip_address' => '192.0.2.1', 'firmware_family' => 'vnish', 'firmware_version' => 'synthetic-1.0', 'pools_hash' => str_repeat('0', 64), 'settings_hash' => str_repeat('1', 64)];
        foreach (["S21\ninvalid", str_repeat('x', 256), "\xff", ''] as $model) {
            try {
                Contract::data('observation', array_replace($data, ['model' => $model]), true);
                $this->fail('Malformed legacy model accepted');
            } catch (Failure) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_targeted_observations_accept_the_domain_identifier_grammar(): void
    {
        $data = ['model' => 'S21:synthetic', 'mac_address' => '020000000001', 'serial_number' => 'synthetic:serial', 'controller_id' => 'synthetic:controller', 'ip_address' => '192.0.2.1', 'firmware_family' => 'vnish', 'firmware_version' => 'synthetic-1.0', 'pools_hash' => str_repeat('0', 64), 'settings_hash' => str_repeat('1', 64)];
        Contract::data('observation', $data, true);
        $this->addToAssertionCount(1);
        $this->expectException(Failure::class);
        Contract::data('observation', array_replace($data, ['serial_number' => 'synthetic;command']), true);
    }

    public function test_every_known_identity_field_must_match_and_unknown_sticker_rating_is_irrelevant(): void
    {
        $identity = ['model' => 'S21', 'mac_address' => '02:00:00:00:00:01', 'serial_number' => 'synthetic-serial', 'controller_id' => 'synthetic-controller', 'ip_address' => '192.0.2.1', 'firmware_family' => 'vnish', 'firmware_version' => 'synthetic-1.0'];
        TargetManifest::assertMatches($identity, array_replace($identity, ['mac_address' => '020000000001']));
        foreach (array_keys($identity) as $field) {
            try {
                TargetManifest::assertMatches($identity, array_replace($identity, [$field => null]));
                $this->fail('An unknown required field matched.');
            } catch (WorkflowFailure) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_typed_payloads_preserve_false_and_reject_commands_secrets_and_broad_targets(): void
    {
        TargetManifest::payload('settings_apply', ['ignore_broken_sensors' => false]);
        TargetManifest::payload('pool_replace', []);
        foreach ([['shell', []], ['resume', ['command' => 'private-input']], ['pool_replace', [['url' => 'stratum+tcp://synthetic-pool.invalid:3333', 'worker' => 'synthetic', 'password' => 'prohibited']]], ['settings_apply', ['ignore_broken_sensors' => 'false']]] as [$action, $payload]) {
            try {
                TargetManifest::payload($action, $payload);
                $this->fail('An unsafe mutation payload was accepted.');
            } catch (WorkflowFailure) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_targeted_reads_use_an_explicit_contract_version_and_one_record_reference(): void
    {
        $request = ['api_version' => '1.1', 'correlation_id' => '123e4567-e89b-42d3-a456-426614174000', 'operation' => 'observation', 'target' => '01ARZ3NDEKTSV4RRFFQ69G5FAV', 'deadline_ms' => 2000, 'timeout_ms' => 1000, 'cancelled' => false, 'replay_time_ms' => 1000, 'max_age_ms' => 1000];
        Contract::request($request, 1000);
        $this->addToAssertionCount(1);
        $this->expectException(Failure::class);
        Contract::request(array_replace($request, ['target' => '192.0.2.0/24']), 1000);
    }

    public function test_targeted_readback_rejects_stale_or_tampered_artifacts(): void
    {
        $data = ['mining' => false, 'paused' => true];
        $request = ['api_version' => '1.1', 'operation' => 'runtime_status', 'correlation_id' => '123e4567-e89b-42d3-a456-426614174000', 'deadline_ms' => 2000, 'replay_time_ms' => 1000, 'max_age_ms' => 0];
        $response = ['api_version' => '1.1', 'agent_version' => Contract::TARGET_AGENT_VERSION, 'correlation_id' => $request['correlation_id'], 'operation' => 'runtime_status', 'replayed' => true, 'data' => $data, 'artifact' => ['ref' => 'target-read-artifacts/01ARZ3NDEKTSV4RRFFQ69G5FAV', 'sha256' => hash('sha256', Contract::canonicalJson($data)), 'source_class' => 'synthetic', 'parser_version' => 'replay-target-read-1.0'], 'observed_at_ms' => 1000, 'error' => null];
        $this->assertSame($data, Contract::response(Contract::canonicalJson($response), $request)['data']);
        foreach ([array_replace($response, ['observed_at_ms' => 999]), array_replace($response, ['observed_at_ms' => 1001]), array_replace($response, ['data' => ['mining' => true, 'paused' => false]])] as $invalid) {
            try {
                Contract::response(Contract::canonicalJson($invalid), $request);
                $this->fail('Unverifiable evidence was accepted.');
            } catch (Failure) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_targeted_reads_accept_real_latency_but_reject_evidence_after_receipt(): void
    {
        foreach ([110, 111] as $observed) {
            $clock = 100;
            $client = new Client(function ($json) use (&$clock, $observed) {
                $request = json_decode($json, true);
                $clock = 110;
                $data = ['mining' => false, 'paused' => true];

                return Contract::canonicalJson(['api_version' => '1.1', 'agent_version' => Contract::TARGET_AGENT_VERSION, 'correlation_id' => $request['correlation_id'], 'operation' => 'runtime_status', 'replayed' => true, 'data' => $data, 'artifact' => ['ref' => 'target-read-artifacts/01ARZ3NDEKTSV4RRFFQ69G5FAV', 'sha256' => hash('sha256', Contract::canonicalJson($data)), 'source_class' => 'synthetic', 'parser_version' => 'replay-target-read-1.0'], 'observed_at_ms' => $observed, 'error' => null]);
            }, str_repeat('x', 32), function () use (&$clock) {
                return $clock;
            }, Contract::TARGET_VERSION);
            try {
                $result = $client->read('runtime_status', '01ARZ3NDEKTSV4RRFFQ69G5FAV', '123e4567-e89b-42d3-a456-426614174000', 100);
                $this->assertSame(110, $observed);
                $this->assertFalse($result['data']['mining']);
            } catch (Failure $failure) {
                $this->assertSame(111, $observed);
                $this->assertSame('stale_data', $failure->getMessage());
            }
        }
    }
}
