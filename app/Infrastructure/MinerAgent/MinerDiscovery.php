<?php

namespace App\Infrastructure\MinerAgent;

use App\Domain\DiscoveryScope;
use App\Infrastructure\ApplianceNetwork;
use RuntimeException;

final class MinerDiscovery
{
    public const int MINIMUM_PREFIX = 22;

    public const int MAX_ADDRESSES = 1 << (32 - self::MINIMUM_PREFIX);

    /** @return list<string> */
    public static function excludedAddresses(DiscoveryScope $range, ApplianceNetwork $network): array
    {
        if ($range->count > self::MAX_ADDRESSES) {
            throw new RuntimeException('range_too_large');
        }
        $link = $network->connectedSubnet($range);
        if ($link === null) {
            throw new RuntimeException('network_not_connected');
        }
        $excluded = [...array_keys($network->links), ...$network->gateways];
        if ($link->count >= 4) {
            $excluded = [...$excluded, ...array_values($link->bounds())];
        }

        return array_values(array_unique($excluded));
    }
}
