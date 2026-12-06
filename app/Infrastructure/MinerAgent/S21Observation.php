<?php

namespace App\Infrastructure\MinerAgent;

use App\Domain\DestinationAdmission;
use App\Domain\DestinationPolicy;
use App\Domain\DestinationPurpose;
use Closure;
use RuntimeException;

final class S21Observation
{
    public const FIRMWARE_PARSER = 'firmware-identity-read-1.0';

    public function __construct(private ?AsicRsClient $asicRs = null) {}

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
        $started = hrtime(true);
        $log?->__invoke('request', ['command' => 'telemetry', 'address' => $address]);
        try {
            $telemetry = $this->client()->telemetry($address, 7500);
            $log?->__invoke('response', ['command' => 'telemetry', 'elapsed_ms' => (int) ((hrtime(true) - $started) / 1000000)]);

            return $telemetry;
        } catch (\Throwable $failure) {
            $log?->__invoke('error', ['command' => 'telemetry', 'error_type' => $failure::class, 'elapsed_ms' => (int) ((hrtime(true) - $started) / 1000000)]);
            throw $failure;
        }
    }

    public function readHashrate(string $address, int $deadline, Closure $log): ?float
    {
        $started = hrtime(true);
        $log('request', ['command' => 'telemetry', 'address' => $address]);
        $remaining = $deadline - self::clock();
        if ($remaining <= 0) {
            $log('error', ['command' => 'telemetry', 'error_type' => RuntimeException::class, 'elapsed_ms' => (int) ((hrtime(true) - $started) / 1000000)]);
            throw new RuntimeException('timeout');
        }
        $timeout = max(500, min(10000, $remaining));
        try {
            $telemetry = $this->client()->telemetry($address, $timeout);
            $log('response', ['command' => 'telemetry', 'elapsed_ms' => (int) ((hrtime(true) - $started) / 1000000)]);

            return self::number($telemetry['hashrate_ths'] ?? null);
        } catch (\Throwable $failure) {
            $log('error', ['command' => 'telemetry', 'error_type' => $failure::class, 'elapsed_ms' => (int) ((hrtime(true) - $started) / 1000000)]);
            throw $failure;
        }
    }

    /** @return array<string, array{observed_at: string, elapsed_ms: int, status: int, evidence: string|null}> */
    public function readFirmware(string $address, ?Closure $log = null): array
    {
        $started = hrtime(true);
        $log?->__invoke('request', ['command' => 'identify', 'address' => $address]);
        try {
            $identified = $this->client()->identify($address, 8000);
        } catch (\Throwable $failure) {
            $log?->__invoke('error', ['command' => 'identify', 'error_type' => $failure::class, 'elapsed_ms' => (int) ((hrtime(true) - $started) / 1000000)]);
            throw $failure;
        }
        $evidence = is_string($identified['raw_evidence'] ?? null) ? $identified['raw_evidence'] : null;
        $format = is_string($identified['evidence_format'] ?? null) && $identified['evidence_format'] !== ''
            ? $identified['evidence_format']
            : 'asicrs';
        $elapsedMs = (int) ((hrtime(true) - $started) / 1000000);
        $log?->__invoke('response', ['command' => 'identify', 'status' => 200, 'bytes' => strlen($evidence ?? ''), 'elapsed_ms' => $elapsedMs]);

        return [
            $format => [
                'status' => 200,
                'evidence' => $evidence,
                'observed_at' => gmdate(DATE_ATOM),
                'elapsed_ms' => $elapsedMs,
            ],
        ];
    }

    private function client(): AsicRsClient
    {
        return $this->asicRs ??= new AsicRsClient;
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
        return intdiv(hrtime(true), 1000000);
    }
}
