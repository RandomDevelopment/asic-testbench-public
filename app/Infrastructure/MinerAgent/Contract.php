<?php

namespace App\Infrastructure\MinerAgent;

use App\Domain\CanonicalJson;

final class Contract
{
    public const VERSION = '1.0';

    public const TARGET_VERSION = '1.1';

    public const TARGET_AGENT_VERSION = 'replay-target-1.0';

    public const AGENT_VERSION = 'replay-1.0.0';

    public const OPERATIONS = ['health', 'capabilities', 'observation', 'telemetry', 'pools', 'runtime_status'];

    public const ERRORS = ['unauthenticated', 'invalid_request', 'unsupported_version', 'unsupported_operation', 'unsupported_target', 'timeout', 'cancelled', 'stale_data', 'malformed_result', 'transport_error'];

    public const FIXTURE = 's21/healthy-pass';

    public const FIXTURE_HASH = '39c3bd26cfce7fa27d15900c6a3d52a462a658cb266fb11368540c319ea6699e';

    public const RAW_REF = 'synthetic-observation-s21-1';

    public const RAW_HASH = 'bdeeea8c7e743665e49ccfe1bf5a75d056fed93832ccd2ee370976f473e68dcc';

    /** @return array<string, mixed> */
    public static function decode(string $json, int $limit, string $code): array
    {
        if (strlen($json) > $limit) {
            throw new Failure($code);
        }
        try {
            $value = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new Failure($code);
        }
        if (! is_array($value) || array_is_list($value)) {
            throw new Failure($code);
        }

        return $value;
    }

    public static function correlation(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/D', $value) === 1;
    }

    /** @param array<string, mixed> $request */
    public static function request(array $request, int $now): void
    {
        self::keys($request, ['api_version', 'correlation_id', 'operation', 'target', 'deadline_ms', 'timeout_ms', 'cancelled', 'replay_time_ms', 'max_age_ms'], 'invalid_request');
        if (! self::correlation($request['correlation_id']) || ! is_bool($request['cancelled']) || ! is_int($request['timeout_ms']) || $request['timeout_ms'] < 1 || $request['timeout_ms'] > 5000 || ! is_int($request['deadline_ms']) || ! is_int($request['replay_time_ms']) || $request['replay_time_ms'] < 0 || ($request['api_version'] !== self::TARGET_VERSION && $request['replay_time_ms'] > 3600000) || ! is_int($request['max_age_ms']) || $request['max_age_ms'] < 0 || $request['max_age_ms'] > 30000 || $request['deadline_ms'] > $now + $request['timeout_ms']) {
            throw new Failure('invalid_request');
        }
        if (! in_array($request['api_version'], [self::VERSION, self::TARGET_VERSION], true)) {
            throw new Failure('unsupported_version');
        }
        if ($request['api_version'] === self::TARGET_VERSION) {
            if (! in_array($request['operation'], ['observation', 'runtime_status'], true)) {
                throw new Failure('unsupported_operation');
            }
            if (! is_string($request['target']) || ! preg_match('/^[0-7][0-9A-HJKMNP-TV-Z]{25}$/D', $request['target'])) {
                throw new Failure('unsupported_target');
            }

            return;
        }
        if (! in_array($request['operation'], self::OPERATIONS, true)) {
            throw new Failure('unsupported_operation');
        }
        $target = in_array($request['operation'], ['health', 'capabilities'], true) ? null : self::FIXTURE;
        if ($request['target'] !== $target) {
            throw new Failure('unsupported_target');
        }
    }

    /** @param array<string, mixed> $request */
    public static function checkpoint(array $request, int $now, bool $cancelled): void
    {
        if ($request['cancelled'] || $cancelled) {
            throw new Failure('cancelled');
        }
        if ($now >= $request['deadline_ms']) {
            throw new Failure('timeout');
        }
    }

