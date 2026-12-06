<?php

namespace App\Infrastructure\MinerAgent;

use App\Domain\DestinationAdmission;
use App\Domain\DestinationDenied;
use App\Domain\DestinationPolicy;
use App\Domain\DestinationPurpose;
use App\Domain\DiscoveryScope;
use InvalidArgumentException;

final class VnishBenchConfig
{
    private const string DEFAULT_PATH = '/run/testbench-bench/config.json';

    private const int MAX_BYTES = 16384;

    public static function admit(string $address, string $uri, DestinationPurpose $purpose, string $scheme, int $port, int $now, int $deadline, int $timeout, int $bytes): DestinationAdmission
    {
        $networks = self::networks();
        $excluded = self::deniedNetworks();
        if ($networks === [] || $excluded === []) {
            throw new DestinationDenied;
        }

        return (new DestinationPolicy([['purpose' => $purpose, 'host' => $address, 'networks' => $networks,
            'scheme' => $scheme, 'port' => $port, 'timeout_ms' => $timeout, 'max_response_bytes' => $bytes]], $excluded))
            ->admit($purpose, $uri, [$address], $now, $deadline);
    }

    public static function password(): string
    {
        $configured = getenv('VNISH_BENCH_PASSWORD');
        if (is_string($configured) && $configured !== '') {
            return $configured;
        }
        $stored = self::read()['password'] ?? '';

        return is_string($stored) ? $stored : '';
    }

    public static function stockUsername(): string
    {
        $configured = getenv('BITMAIN_BENCH_USERNAME');
        if (is_string($configured) && $configured !== '') {
            return $configured;
        }
        $stored = self::read()['stock_username'] ?? '';

        return is_string($stored) && $stored !== '' ? $stored : 'root';
    }

    public static function stockPassword(): string
    {
        $configured = getenv('BITMAIN_BENCH_PASSWORD');
        if (is_string($configured) && $configured !== '') {
            return $configured;
        }
        $stored = self::read()['stock_password'] ?? '';

        return is_string($stored) && $stored !== '' ? $stored : 'root';
    }

    public static function asicRsUrl(): string
    {
        $configured = getenv('ASIC_RS_URL');

        return is_string($configured) && $configured !== '' ? rtrim($configured, '/') : 'http://127.0.0.1:8083';
    }

    public static function asicRsToken(): string
    {
        $configured = getenv('ASIC_RS_INTERNAL_TOKEN');

        return is_string($configured) ? $configured : '';
    }

    /** @return list<string> */
    public static function admitScope(DiscoveryScope $scope, int $now, int $deadline, int $timeout, int $bytes): array
    {
        $networks = self::networks();
        $excluded = self::deniedNetworks();
        if ($networks === [] || $excluded === [] || $scope->count < 1 || $scope->count > 1024 || $deadline <= $now) {
            throw new DestinationDenied;
        }
        $rule = ['purpose' => DestinationPurpose::MinerRead, 'host' => null, 'networks' => $networks,
            'scheme' => 'http', 'port' => 80, 'timeout_ms' => $timeout, 'max_response_bytes' => $bytes];
        try {
            $allowPolicy = new DestinationPolicy([$rule], []);
            $policy = new DestinationPolicy([$rule], $excluded);
        } catch (InvalidArgumentException) {
            throw new DestinationDenied;
        }
        $admitted = [];
        for ($index = 0; $index < $scope->count; $index++) {
            $address = $scope->addressAt($index);
            $uri = 'http://'.$address.':80/';
            // Every host in the requested scope must sit within the allowed network list.
            $allowPolicy->admit(DestinationPurpose::MinerRead, $uri, [$address], $now, $deadline);
            try {
                $policy->admit(DestinationPurpose::MinerRead, $uri, [$address], $now, $deadline);
                $admitted[] = $address;
            } catch (DestinationDenied) {
            }
        }
        if ($admitted === []) {
            throw new DestinationDenied;
        }

        return $admitted;
    }

    /** @return array<string, string> */
    public static function poolSecrets(): array
    {
        $configured = getenv('VNISH_POOL_SECRETS');
        if (is_string($configured) && $configured !== '') {
            $decoded = json_decode($configured, true);

            return is_array($decoded) ? self::stringMap($decoded) : [];
        }
        $stored = self::read()['pool_secrets'] ?? null;

        return is_array($stored) ? self::stringMap($stored) : [];
    }

    /** @return list<string> */
    public static function networks(): array
    {
        $configured = getenv('VNISH_BENCH_NETWORK');
        if (is_string($configured) && trim($configured) !== '') {
            return self::cleanList(explode(',', $configured));
        }
        $storedConfig = self::read();
        $stored = $storedConfig['bench_networks'] ?? $storedConfig['bench_network'] ?? null;
        if (is_string($stored)) {
            return self::cleanList(explode(',', $stored));
        }

        return is_array($stored) ? self::cleanList($stored) : [];
    }

    public static function network(): string
    {
        return implode(', ', self::networks());
    }

    /** @return list<string> */
    public static function deniedNetworks(): array
    {
        $configured = getenv('VNISH_BENCH_DENIED_NETWORKS');
        if (is_string($configured) && $configured !== '') {
            return self::cleanList(explode(',', $configured));
        }
        $stored = self::read()['denied_networks'] ?? null;

        return is_array($stored) ? self::cleanList($stored) : [];
    }

    /** @return array<string, mixed> */
    private static function read(): array
    {
        $override = getenv('TESTBENCH_BENCH_CONFIG');
        $path = is_string($override) && $override !== '' ? $override : self::DEFAULT_PATH;
        $meta = @lstat($path);
        if ($meta === false || ($meta['mode'] & 0170000) !== 0100000 || $meta['size'] > self::MAX_BYTES) {
            return [];
        }
        $stream = @fopen($path, 'rb');
        if ($stream === false) {
            return [];
        }
        try {
            if (! flock($stream, LOCK_SH)) {
                return [];
            }
            $handleMeta = fstat($stream);
            if ($handleMeta === false || $handleMeta['dev'] !== $meta['dev'] || $handleMeta['ino'] !== $meta['ino']
                || ($handleMeta['mode'] & 0170000) !== 0100000) {
                return [];
            }
            $raw = stream_get_contents($stream, self::MAX_BYTES + 1);
            if (! is_string($raw) || strlen($raw) > self::MAX_BYTES) {
                return [];
            }
            $decoded = json_decode($raw, true);

            return is_array($decoded) ? $decoded : [];
        } finally {
            fclose($stream);
        }
    }

    /** @param array<mixed> $items
     * @return array<string, string>
     */
    private static function stringMap(array $items): array
    {
        $result = [];
        foreach ($items as $key => $value) {
            if (is_string($key) && is_string($value) && $value !== '') {
                $result[$key] = $value;
            }
        }

        return $result;
    }

    /** @param array<mixed> $items
     * @return list<string>
     */
    private static function cleanList(array $items): array
    {
        $result = [];
        foreach ($items as $item) {
            if (! is_string($item)) {
                continue;
            }
            $trimmed = trim($item);
            if ($trimmed !== '') {
                $result[] = $trimmed;
            }
        }

        return $result;
    }
}
