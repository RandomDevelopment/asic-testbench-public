<?php

namespace App\Infrastructure;

final class DhcpNetwork
{
    public function scope(string $directory, int $minimumPrefix = 24): string
    {
        $leases = $this->readLeases($directory, strict: true);
        if ($leases === null || $leases === []) {
            return '';
        }

        $networks = [];
        foreach ($leases as $lease) {
            if (preg_match('/^ADDRESS=([0-9.]+)\r?$/mD', $lease, $address) !== 1
                || preg_match('/^NETMASK=([0-9.]+)\r?$/mD', $lease, $mask) !== 1
                || ! self::isUsableIpv4($address[1])
                || filter_var($mask[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
                return '';
            }
            $ip = (int) ip2long($address[1]);
            $netmask = (int) ip2long($mask[1]);
            $bits = str_pad(decbin($netmask), 32, '0', STR_PAD_LEFT);
            if (preg_match('/^1+0*$/D', $bits) !== 1 || substr_count($bits, '1') < $minimumPrefix) {
                return '';
            }
            $networks[] = long2ip($ip & $netmask).'/'.substr_count($bits, '1');
        }
        $networks = array_values(array_unique($networks));

        return count($networks) === 1 ? $networks[0] : '';
    }

    /** @return list<string> */
    public function addresses(string $directory): array
    {
        $leases = $this->readLeases($directory, strict: false);
        if ($leases === null) {
            return [];
        }

        $addresses = [];
        foreach ($leases as $lease) {
            if (preg_match('/^ADDRESS=([0-9.]+)\r?$/mD', $lease, $address) === 1
                && self::isUsableIpv4($address[1])) {
                $addresses[] = $address[1];
            }
        }
        $addresses = array_values(array_unique($addresses));
        sort($addresses, SORT_STRING);

        return $addresses;
    }

    public static function isUsableIpv4(string $address): bool
    {
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            return false;
        }
        $ip = (int) ip2long($address);

        return $ip >= 0x01000000
            && ($ip >> 24) !== 127
            && ($ip & 0xFFFF0000) !== 0xA9FE0000
            && $ip < 0xE0000000;
    }

    /** @return list<string>|null */
    private function readLeases(string $directory, bool $strict): ?array
    {
        if ($directory === '' || ! is_dir($directory) || ! is_readable($directory)) {
            return null;
        }
        $paths = glob(rtrim($directory, '/').'/*') ?: [];
        if (count($paths) > 64) {
            return null;
        }

        $leases = [];
        foreach ($paths as $path) {
            if (! ctype_digit(basename($path))) {
                continue;
            }
            if (is_link($path) || ! is_file($path) || ! is_readable($path)) {
                if ($strict) {
                    return null;
                }

                continue;
            }
            $lease = @file_get_contents($path, false, null, 0, 4097);
            if ($lease === false || strlen($lease) > 4096) {
                if ($strict) {
                    return null;
                }

                continue;
            }
            $leases[] = $lease;
        }

        return $leases;
    }
}