    /** @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public static function response(string $json, array $request, ?int $receivedAtMs = null): array
    {
        $response = self::decode($json, 65536, 'malformed_result');
        $targeted = ($request['api_version'] ?? self::VERSION) === self::TARGET_VERSION;
        self::keys($response, ['api_version', 'agent_version', 'correlation_id', 'operation', 'replayed', 'data', 'artifact', 'observed_at_ms', 'error']);
        $authenticationDenied = is_array($response['error']) && ($response['error']['code'] ?? null) === 'unauthenticated' && ($response['error']['retryable'] ?? null) === false && $response['correlation_id'] === null && $response['operation'] === null;
        $legacyVersionRejection = $targeted && $response['api_version'] === self::VERSION && $response['agent_version'] === self::AGENT_VERSION && is_array($response['error']) && ($response['error']['code'] ?? null) === 'unsupported_version' && ($response['error']['retryable'] ?? null) === false;
        if ((! $legacyVersionRejection && ($response['api_version'] !== ($targeted ? self::TARGET_VERSION : self::VERSION) || $response['agent_version'] !== ($targeted ? self::TARGET_AGENT_VERSION : self::AGENT_VERSION))) || (! $authenticationDenied && ($response['correlation_id'] !== $request['correlation_id'] || $response['operation'] !== $request['operation'])) || $response['replayed'] !== true) {
            throw new Failure('malformed_result');
        }
        if ($response['error'] !== null) {
            if (! is_array($response['error'])) {
                throw new Failure('malformed_result');
            }
            self::keys($response['error'], ['code', 'retryable']);
            if (! in_array($response['error']['code'], self::ERRORS, true) || $response['error']['retryable'] !== in_array($response['error']['code'], ['timeout', 'transport_error'], true) || $response['data'] !== null || $response['artifact'] !== null || $response['observed_at_ms'] !== null) {
                throw new Failure('malformed_result');
            }
            throw new Failure($response['error']['code']);
        }
        self::data($request['operation'], $response['data'], $targeted);
        if ($targeted) {
            if (! is_array($response['artifact']) || ! is_int($response['observed_at_ms'])) {
                throw new Failure('malformed_result');
            }
            self::keys($response['artifact'], ['ref', 'sha256', 'source_class', 'parser_version']);
            $artifact = $response['artifact'];
            if (! is_string($artifact['ref']) || ! preg_match('#^target-read-artifacts/[0-7][0-9A-HJKMNP-TV-Z]{25}$#D', $artifact['ref']) || $artifact['source_class'] !== 'synthetic' || $artifact['parser_version'] !== 'replay-target-read-1.0' || ! is_string($artifact['sha256']) || ! hash_equals(hash('sha256', self::canonicalJson($response['data'])), $artifact['sha256'])) {
                throw new Failure('malformed_result');
            }
            if ($response['observed_at_ms'] > min($request['deadline_ms'], $receivedAtMs ?? $request['replay_time_ms']) || $request['max_age_ms'] < $request['replay_time_ms'] - $response['observed_at_ms']) {
                throw new Failure('stale_data');
            }

            return $response;
        }
        if (in_array($request['operation'], ['health', 'capabilities'], true)) {
            if ($response['observed_at_ms'] !== null || $response['artifact'] !== null) {
                throw new Failure('malformed_result');
            }
        } else {
            if (! is_array($response['artifact']) || ! is_int($response['observed_at_ms'])) {
                throw new Failure('malformed_result');
            }
            self::keys($response['artifact'], array_keys(self::artifact()));
            foreach (self::artifact() as $key => $value) {
                if ($response['artifact'][$key] !== $value) {
                    throw new Failure('malformed_result');
                }
            }
            if ($response['observed_at_ms'] > $request['replay_time_ms'] || $request['max_age_ms'] < $request['replay_time_ms'] - $response['observed_at_ms']) {
                throw new Failure('stale_data');
            }
        }

        return $response;
    }

    /** @return array<string, string> */
    public static function artifact(): array
    {
        return ['fixture' => self::FIXTURE, 'fixture_sha256' => self::FIXTURE_HASH, 'ref' => self::RAW_REF, 'sha256' => self::RAW_HASH, 'source_class' => 'synthetic', 'parser_version' => 'miner-replay-1.0.0'];
    }

