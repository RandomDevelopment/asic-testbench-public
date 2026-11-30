<?php

namespace App\Domain;

use InvalidArgumentException;

/**
 * @phpstan-type DestinationRule array{purpose: DestinationPurpose, host: ?string, networks: list<string>, scheme: string, port: int, timeout_ms: int, max_response_bytes: int}
 */
final readonly class DestinationPolicy
{
    /** @var list<DestinationRule> */
    private array $rules;

    /** @var list<string> */
    private array $deniedNetworks;

    /** @var list<string> */
    private array $deniedHosts;

    private const array FORBIDDEN_NETWORKS = [
        '0.0.0.0/8', '127.0.0.0/8', '169.254.0.0/16', '100.64.0.0/10',
        '168.63.129.16/32', '224.0.0.0/4', '240.0.0.0/4',
        '2001::/23', '2002::/16',
        'fd00:ec2::254/128', 'fd20:ce::254/128',
    ];

    private const array PRIVATE_NETWORKS = ['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', 'fc00::/7'];

    private const array FORBIDDEN_HOSTS = [
        'localhost', 'metadata', 'metadata.google.internal', 'instance-data.ec2.internal',
        'host.docker.internal', 'gateway.docker.internal', 'docker', 'database', 'mariadb',
        'kubernetes.default.svc',
    ];

    private const array FORBIDDEN_PORTS = [22, 23, 2375, 2376, 3306, 5432, 6379, 6443, 11211];

    /**
     * @param  array<mixed>  $rules
     * @param  array<mixed>  $deniedNetworks  Management, container, gateway and other site exclusions.
     * @param  array<mixed>  $deniedHosts
     */
    public function __construct(
        array $rules = [],
        array $deniedNetworks = [],
        array $deniedHosts = [],
    ) {
        try {
            if (! array_is_list($rules) || ! array_is_list($deniedNetworks) || ! array_is_list($deniedHosts)) {
                throw new DestinationDenied;
            }
            foreach ($deniedNetworks as $network) {
                if (! is_string($network)) {
                    throw new DestinationDenied;
                }
                self::network($network);
            }
            foreach ($deniedHosts as $host) {
                if (! is_string($host) || self::host($host) !== $host) {
                    throw new DestinationDenied;
                }
            }
            foreach ($rules as $rule) {
                if (! is_array($rule)) {
                    throw new DestinationDenied;
                }
                $keys = array_keys($rule);
                sort($keys);
                if ($keys !== ['host', 'max_response_bytes', 'networks', 'port', 'purpose', 'scheme', 'timeout_ms']
                    || ! $rule['purpose'] instanceof DestinationPurpose
                    || ! is_string($rule['scheme']) || ! in_array($rule['scheme'], $rule['purpose']->schemes(), true)
                    || ! is_int($rule['port']) || $rule['port'] < 1 || $rule['port'] > 65535
                    || in_array($rule['port'], self::FORBIDDEN_PORTS, true)
                    || ! is_int($rule['timeout_ms']) || $rule['timeout_ms'] < 1
                    || $rule['timeout_ms'] > ($rule['purpose'] === DestinationPurpose::ArtifactAcquisition ? 300000 : 30000)
                    || ! is_int($rule['max_response_bytes']) || $rule['max_response_bytes'] < 1
                    || $rule['max_response_bytes'] > ($rule['purpose'] === DestinationPurpose::ArtifactAcquisition ? 1073872896 : 67108864)
                    || ! is_array($rule['networks']) || ! array_is_list($rule['networks']) || $rule['networks'] === []) {
                    throw new DestinationDenied;
                }
                if ($rule['host'] === null) {
                    if ($rule['purpose'] !== DestinationPurpose::MinerRead) {
                        throw new DestinationDenied;
                    }
                } elseif (! is_string($rule['host']) || self::host($rule['host']) !== $rule['host']) {
                    throw new DestinationDenied;
                }
                if ($rule['purpose'] === DestinationPurpose::MinerMutation) {
                    self::address($rule['host']);
                }
                foreach ($rule['networks'] as $network) {
                    if (! is_string($network)) {
                        throw new DestinationDenied;
                    }
                    self::network($network);
                }
            }
        } catch (DestinationDenied) {
            throw new InvalidArgumentException('invalid_destination_policy');
        }
        /** @var list<DestinationRule> $rules */
        $this->rules = $rules;
        $this->deniedNetworks = $deniedNetworks;
        $this->deniedHosts = $deniedHosts;
    }

    /** @param array<mixed> $resolvedAddresses Complete A/AAAA snapshot, or the sole literal IP. */
    public function admit(
        DestinationPurpose|string $purpose,
        string $uri,
        array $resolvedAddresses,
        int $nowMs,
        int $deadlineMs,
        ?string $proxy = null,
    ): DestinationAdmission {
        $purpose = is_string($purpose) ? DestinationPurpose::tryFrom($purpose) : $purpose;
        if ($purpose === null || $proxy !== null || $nowMs < 0 || $deadlineMs <= $nowMs
            || ! array_is_list($resolvedAddresses) || count($resolvedAddresses) < 1 || count($resolvedAddresses) > 16
            || preg_match('/[\x00-\x20\x7f-\xff\\\\]/', $uri)
            || ! preg_match('~\A([a-z]+)://(\[[0-9a-fA-F:]+\]|[a-zA-Z0-9.-]+):([1-9][0-9]{0,4})(/[^?#]*)?\z~D', $uri, $parts)) {
            throw new DestinationDenied;
        }
        $scheme = $parts[1];
        $host = self::host(trim($parts[2], '[]'));
        $port = (int) $parts[3];
        if ($port > 65535 || in_array($port, self::FORBIDDEN_PORTS, true)
            || in_array($host, [...self::FORBIDDEN_HOSTS, ...$this->deniedHosts], true)
            || str_ends_with($host, '.localhost')
            || ($scheme === 'tcp' && isset($parts[4]) && $parts[4] !== '/')) {
            throw new DestinationDenied;
        }
        $addresses = [];
        foreach ($resolvedAddresses as $address) {
            if (! is_string($address)) {
                throw new DestinationDenied;
            }
            $address = self::address($address);
            if (! self::safeAddress($address)
                || self::inNetworks($address, $this->deniedNetworks)
                || (in_array($purpose, [DestinationPurpose::ArtifactAcquisition, DestinationPurpose::UpdateMetadata], true)
                    && self::inNetworks($address, self::PRIVATE_NETWORKS))) {
                throw new DestinationDenied;
            }
            $addresses[] = $address;
        }
        $addresses = array_values(array_unique($addresses));
        $literal = filter_var($host, FILTER_VALIDATE_IP) !== false;
        if ($literal && $addresses !== [$host]) {
            throw new DestinationDenied;
        }
        foreach ($this->rules as $rule) {
            if ($purpose !== $rule['purpose'] || $scheme !== $rule['scheme'] || $port !== $rule['port']
                || ($rule['host'] === null ? ! $literal : $host !== $rule['host'])) {
                continue;
            }
            foreach ($addresses as $address) {
                if (! self::inNetworks($address, $rule['networks'])) {
                    continue 2;
                }
            }

            return new DestinationAdmission($purpose, $scheme, $host, $port, $addresses, $nowMs,
                $nowMs + min($deadlineMs - $nowMs, $rule['timeout_ms']), $rule['max_response_bytes']);
        }
        throw new DestinationDenied;
    }

    public static function address(string $address): string
    {
        if (filter_var($address, FILTER_VALIDATE_IP) === false) {
            throw new DestinationDenied;
        }

        return (string) inet_ntop((string) inet_pton($address));
    }

    private static function host(string $host): string
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return self::address($host);
        }
        if (strlen($host) > 253
            || ! preg_match('/\A[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?\z/iD', $host)
            || preg_match('/\A(?:0x[0-9a-f]+|[0-9]+)(?:\.(?:0x[0-9a-f]+|[0-9]+))*\z/iD', $host)) {
            throw new DestinationDenied;
        }
        foreach (explode('.', $host) as $label) {
            if (strlen($label) > 63 || ! preg_match('/\A[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\z/iD', $label)) {
                throw new DestinationDenied;
            }
        }

        return strtolower($host);
    }

    /** @return array{string, int} */
    private static function network(string $network): array
    {
        $parts = explode('/', $network);
        if (count($parts) !== 2 || ! ctype_digit($parts[1])) {
            throw new DestinationDenied;
        }
        $address = self::address($parts[0]);
        $packed = (string) inet_pton($address);
        $prefix = (int) $parts[1];
        if ($address !== $parts[0] || (string) $prefix !== $parts[1] || $prefix < 1 || $prefix > strlen($packed) * 8) {
            throw new DestinationDenied;
        }
        for ($bit = $prefix; $bit < strlen($packed) * 8; $bit++) {
            if ((ord($packed[intdiv($bit, 8)]) & (1 << (7 - $bit % 8))) !== 0) {
                throw new DestinationDenied;
            }
        }

        return [$packed, $prefix];
    }

    /** @param list<string> $networks */
    private static function inNetworks(string $address, array $networks): bool
    {
        $packed = (string) inet_pton($address);
        foreach ($networks as $network) {
            [$base, $prefix] = self::network($network);
            $bytes = intdiv($prefix, 8);
            $bits = $prefix % 8;
            if (strlen($packed) === strlen($base) && substr($packed, 0, $bytes) === substr($base, 0, $bytes)
                && ($bits === 0 || (ord($packed[$bytes]) >> (8 - $bits)) === (ord($base[$bytes]) >> (8 - $bits)))) {
                return true;
            }
        }

        return false;
    }

    private static function safeAddress(string $address): bool
    {
        // IPv6 admits only global unicast or explicit ULA, excluding transition mechanisms.
        return (! str_contains($address, ':') || self::inNetworks($address, ['2000::/3', 'fc00::/7']))
            && ! self::inNetworks($address, self::FORBIDDEN_NETWORKS);
    }
}
