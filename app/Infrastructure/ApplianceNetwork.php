<?php

namespace App\Infrastructure;

use App\Domain\DiscoveryScope;

final readonly class ApplianceNetwork
{
    public const string PATH = '/run/testbench-bench/network.json';

    /** @param array<string, DiscoveryScope> $links
     * @param  list<string>  $gateways
     */
    private function __construct(public array $links, public array $gateways) {}

    public static function read(string $path = self::PATH): ?self
    {
        $raw = @file_get_contents($path, length: 8193);
        if ($raw === false || strlen($raw) > 8192) {
            return null;
        }
        $data = json_decode($raw, true, 5);
        $recorded = $data['recorded_at'] ?? null;
        $now = time();
        if (! is_int($recorded) || $recorded > $now || $recorded < $now - 120
            || ! is_array($data['links'] ?? null) || ! is_array($data['gateways'] ?? null)) {
            return null;
        }
        $links = [];
        foreach ($data['links'] as $link) {
            $address = $link['address'] ?? null;
            $prefix = $link['prefix'] ?? null;
            if (! self::ipv4($address) || ! is_int($prefix) || $prefix < 1 || $prefix > 32) {
                return null;
            }
            $links[$address] = new DiscoveryScope($address.'/'.$prefix, 1000);
        }
        $gateways = [];
        foreach ($data['gateways'] as $gateway) {
            if (! self::ipv4($gateway)) {
                return null;
            }
            $gateways[] = $gateway;
        }

        return new self($links, $gateways);
    }

    public function suggestion(int $minimumPrefix): string
    {
        $network = null;
        foreach ($this->links as $link) {
            if ($link->count > (1 << (32 - $minimumPrefix))) {
                return '';
            }
            $candidate = $link->cidrs()[0];
            if ($network !== null && $candidate !== $network) {
                return '';
            }
            $network = $candidate;
        }

        return $network ?? '';
    }

    public function connectedSubnet(DiscoveryScope $range): ?DiscoveryScope
    {
        foreach ($this->links as $link) {
            if ($link->start <= $range->start && $link->end >= $range->end) {
                return $link;
            }
        }

        return null;
    }

    public static function overlapsContainer(DiscoveryScope $range): bool
    {
        foreach (net_get_interfaces() ?: [] as $name => $interface) {
            if ($name === 'lo') {
                continue;
            }
            foreach ($interface['unicast'] ?? [] as $item) {
                $address = $item['address'] ?? null;
                $mask = $item['netmask'] ?? null;
                if (! self::ipv4($address) || ! self::ipv4($mask)) {
                    continue;
                }
                $prefix = substr_count(decbin((int) ip2long($mask)), '1');
                if ($range->overlaps(new DiscoveryScope($address.'/'.$prefix, 1000))) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @phpstan-assert-if-true string $value */
    private static function ipv4(mixed $value): bool
    {
        return is_string($value) && filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
    }
}
