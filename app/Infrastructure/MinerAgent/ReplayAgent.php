<?php

namespace App\Infrastructure\MinerAgent;

use Closure;

final class ReplayAgent
{
    public function __construct(private string $fixturePath, private string $credential, private Closure $clock, private ?Closure $cancelled = null, private ?Closure $log = null) {}

    public function handle(string $json, string $authorization): string
    {
        $request = [];
        $data = null;
        $artifact = null;
        $observedAt = null;
        $error = null;
        try {
            if (strlen($this->credential) < 32 || ! hash_equals('Bearer '.$this->credential, $authorization)) {
                throw new Failure('unauthenticated');
            }
            $request = Contract::decode($json, 32768, 'invalid_request');
            $now = ($this->clock)();
            Contract::request($request, $now);
            if (($request['api_version'] ?? null) !== Contract::VERSION) {
                throw new Failure('unsupported_version');
            }
            Contract::checkpoint($request, $now, $this->cancelled !== null && ($this->cancelled)());
            $operation = $request['operation'];
            if ($operation === 'health') {
                $data = ['status' => 'ok'];
            } elseif ($operation === 'capabilities') {
                $data = ['operations' => Contract::OPERATIONS, 'max_timeout_ms' => 5000];
            } else {
                $raw = $this->raw();
                $payload = $raw['payload'];
                $observedAt = 366000;
                if ($payload['observedAt'] !== '+366s' || $request['replay_time_ms'] < $observedAt || $request['max_age_ms'] < $request['replay_time_ms'] - $observedAt) {
                    throw new Failure('stale_data');
                }
                $identity = $payload['identity'];
                $status = $payload['minerStatus'];
                $data = match ($operation) {
                    'observation' => ['model' => $identity['model'] ?? null, 'mac_address' => $identity['macAddress'] ?? null, 'serial_number' => $identity['serialNumber'] ?? null, 'controller_id' => $identity['controllerId'] ?? null],
                    'telemetry' => ['hashrate_ths' => $status['hashrate']['instant_ths'] ?? null, 'power_w' => $status['power_w'] ?? null, 'temperature_c' => $status['temperature_c'] ?? null, 'boards' => $status['boards'] ?? [], 'shares' => ['accepted' => $status['shares']['accepted'] ?? null, 'rejected' => $status['shares']['rejected'] ?? null]],
                    'pools' => ['pools' => [['url' => $status['pool']['url'], 'worker' => '[redacted]']]],
                    'runtime_status' => ['mining' => $status['mining'] ?? null, 'paused' => $status['isPaused'] ?? null],
                };
                $artifact = Contract::artifact();
            }
            Contract::data($operation, $data);
            Contract::checkpoint($request, ($this->clock)(), $this->cancelled !== null && ($this->cancelled)());
        } catch (\Throwable $failure) {
            $code = $failure instanceof Failure && in_array($failure->getMessage(), Contract::ERRORS, true) ? $failure->getMessage() : 'malformed_result';
            $error = ['code' => $code, 'retryable' => in_array($code, ['timeout', 'transport_error'], true)];
            $data = $artifact = $observedAt = null;
        }
        $correlation = Contract::correlation($request['correlation_id'] ?? null) ? $request['correlation_id'] : null;
        $operation = in_array($request['operation'] ?? null, Contract::OPERATIONS, true) ? $request['operation'] : null;
        if ($this->log !== null) {
            ($this->log)(['correlation_id' => $correlation, 'operation' => $operation, 'code' => $error['code'] ?? 'ok', 'replayed' => true]);
        }

        return json_encode(['api_version' => Contract::VERSION, 'agent_version' => Contract::AGENT_VERSION, 'correlation_id' => $correlation, 'operation' => $operation, 'replayed' => true, 'data' => $data, 'artifact' => $artifact, 'observed_at_ms' => $observedAt, 'error' => $error], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /** @return array<string, mixed> */
    private function raw(): array
    {
        $json = @file_get_contents($this->fixturePath, length: 1048577);
        if ($json === false || strlen($json) > 1048576) {
            throw new Failure('malformed_result');
        }
        $fixture = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        $hash = $fixture['sourceHash'] ?? null;
        unset($fixture['sourceHash']);
        if ($hash !== Contract::FIXTURE_HASH || hash('sha256', Contract::canonicalJson($fixture)) !== $hash || $fixture['sourceClass'] !== 'synthetic') {
            throw new Failure('malformed_result');
        }
        foreach ($fixture['replayInputs']['rawArtifacts'] as $raw) {
            if ($raw['ref'] === Contract::RAW_REF && $raw['sha256'] === Contract::RAW_HASH && hash('sha256', Contract::canonicalJson($raw['payload'])) === $raw['sha256']) {
                return $raw;
            }
        }
        throw new Failure('malformed_result');
    }
}
