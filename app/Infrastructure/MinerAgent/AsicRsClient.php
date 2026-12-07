<?php

namespace App\Infrastructure\MinerAgent;

use App\Domain\DestinationDenied;
use App\Domain\DestinationPurpose;
use App\Domain\DiscoveryScope;
use Closure;
use CurlHandle;
use JsonException;
use RuntimeException;

final class AsicRsClient
{
    private const int MAX_DISCOVERY_BYTES = 2097152;

    private const int MAX_RESPONSE_BYTES = 262144;

    public function __construct(private ?Closure $transport = null, private ?string $runId = null) {}

    /** @param list<string> $excluded
     * @return array<string, mixed>
     */
    public function discover(DiscoveryScope $scope, ?int $timeoutMs = null, array $excluded = []): array
    {
        $timeout = max(500, min(30000, $timeoutMs ?? $scope->timeoutMs));
        $now = self::clock();
        $admitted = VnishBenchConfig::admitScope($scope, $now, $now + $timeout, $timeout, self::MAX_DISCOVERY_BYTES);
        if (array_diff($admitted, $excluded) === []) {
            throw new RuntimeException('no_admitted_addresses');
        }

        return $this->request('/discover', [
            'scope' => $scope->input,
            'timeout_ms' => $timeout,
        ] + ($excluded === [] ? [] : ['excluded' => $excluded]), $timeout, self::MAX_DISCOVERY_BYTES);
    }

    /** @return array<string, mixed> */
    public function identify(string $address, int $timeoutMs = 10000): array
    {
        $timeout = max(500, min(30000, $timeoutMs));
        $now = self::clock();
        VnishBenchConfig::admit($address, 'http://'.$address.':80/', DestinationPurpose::MinerRead, 'http', 80, $now, $now + $timeout, $timeout, self::MAX_RESPONSE_BYTES);
        $result = $this->request('/identify', ['address' => $address, 'timeout_ms' => $timeout], $timeout);
        $identity = $result['identity'] ?? null;
        if (! is_array($identity)) {
            throw new RuntimeException('malformed_response');
        }

        return $identity;
    }

    /** @return array<string, mixed> */
    public function telemetry(string $address, int $timeoutMs = 10000): array
    {
        $timeout = max(500, min(30000, $timeoutMs));
        $now = self::clock();
        VnishBenchConfig::admit($address, 'http://'.$address.':80/', DestinationPurpose::MinerRead, 'http', 80, $now, $now + $timeout, $timeout, self::MAX_RESPONSE_BYTES);
        $result = $this->request('/telemetry', ['address' => $address, 'timeout_ms' => $timeout], $timeout);
        $telemetry = $result['telemetry'] ?? null;
        if (! is_array($telemetry)) {
            throw new RuntimeException('malformed_response');
        }

        return $telemetry;
    }

    /** @return list<array<string, mixed>> */
    public function readPools(string $address, int $timeoutMs = 10000): array
    {
        $timeout = max(500, min(30000, $timeoutMs));
        $now = self::clock();
        VnishBenchConfig::admit($address, 'http://'.$address.':80/', DestinationPurpose::MinerRead, 'http', 80, $now, $now + $timeout, $timeout, self::MAX_RESPONSE_BYTES);
        $result = $this->request('/pools/read', ['address' => $address, 'timeout_ms' => $timeout], $timeout);
        $pools = $result['pools'] ?? null;
        if (! is_array($pools) || ! array_is_list($pools)) {
            throw new RuntimeException('malformed_response');
        }

        /** @var list<array<string, mixed>> $pools */
        return $pools;
    }

