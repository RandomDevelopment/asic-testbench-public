<?php

namespace App\Domain;

use InvalidArgumentException;

final class NetworkReadiness
{
    /** @param array<string, mixed> $snapshot
     * @return array{schema_version: int, classification: string, guidance: string, contact_authorized: bool}
     */
    public static function classify(array $snapshot): array
    {
        self::keys($snapshot, ['schema_version', 'platform', 'attachment', 'dns_ready', 'interfaces', 'routes', 'container_networks', 'miner_ranges']);
        self::check($snapshot['schema_version'] === 1
            && in_array($snapshot['platform'], ['virtualbox', 'compose', 'unknown'], true)
            && in_array($snapshot['attachment'], ['bridged', 'local_lan', 'nat', 'disconnected', 'unknown'], true)
            && is_bool($snapshot['dns_ready']));
        foreach (['interfaces', 'routes', 'container_networks', 'miner_ranges'] as $field) {
            self::check(is_array($snapshot[$field]) && array_is_list($snapshot[$field]) && count($snapshot[$field]) <= 64);
        }
        $active = [];
        $interfaces = [];
        foreach ($snapshot['interfaces'] as $interface) {
            self::keys($interface, ['name', 'address', 'prefix', 'link_up']);
            self::check(is_string($interface['name']) && preg_match('/\A[a-zA-Z0-9_.-]{1,32}\z/D', $interface['name']) === 1
                && ! isset($interfaces[$interface['name']]) && is_bool($interface['link_up'])
                && is_int($interface['prefix']) && $interface['prefix'] >= 1 && $interface['prefix'] <= 32);
            $address = self::address($interface['address']);
            $size = 2 ** (32 - $interface['prefix']);
            $network = [(int) (intdiv($address, $size) * $size), $size];
            $interfaces[$interface['name']] = $network;
            if ($interface['link_up']) {
                $active[$interface['name']] = $network;
            }
        }
        $routes = [];
        foreach ($snapshot['routes'] as $route) {
            self::keys($route, ['network', 'gateway', 'interface']);
            self::check(is_string($route['interface']) && isset($interfaces[$route['interface']]));
            $network = self::network($route['network']);
            $gateway = self::address($route['gateway']);
            self::check(self::contains($interfaces[$route['interface']], [$gateway, 1]));
            if (isset($active[$route['interface']])) {
                $routes[] = $network;
            }
        }
        $containers = array_map(self::network(...), $snapshot['container_networks']);
        $miners = array_map(self::network(...), $snapshot['miner_ranges']);
        if ($active === [] || $snapshot['attachment'] === 'disconnected') {
            return self::result('disconnected');
        }
        foreach ($containers as $container) {
            foreach ($miners as $miner) {
                if (max($container[0], $miner[0]) < min($container[0] + $container[1], $miner[0] + $miner[1])) {
                    return self::result('overlap');
                }
            }
        }
        if ($snapshot['attachment'] === 'nat') {
            return self::result('nat_only');
        }
        if ($miners === [] || count($active) !== 1 || ! $snapshot['dns_ready']
            || $snapshot['platform'] === 'unknown' || $snapshot['attachment'] === 'unknown') {
            return self::result('ambiguous');
        }
        $direct = true;
        foreach ($miners as $miner) {
            if (self::contains(array_values($active)[0], $miner)) {
                continue;
            }
            $direct = false;
            $routed = false;
            foreach ($routes as $route) {
                if (self::contains($route, $miner)) {
                    $routed = true;
                }
            }
            if (! $routed) {
                return self::result('ambiguous');
            }
        }

        return self::result($direct ? 'likely_lan' : 'routed');
    }

    /**
     * @param  list<string>  $expected
     */
    private static function keys(mixed $value, array $expected): void
    {
        self::check(is_array($value));
        $actual = array_keys($value);
        sort($actual);
        sort($expected);
        self::check($actual === $expected);
    }

    private static function address(mixed $value): int
    {
        self::check(is_string($value) && filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false);

        return (int) ip2long($value);
    }

    /** @return array{int, int} */
    private static function network(mixed $value): array
    {
        self::check(is_string($value));
        $parts = explode('/', $value);
        self::check(count($parts) === 2 && preg_match('/\A(?:[0-9]|[12][0-9]|3[0-2])\z/D', $parts[1]) === 1);
        $start = self::address($parts[0]);
        $size = 2 ** (32 - (int) $parts[1]);
        self::check($start % $size === 0);

        return [$start, $size];
    }

    /** @param array{int, int} $outer
     * @param  array{int, int}  $inner
     */
    private static function contains(array $outer, array $inner): bool
    {
        return $outer[0] <= $inner[0] && $inner[0] + $inner[1] <= $outer[0] + $outer[1];
    }

    /** @return array{schema_version: int, classification: string, guidance: string, contact_authorized: bool} */
    private static function result(string $classification): array
    {
        $guidance = match ($classification) {
            'likely_lan' => 'The supplied snapshot suggests a local miner LAN. An operator must verify the attachment before separately authorizing discovery.',
            'nat_only' => 'Review the VM network attachment with the operator. NAT alone does not establish miner-LAN access.',
            'disconnected' => 'Ask the operator to verify the uplink and network attachment.',
            'overlap' => 'The configured miner range overlaps a container network. Ask the operator to resolve the overlap.',
            'routed' => 'The supplied routes suggest indirect access. An operator must verify routing and destination admission.',
            default => 'The supplied snapshot cannot establish readiness. Ask the operator to review interfaces, DNS and routes.',
        };

        return ['schema_version' => 1, 'classification' => $classification, 'guidance' => $guidance, 'contact_authorized' => false];
    }

    private static function check(bool $condition): void
    {
        if (! $condition) {
            throw new InvalidArgumentException('invalid_network_snapshot');
        }
    }
}
