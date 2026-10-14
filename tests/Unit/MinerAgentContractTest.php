<?php

namespace Tests\Unit;

use App\Infrastructure\MinerAgent\Client;
use App\Infrastructure\MinerAgent\Contract;
use App\Infrastructure\MinerAgent\Failure;
use App\Infrastructure\MinerAgent\ReplayAgent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MinerAgentContractTest extends TestCase
{
    private const ID = '12345678-1234-4234-8234-123456789abc';

    private function agent(?\Closure $clock = null, ?\Closure $cancel = null, ?\Closure $log = null): ReplayAgent
    {
        return new ReplayAgent(dirname(__DIR__).'/fixtures/s21/healthy-pass.json', str_repeat('x', 32), $clock ?? fn () => 1000000, $cancel, $log);
    }

    private function request(string $operation = 'telemetry'): array
    {
        return ['api_version' => '1.0', 'correlation_id' => self::ID, 'operation' => $operation,
            'target' => in_array($operation, ['health', 'capabilities']) ? null : 's21/healthy-pass',
            'deadline_ms' => 1005000, 'timeout_ms' => 5000, 'cancelled' => false,
            'replay_time_ms' => 366000, 'max_age_ms' => 30000];
    }

    private function response(array $request, ?ReplayAgent $agent = null, ?string $authorization = null): array
    {
        return json_decode(($agent ?? $this->agent())->handle(json_encode($request), $authorization ?? 'Bearer '.str_repeat('x', 32)), true, flags: JSON_THROW_ON_ERROR);
    }

    private function client(\Closure $transport, ?\Closure $clock = null): Client
    {
        return new Client($transport, str_repeat('x', 32), $clock ?? fn () => 1000000);
    }

    #[DataProvider('operations')]
    public function test_same_contract_is_used_by_agent_and_client(string $operation): void
    {
        $agent = $this->agent();
        $client = $this->client(fn ($json, $authorization, $timeout) => $agent->handle($json, $authorization));
        $result = $client->read($operation, $this->request($operation)['target'], self::ID);
        $this->assertNull($result['error']);
        $this->assertTrue($result['replayed']);
        $this->assertSame(self::ID, $result['correlation_id']);
        $this->assertSame($operation, $result['operation']);
        if (! in_array($operation, ['health', 'capabilities'])) {
            $this->assertSame(366000, $result['observed_at_ms']);
            $this->assertSame('synthetic', $result['artifact']['source_class']);
            $this->assertSame('synthetic-observation-s21-1', $result['artifact']['ref']);
        }
    }

    public static function operations(): array
    {
        return array_map(fn ($operation) => [$operation], ['health', 'capabilities', 'observation', 'telemetry', 'pools', 'runtime_status']);
    }

    public function test_transport_cancellation_is_not_reclassified_when_the_signal_clears(): void
    {
        $polls = 0;
        $cancelled = function () use (&$polls): bool {
            return ++$polls === 2;
        };
        $transport = function ($json) use ($cancelled): string {
            $request = Contract::decode($json, 32768, 'invalid_request');
            Contract::checkpoint($request, 1000000, $cancelled());

            throw new \LogicException('The cancelled transport must stop before reading.');
        };
        $client = new Client($transport, str_repeat('x', 32), fn () => 1000000, Contract::TARGET_VERSION);
        $this->expectException(Failure::class);
        $this->expectExceptionMessage('cancelled');
        $client->read('observation', '01ARZ3NDEKTSV4RRFFQ69G5FAV', self::ID, cancelled: $cancelled);
    }

    public function test_targeted_client_preserves_legacy_service_version_rejection(): void
    {
        $agent = $this->agent();
        $client = new Client(fn ($json, $authorization, $timeout) => $agent->handle($json, $authorization), str_repeat('x', 32), fn () => 1000000, Contract::TARGET_VERSION);
        $this->expectException(Failure::class);
        $this->expectExceptionMessage('unsupported_version');
        $client->read('observation', '01ARZ3NDEKTSV4RRFFQ69G5FAV', self::ID);
    }

    public function test_targeted_client_rejects_other_legacy_errors(): void
    {
        $request = array_replace($this->request(), ['api_version' => Contract::TARGET_VERSION, 'target' => '01ARZ3NDEKTSV4RRFFQ69G5FAV']);
        $response = $this->response($request);
        $response['error']['code'] = 'timeout';
        $response['error']['retryable'] = true;
        $this->expectException(Failure::class);
        $this->expectExceptionMessage('malformed_result');
        Contract::response(json_encode($response), $request);
    }

    public function test_raw_evidence_is_hashed_and_false_is_preserved(): void
    {
        $response = $this->response($this->request());
        $fixture = json_decode(file_get_contents(dirname(__DIR__).'/fixtures/s21/healthy-pass.json'), true);
        $raw = $fixture['replayInputs']['rawArtifacts'][0];
        $this->assertSame($raw['sha256'], $response['artifact']['sha256']);
        $this->assertSame(hash('sha256', Contract::canonicalJson($raw['payload'])), $response['artifact']['sha256']);
        $this->assertSame(193, $response['data']['hashrate_ths']);
        $this->assertNull($this->response($this->request('runtime_status'))['data']['paused']);
        Contract::data('runtime_status', ['mining' => false, 'paused' => false]);
        $this->assertSame(0, $response['data']['shares']['rejected']);
    }

    #[DataProvider('badRequests')]
    public function test_unsafe_requests_fail_closed(array $changes, string $code): void
    {
        $response = $this->response(array_replace($this->request(), $changes));
        $this->assertSame($code, $response['error']['code']);
        $this->assertNull($response['data']);
        $this->assertNull($response['artifact']);
    }

    public static function badRequests(): array
    {
        return [
            [['api_version' => '2.0'], 'unsupported_version'],
            [['operation' => 'pause'], 'unsupported_operation'],
            [['operation' => 'set_pools'], 'unsupported_operation'],
            [['operation' => 'exec'], 'unsupported_operation'],
            [['command' => 'id'], 'invalid_request'],
            [['target' => '192.0.2.0/24'], 'unsupported_target'],
            [['target' => ['192.0.2.40', '192.0.2.41']], 'unsupported_target'],
            [['target' => '../private'], 'unsupported_target'],
            [['timeout_ms' => 5001], 'invalid_request'],
            [['timeout_ms' => '5000'], 'invalid_request'],
            [['deadline_ms' => 1005001], 'invalid_request'],
            [['deadline_ms' => 1000000], 'timeout'],
            [['cancelled' => true], 'cancelled'],
            [['cancelled' => 'false'], 'invalid_request'],
            [['replay_time_ms' => 400000], 'stale_data'],
            [['replay_time_ms' => 300000], 'stale_data'],
            [['correlation_id' => "secret\nlog injection"], 'invalid_request'],
        ];
    }

    public function test_authentication_precedes_parsing_and_errors_and_logs_exclude_inputs(): void
    {
        $logs = [];
        $agent = $this->agent(log: function ($record) use (&$logs) {
            $logs[] = $record;
        });
        $secret = 'private-credential-that-must-never-appear';
        $response = $agent->handle($secret, 'Bearer '.$secret);
        $this->assertSame('unauthenticated', json_decode($response, true)['error']['code']);
        $this->assertStringNotContainsString($secret, $response.json_encode($logs));
        $this->assertSame(['correlation_id', 'operation', 'code', 'replayed'], array_keys($logs[0]));
        $pools = $this->response($this->request('pools'));
        $this->assertSame('[redacted]', $pools['data']['pools'][0]['worker']);
        $this->assertStringNotContainsString('credentialRef', json_encode($pools));
    }

    public function test_invalid_json_and_oversized_body_are_bounded(): void
    {
        foreach (['{', 'null', '[]', str_repeat('a', 32769)] as $body) {
            $response = json_decode($this->agent()->handle($body, 'Bearer '.str_repeat('x', 32)), true);
            $this->assertSame('invalid_request', $response['error']['code']);
        }
    }

    public function test_deadline_and_cancellation_are_checked_after_replay(): void
    {
        $calls = 0;
        $agent = $this->agent(clock: function () use (&$calls) {
            return ++$calls > 1 ? 1005000 : 1000000;
        });
        $this->assertSame('timeout', $this->response($this->request(), $agent)['error']['code']);
        $calls = 0;
        $agent = $this->agent(cancel: function () use (&$calls) {
            return ++$calls > 1;
        });
        $this->assertSame('cancelled', $this->response($this->request(), $agent)['error']['code']);
    }

    #[DataProvider('badResponses')]
    public function test_client_rejects_malformed_uncorrelated_and_secret_results(\Closure $mutate): void
    {
        $response = $mutate($this->response($this->request()));
        $client = $this->client(fn () => is_string($response) ? $response : json_encode($response));
        $this->expectException(Failure::class);
        $this->expectExceptionMessage('malformed_result');
        $client->read('telemetry', 's21/healthy-pass', self::ID);
    }

    public static function badResponses(): array
    {
        return [
            [fn ($r) => '{'],
            [fn ($r) => str_repeat('a', 65537)],
            [fn ($r) => array_replace($r, ['correlation_id' => '12345678-1234-4234-8234-123456789abd'])],
            [fn ($r) => array_replace($r, ['operation' => 'observation'])],
            [fn ($r) => array_replace($r, ['replayed' => false])],
            [fn ($r) => array_replace($r, ['api_version' => '2.0'])],
            [fn ($r) => array_replace($r, ['password' => 'private'])],
            [function ($r) {
                $r['data']['hashrate_ths'] = '193';

                return $r;
            }],
            [function ($r) {
                $r['data']['shares']['password'] = 'private';

                return $r;
            }],
            [function ($r) {
                $r['artifact']['ref'] = 'https://private.invalid/token';

                return $r;
            }],
            [function ($r) {
                $r['artifact']['sha256'] = 'bad';

                return $r;
            }],
        ];
    }

    public function test_client_enforces_timeout_cancellation_staleness_and_redacted_transport_errors(): void
    {
        foreach (['timeout', 'cancelled', 'stale_data', 'transport_error'] as $code) {
            $calls = 0;
            $response = $this->response($this->request());
            if ($code === 'stale_data') {
                $response['observed_at_ms'] = 1;
            }
            $client = $this->client(function () use ($code, $response) {
                if ($code === 'transport_error') {
                    throw new \RuntimeException('private token in transport');
                }

                return json_encode($response);
            }, function () use (&$calls, $code) {
                return ++$calls > 1 && $code === 'timeout' ? 1005000 : 1000000;
            });
            $cancelCalls = 0;
            try {
                $client->read('telemetry', 's21/healthy-pass', self::ID, cancelled: function () use (&$cancelCalls, $code) {
                    return ++$cancelCalls > 1 && $code === 'cancelled';
                });
                $this->fail('Expected '.$code);
            } catch (Failure $failure) {
                $this->assertSame($code, $failure->getMessage());
                $this->assertNull($failure->getPrevious());
            }
        }
    }

    public function test_cancelled_client_never_dispatches_and_capabilities_do_not_advertise_mutations(): void
    {
        $client = $this->client(function () {
            $this->fail('Cancelled request dispatched');
        });
        try {
            $client->read('telemetry', 's21/healthy-pass', self::ID, cancelled: fn () => true);
            $this->fail('Expected cancellation');
        } catch (Failure $failure) {
            $this->assertSame('cancelled', $failure->getMessage());
        }
        $this->assertSame(array_column(self::operations(), 0), $this->response($this->request('capabilities'))['data']['operations']);
    }

    public function test_missing_or_modified_replay_source_never_returns_evidence(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'agent-corrupt-');
        file_put_contents($file, '{"password":"private"}');
        try {
            foreach ([$file, $file.'-missing'] as $path) {
                $agent = new ReplayAgent($path, str_repeat('x', 32), fn () => 1000000);
                $response = $this->response($this->request(), $agent);
                $this->assertSame('malformed_result', $response['error']['code']);
                $this->assertNull($response['artifact']);
                $this->assertStringNotContainsString('private', json_encode($response));
            }
        } finally {
            unlink($file);
        }
    }

    public function test_client_classifies_authentication_denial_without_echoed_request(): void
    {
        $agent = new ReplayAgent(dirname(__DIR__).'/fixtures/s21/healthy-pass.json', str_repeat('y', 32), fn () => 1000000);
        $client = $this->client(fn ($json, $authorization) => $agent->handle($json, $authorization));
        $this->expectException(Failure::class);
        $this->expectExceptionMessage('unauthenticated');
        $client->read('health', null, self::ID);
    }

    public function test_response_object_key_order_does_not_change_contract(): void
    {
        $response = $this->response($this->request());
        $response['artifact'] = array_reverse($response['artifact'], true);
        $client = $this->client(fn () => json_encode(array_reverse($response, true)));
        $this->assertSame(193, $client->read('telemetry', 's21/healthy-pass', self::ID)['data']['hashrate_ths']);
    }
}
