<?php

namespace App\Domain;

use InvalidArgumentException;

final readonly class DiscoveryScope
{
    /** @var list<string> */
    public array $addresses;

    public function __construct(public string $input, public int $timeoutMs)
    {
        $parts = explode('/', $input);
        $ip = $parts[0];
        $prefix = $parts[1] ?? '32';
        if (count($parts) > 2 || filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false || ! preg_match('/^(2[4-9]|3[0-2])$/D', $prefix) || $timeoutMs < 1 || $timeoutMs > 30000) {
            throw new InvalidArgumentException('Use one IPv4 address or an aligned /24 through /32 range of at most 256 addresses, with a timeout of 1 through 30000 ms.');
        }
        $start = ip2long($ip);
        $count = 2 ** (32 - (int) $prefix);
        if ($start === false || $start % $count !== 0) {
            throw new InvalidArgumentException('Use the network address of an aligned CIDR range.');
        }
        $addresses = [];
        for ($index = 0; $index < $count; $index++) {
            $addresses[] = long2ip($start + $index);
        }
        $this->addresses = $addresses;
    }
}