    /** @param array<mixed> $value
     * @param  list<string>  $keys
     */
    private static function keys(array $value, array $keys, string $code = 'malformed_result'): void
    {
        $actual = array_keys($value);
        sort($actual);
        sort($keys);
        if ($actual !== $keys) {
            throw new Failure($code);
        }
    }

    public static function data(string $operation, mixed $data, bool $targeted = false): void
    {
        if (! is_array($data)) {
            throw new Failure('malformed_result');
        }
        $fields = match ($operation) {
            'health' => ['status' => 'status'],
            'capabilities' => ['operations' => 'operations', 'max_timeout_ms' => 'timeout'],
            'observation' => ['model' => 'text', 'mac_address' => 'text', 'serial_number' => 'text', 'controller_id' => 'text'],
            'telemetry' => ['hashrate_ths' => 'number', 'power_w' => 'number', 'temperature_c' => 'number', 'boards' => 'boards', 'shares' => 'shares'],
            'pools' => ['pools' => 'pools'],
            'runtime_status' => ['mining' => 'boolean', 'paused' => 'boolean'],
            default => throw new Failure('unsupported_operation'),
        };
        if ($targeted && $operation === 'observation') {
            foreach (['serial_number', 'controller_id'] as $field) {
                $fields[$field] = 'identity';
            }
            $fields['model'] = 'model';
            $fields += ['ip_address' => 'text', 'firmware_family' => 'text', 'firmware_version' => 'text', 'pools_hash' => 'hash', 'settings_hash' => 'hash'];
        }
        self::shape($data, $fields);
    }

    /** @param array<string, mixed> $data
     * @param  array<string, string>  $fields
     */
    private static function shape(array $data, array $fields): void
    {
        self::keys($data, array_keys($fields));
        foreach ($fields as $field => $type) {
            $value = $data[$field];
            $valid = match ($type) {
                'text' => $value === null || (is_string($value) && preg_match('/^[a-zA-Z0-9._-]{1,80}$/D', $value) === 1),
                'identity' => $value === null || (is_string($value) && preg_match('/^[a-zA-Z0-9:._-]{1,80}$/D', $value) === 1),
                'model' => $value === null || (is_string($value) && preg_match('/^[^\x00-\x1f\x7f]{1,255}$/uD', $value) === 1),
                'number' => $value === null || ((is_int($value) || is_float($value)) && is_finite((float) $value) && abs($value) <= 1000000),
                'integer' => $value === null || (is_int($value) && $value >= 0 && $value <= 1000000),
                'boolean' => $value === null || is_bool($value),
                'status' => $value === 'ok',
                'operations' => $value === self::OPERATIONS,
                'timeout' => $value === 5000,
                'worker' => $value === '[redacted]',
                'hash' => is_string($value) && preg_match('/^[a-f0-9]{64}$/D', $value) === 1,
                'url' => $value === 'stratum+tcp://synthetic-pool.invalid:3333',
                'rpm', 'boards', 'pools' => is_array($value) && array_is_list($value) && count($value) <= 16,
                'shares' => is_array($value),
                default => false,
            };
            if (! $valid) {
                throw new Failure('malformed_result');
            }
            if ($type === 'shares') {
                self::shape($value, ['accepted' => 'integer', 'rejected' => 'integer']);
            }
            if (in_array($type, ['boards', 'pools', 'rpm'], true)) {
                foreach ($value as $item) {
                    if ($type === 'rpm') {
                        if (! is_int($item) || $item < 0 || $item > 100000) {
                            throw new Failure('malformed_result');
                        }
                    } else {
                        if (! is_array($item)) {
                            throw new Failure('malformed_result');
                        }
                        self::shape($item, $type === 'boards'
                            ? ['chain' => 'integer', 'asic_count' => 'integer', 'chip_temp_c' => 'number', 'pcb_temp_c' => 'number', 'fan_rpm' => 'rpm']
                            : ['url' => 'url', 'worker' => 'worker']);
                    }
                }
            }
        }
    }

    public static function canonicalJson(mixed $value): string
    {
        return CanonicalJson::encode($value);
    }
}