    /**
     * @param  list<array{url: string, user: string, pass: string}>  $pools
     * @param  array<string, string|null>  $expectedIdentity
     * @return array<string, mixed>
     */
    public function writePools(string $address, array $pools, array $expectedIdentity, int $timeoutMs = 15000): array
    {
        if ($pools === [] || count($pools) > 8) {
            throw new RuntimeException('invalid_pool_configuration');
        }
        $allowedKeys = ['mac', 'serial', 'model', 'firmware_family'];
        if (array_diff(array_keys($expectedIdentity), $allowedKeys) !== []) {
            throw new RuntimeException('invalid_command');
        }
        $filtered = [];
        foreach ($expectedIdentity as $key => $value) {
            if ($value === null) {
                continue;
            }
            $trimmed = trim($value);
            if ($trimmed === '') {
                throw new RuntimeException('invalid_command');
            }
            $filtered[$key] = $trimmed;
        }
        if (! isset($filtered['mac']) && ! isset($filtered['serial'])) {
            throw new RuntimeException('invalid_command');
        }
        if ($timeoutMs <= 0) {
            throw new RuntimeException('timeout');
        }

        $timeout = min(30000, $timeoutMs);
        $now = self::clock();
        VnishBenchConfig::admit($address, 'http://'.$address.':80/', DestinationPurpose::MinerMutation, 'http', 80, $now, $now + $timeout, $timeout, self::MAX_RESPONSE_BYTES);
        $payload = ['address' => $address, 'expected_identity' => $filtered, 'pools' => $pools, 'timeout_ms' => $timeout];

        return $this->request('/pools/write', $payload, $timeout);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function request(string $path, array $payload, int $timeoutMs, int $maxBytes = self::MAX_RESPONSE_BYTES): array
    {
        if ($this->transport !== null) {
            $result = ($this->transport)($path, $payload, $timeoutMs);
            if (! is_array($result)) {
                throw new RuntimeException('malformed_response');
            }
            if (is_string($result['error'] ?? null) && $result['error'] !== '') {
                self::throwError($result['error']);
            }

            return $result;
        }

        $baseUrl = self::validatedLoopbackBase(VnishBenchConfig::asicRsUrl());
        $token = VnishBenchConfig::asicRsToken();
        if ($token === '') {
            throw new RuntimeException('miner_unavailable');
        }

        try {
            $encoded = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        } catch (JsonException) {
            throw new RuntimeException('invalid_request');
        }

        $headers = [
            'Content-Type: application/json',
            'Accept: application/json',
            'Authorization: Bearer '.$token,
        ];
        if ($this->runId !== null && preg_match('/^[0-7][0-9A-HJKMNP-TV-Z]{25}$/D', $this->runId) === 1) {
            $headers[] = 'X-Testbench-Run: '.$this->runId;
        }

        $body = '';
        $bytes = 0;
        $overflow = false;
        $handle = curl_init($baseUrl.$path);
        if ($handle === false) {
            throw new RuntimeException('miner_unavailable');
        }
        $configured = curl_setopt_array($handle, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $encoded,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_PROTOCOLS_STR => 'http',
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_PROXY => '',
            CURLOPT_CONNECTTIMEOUT_MS => 1500,
            CURLOPT_TIMEOUT_MS => $timeoutMs + 500,
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_WRITEFUNCTION => static function (CurlHandle $ch, string $chunk) use (&$body, &$bytes, &$overflow, $maxBytes): int {
                $len = strlen($chunk);
                if ($bytes + $len > $maxBytes) {
                    $overflow = true;

                    return 0;
                }
                $bytes += $len;
                $body .= $chunk;

                return $len;
            },
        ]);
        if (! $configured) {
            throw new RuntimeException('miner_unavailable');
        }
        $ok = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);

        if ($overflow) {
            throw new RuntimeException('response_too_large');
        }
        if ($ok === false) {
            throw new RuntimeException('miner_unavailable');
        }

        try {
            $decoded = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('malformed_response');
        }
        if (! is_array($decoded)) {
            throw new RuntimeException('malformed_response');
        }
        if (is_string($decoded['error'] ?? null) && $decoded['error'] !== '') {
            self::throwError($decoded['error']);
        }
        if ($status >= 400) {
            throw new RuntimeException('miner_unavailable');
        }

        return $decoded;
    }

    private static function validatedLoopbackBase(string $url): string
    {
        $parts = parse_url($url);
        if (! is_array($parts) || ($parts['scheme'] ?? null) !== 'http'
            || ! in_array($parts['host'] ?? null, ['127.0.0.1', '[::1]'], true)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || ! is_int($parts['port'] ?? null) || $parts['port'] < 1
            || (isset($parts['path']) && $parts['path'] !== '' && $parts['path'] !== '/')) {
            throw new RuntimeException('invalid_agent_url');
        }

        return 'http://'.$parts['host'].':'.$parts['port'];
    }

    private static function throwError(string $code): never
    {
        if ($code === 'destination_denied') {
            throw new DestinationDenied;
        }
        throw new RuntimeException($code);
    }

    private static function clock(): int
    {
        return intdiv(hrtime(true), 1000000);
    }
}
