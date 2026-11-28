<?php

namespace App\Infrastructure\MinerAgent;

use App\Domain\DestinationAdmission;
use App\Domain\DestinationDenied;
use App\Domain\DestinationPolicy;
use App\Domain\DestinationPurpose;
use Closure;
use RuntimeException;

final class S21Observation
{
    public const FIRMWARE_PARSER = 'firmware-identity-read-1.0';

    public static function admission(string $address, int $now, ?int $deadline = null): DestinationAdmission
    {
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            throw new RuntimeException('invalid_address');
        }

        return (new DestinationPolicy([[
            'purpose' => DestinationPurpose::MinerRead, 'host' => $address, 'networks' => [$address.'/32'],
            'scheme' => 'tcp', 'port' => 4028, 'timeout_ms' => 8000, 'max_response_bytes' => 262144,
        ]]))->admit(DestinationPurpose::MinerRead, 'tcp://'.$address.':4028', [$address], $now, min($deadline ?? PHP_INT_MAX, $now + 8000));
    }

    /** @return array<string, mixed> */
    public function read(string $address, ?Closure $log = null): array
    {
        return self::normalize($this->commands($address, ['version', 'summary', 'stats'], $log));
    }

    public function readHashrate(string $address, int $deadline, Closure $log): ?float
    {
        $responses = $this->commands($address, ['summary'], $log, $deadline);
        $summary = $responses['summary']['SUMMARY'][0] ?? [];

        return self::hashrate($summary);
    }

    /** @param list<string> $commands
     * @return array<string,mixed>
     */
    private function commands(string $address, array $commands, ?Closure $log, ?int $deadline = null): array
    {
        $admission = self::admission($address, self::clock(), $deadline);
        $responses = [];
        foreach ($commands as $command) {
            $started = hrtime(true);
            $log?->__invoke('request', ['command' => $command, 'address' => $address]);
            $remaining = $admission->remainingMs(self::clock());
            $socket = @stream_socket_client('tcp://'.$address.':4028', $errno, $error, min(2, $remaining / 1000));
            if ($socket === false) {
                $log?->__invoke('error', ['command' => $command, 'error_code' => 'connect_failed', 'elapsed_ms' => (int) ((hrtime(true) - $started) / 1000000)]);
                throw new RuntimeException('unavailable');
            }
            try {
                $peer = stream_socket_get_name($socket, true);
                if (! is_string($peer) || ! preg_match('/^([0-9.]+):([0-9]+)$/D', $peer, $parts)) {
                    throw new RuntimeException('peer_unavailable');
                }
                $admission->assertPeer($parts[1], (int) $parts[2], self::clock());
                stream_set_timeout($socket, 0, min(1000000, $admission->remainingMs(self::clock()) * 1000));
                $request = json_encode(['command' => $command], JSON_THROW_ON_ERROR);
                if (fwrite($socket, $request) !== strlen($request)) {
                    throw new RuntimeException('unavailable');
                }
                $body = '';
                while (! feof($socket)) {
                    $remaining = $admission->remainingMs(self::clock());
                    stream_set_timeout($socket, intdiv($remaining, 1000), ($remaining % 1000) * 1000);
                    $chunk = fread($socket, 8192);
                    if ($chunk === false || ($chunk === '' && ! feof($socket))) {
                        throw new RuntimeException('unavailable');
                    }
                    $body .= $chunk;
                    $admission->assertResponse(200, strlen($body), self::clock());
                    if (str_contains($body, "\0")) {
                        break;
                    }
                }
                $log?->__invoke('response', ['command' => $command, 'bytes' => strlen($body), 'sha256' => hash('sha256', $body), 'elapsed_ms' => (int) ((hrtime(true) - $started) / 1000000)]);
                $responses[$command] = json_decode(rtrim($body, "\0\r\n "), true, 16, JSON_THROW_ON_ERROR);
                if (! is_array($responses[$command])) {
                    throw new RuntimeException('unsupported_response');
                }
            } catch (\Throwable $failure) {
                $log?->__invoke('error', ['command' => $command, 'error_type' => $failure::class, 'elapsed_ms' => (int) ((hrtime(true) - $started) / 1000000)]);
                throw $failure;
            } finally {
                fclose($socket);
            }
        }

        return $responses;
    }

    /** @return array<string, array{observed_at: string, elapsed_ms: int, status: int, evidence: string|null}> */
    public function readFirmware(string $address, ?Closure $log = null): array
    {
        self::admission($address, self::clock());
        $reads = [];
        foreach ([
            'vnish-info' => [80, '/api/v1/info'],
            'bitmain-system-info' => [80, '/cgi-bin/get_system_info.cgi'],
            'braiins' => [80, '/api/v1/version/'],
            'luxos' => [8080, '/api'],
        ] as $format => [$port, $path]) {
            $started = hrtime(true);
            $log?->__invoke('request', ['command' => $format, 'address' => $address, 'port' => $port]);
            try {
                $response = $this->firmwareResponse($address, $port, $path);
            } catch (DestinationDenied) {
                $response = ['status' => 0, 'evidence' => null];
            }
            $log?->__invoke('response', ['command' => $format, 'status' => $response['status'], 'bytes' => strlen($response['evidence'] ?? ''), 'elapsed_ms' => (int) ((hrtime(true) - $started) / 1000000)]);
            $reads[$format] = $response + [
                'observed_at' => gmdate(DATE_ATOM),
                'elapsed_ms' => (int) ((hrtime(true) - $started) / 1000000),
            ];
        }

        return $reads;
    }

    /** @return array{status: int, evidence: string|null} */
    private function firmwareResponse(string $address, int $port, string $path): array
    {
        $uri = "http://$address:$port$path";
        $now = self::clock();
        $admission = (new DestinationPolicy([[
            'purpose' => DestinationPurpose::MinerRead, 'host' => $address, 'networks' => [$address.'/32'],
            'scheme' => 'http', 'port' => $port, 'timeout_ms' => 1500, 'max_response_bytes' => 6144,
        ]]))->admit(DestinationPurpose::MinerRead, $uri, [$address], $now, $now + 1500);
        $body = '';
        $request = curl_init($uri);
        curl_setopt_array($request, [
            CURLOPT_PROXY => '',
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT_MS => 750,
            CURLOPT_TIMEOUT_MS => 1300,
            CURLOPT_WRITEFUNCTION => static function (\CurlHandle $handle, string $chunk) use (&$body, $admission): int {
                if (strlen($body) + strlen($chunk) > $admission->maxResponseBytes) {
                    return 0;
                }
                $body .= $chunk;

                return strlen($chunk);
            },
        ]);
        if ($path === '/api') {
            curl_setopt($request, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
            curl_setopt($request, CURLOPT_POSTFIELDS, '{"command":"version"}');
        }
        if (curl_exec($request) === false) {
            return ['status' => 0, 'evidence' => null];
        }
        $status = curl_getinfo($request, CURLINFO_RESPONSE_CODE);
        $now = self::clock();
        $admission->assertPeer(curl_getinfo($request, CURLINFO_PRIMARY_IP), curl_getinfo($request, CURLINFO_PRIMARY_PORT), $now);
        if ($status !== 200) {
            return ['status' => $status, 'evidence' => null];
        }
        $admission->assertResponse($status, strlen($body), $now);

        return ['status' => $status, 'evidence' => json_decode($body) instanceof \stdClass ? $body : null];
    }

    /** @param array<string, mixed> $responses
     * @return array<string, mixed>
     */
    public static function normalize(array $responses): array
    {
        $version = $responses['version']['VERSION'][0] ?? [];
        $summary = $responses['summary']['SUMMARY'][0] ?? [];
        $stats = [];
        foreach ($responses['stats']['STATS'] ?? [] as $row) {
            if (is_array($row)) {
                $stats = array_replace($stats, $row);
            }
        }
        $model = self::text($version['Type'] ?? $stats['Type'] ?? null);
        if ($model === null || ! preg_match('/\bS21\b/i', $model)) {
            throw new RuntimeException('unsupported_model');
        }
        $build = self::text($version['CompileTime'] ?? $stats['CompileTime'] ?? null);
        $firmware = preg_match('/\(Vnish ([0-9]+\.[0-9]+\.[0-9]+)\)$/iD', $model, $matches) ? $matches[1] : $build;
        $boards = [];
        $fans = [];
        for ($i = 1; $i <= 16; $i++) {
            $chips = self::number($stats['chain_acn'.$i] ?? null);
            $temperature = self::number($stats['temp2_'.$i] ?? $stats['temp'.$i] ?? null);
            if ($chips !== null || $temperature !== null) {
                $boards[] = ['chain' => $i, 'chips' => $chips, 'temperature_c' => $temperature,
                    'reported_state' => self::text($stats['chain_state'.$i] ?? null),
                    'reported_fault' => self::text($stats['chain_fault'.$i] ?? null)];
            }
            if (isset($stats['fan'.$i])) {
                $fans[] = self::number($stats['fan'.$i]);
            }
        }

        return [
            'model' => $model, 'firmware_version' => $firmware, 'firmware_build' => $build,
            'reported_state' => self::text($stats['state'] ?? null),
            'mac' => self::text($version['MAC'] ?? $stats['MAC'] ?? null), 'serial' => self::text($version['Serial'] ?? $stats['Serial'] ?? null),
            'hashrate_ths' => self::hashrate($summary, $stats),
            'power_w' => self::number($stats['Power'] ?? $summary['Power'] ?? null),
            'accepted' => self::number($summary['Accepted'] ?? null), 'rejected' => self::number($summary['Rejected'] ?? null),
            'uptime_seconds' => self::number($summary['Elapsed'] ?? $stats['Elapsed'] ?? null),
            'boards' => $boards, 'fans_rpm' => $fans,
            'adapter' => 's21-cgminer-read-1.1', 'compatibility' => 'experimental read-only telemetry, no safety-state verification',
        ];
    }

    /** @param array<string,mixed> $summary
     * @param  array<string,mixed>  $stats
     */
    private static function hashrate(array $summary, array $stats = []): ?float
    {
        $rate = self::number($summary['GHS 5s'] ?? $stats['GHS 5s'] ?? null);
        $mhs = self::number($summary['MHS 5s'] ?? null);

        return $rate !== null ? $rate / 1000 : ($mhs !== null ? $mhs / 1000000 : null);
    }

    private static function number(mixed $value): ?float
    {
        return is_numeric($value) && is_finite((float) $value) && (float) $value >= 0 && (float) $value <= 1000000000000 ? (float) $value : null;
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && preg_match('/\A[A-Za-z0-9 .:()_+\/-]{1,120}\z/D', $value) ? $value : null;
    }

    private static function clock(): int
    {
        return (int) floor(microtime(true) * 1000);
    }
}
