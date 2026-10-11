<?php

namespace App\Domain;

use InvalidArgumentException;

final readonly class LeaseTarget
{
    public string $mac;

    public function __construct(string $mac, public string $workflowId, public int $ttlSeconds)
    {
        $hex = strtolower(str_replace([':', '-', '.'], '', $mac));
        if (! preg_match('/^(?:[a-f0-9]{12}|(?:[a-f0-9]{2}:){5}[a-f0-9]{2}|(?:[a-f0-9]{2}-){5}[a-f0-9]{2}|(?:[a-f0-9]{4}\.){2}[a-f0-9]{4})$/iD', $mac) || $hex === '000000000000' || (hexdec(substr($hex, 0, 2)) & 1) !== 0 || ! preg_match('/^[0-7][0-9A-HJKMNP-TV-Z]{25}$/D', $workflowId) || $ttlSeconds < 1 || $ttlSeconds > 120) {
            throw new InvalidArgumentException('Leases require an exact unicast MAC, a workflow ULID, and a lifetime of 1 through 120 seconds.');
        }
        $this->mac = implode(':', str_split($hex, 2));
    }
}
