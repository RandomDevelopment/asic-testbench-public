<?php

namespace App\Domain;

use InvalidArgumentException;

final readonly class DiscoveryScope
{
    public int $start;

    public int $end;

    public int $count;

    public function __construct(public string $input, public int $timeoutMs)
    {
        if ($timeoutMs < 1 || $timeoutMs > 30000) {
            throw new InvalidArgumentException('Use a timeout of 1 through 30000 milliseconds.');
        }
        $input = trim($input);
        if (strlen($input) > 64) {
            throw new InvalidArgumentException('Use an IPv4 address, CIDR subnet, or start-end address range.');
        }
        if (str_contains($input, '-')) {
            $parts = explode('-', $input);
            if (count($parts) !== 2) {
                throw new InvalidArgumentException('Use a start-end range such as 10.0.0.20-10.0.1.50.');
            }
            [$first, $last] = array_map(trim(...), $parts);
            if (preg_match('/^[0-9]{1,3}$/D', $last)) {
                $last = substr($first, 0, (int) strrpos($first, '.') + 1).$last;
            }
            $start = self::ipv4($first);
            $end = self::ipv4($last);
            if ($end < $start) {
                throw new InvalidArgumentException('The end address must be greater than or equal to the start address.');
            }
        } else {
            $parts = explode('/', $input);
            $prefix = $parts[1] ?? '32';
            if (count($parts) > 2 || ! preg_match('/^([0-9]|[12][0-9]|3[0-2])$/D', $prefix)) {
                throw new InvalidArgumentException('Use a CIDR prefix from /0 through /32.');
            }
            $size = 1 << (32 - (int) $prefix);
            $start = intdiv(self::ipv4($parts[0]), $size) * $size;
            $end = $start + $size - 1;
        }
        $this->start = $start;
        $this->end = $end;
        $this->count = $end - $start + 1;
    }

    public function addressAt(int $index): string
    {
        if ($index < 0 || $index >= $this->count) {
            throw new InvalidArgumentException('The address index is outside the discovery range.');
        }

        return long2ip($this->start + $index);
    }

    /** @return array{start: string, end: string} */
    public function bounds(): array
    {
        return ['start' => long2ip($this->start), 'end' => long2ip($this->end)];
    }

    /** @return list<string> */
    public function cidrs(): array
    {
        $cidrs = [];
        $current = $this->start;
        while ($current <= $this->end) {
            $maxSize = $current === 0 ? (1 << 32) : ($current & -$current);
            $remaining = $this->end - $current + 1;
            while ($maxSize > $remaining) {
                $maxSize >>= 1;
            }
            $bits = 0;
            $size = $maxSize;
            while ($size > 1) {
                $size >>= 1;
                $bits++;
            }
            $cidrs[] = long2ip($current).'/'.(32 - $bits);
            $current += $maxSize;
        }

        return $cidrs;
    }

    /** @param array<mixed> $saved */
    public function matches(array $saved): bool
    {
        if ($saved === $this->bounds()) {
            return true;
        }
        // Earlier DHCP discovery runs stored expanded lists of up to 256 addresses.
        if (! array_is_list($saved) || count($saved) !== $this->count || count($saved) > 256) {
            return false;
        }
        foreach ($saved as $index => $address) {
            if ($address !== $this->addressAt($index)) {
                return false;
            }
        }

        return true;
    }

    public function overlaps(self $other): bool
    {
        return $this->start <= $other->end && $other->start <= $this->end;
    }

    private static function ipv4(string $address): int
    {
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false || ($number = ip2long($address)) === false) {
            throw new InvalidArgumentException('Use an IPv4 address, CIDR subnet, or start-end address range such as 10.0.0.20-10.0.1.50.');
        }

        return $number;
    }
}
