<?php

namespace App\Infrastructure;

final class DhcpNetwork
{
    public function scope(string $directory): string
    {
        if ($directory === '' || ! is_dir($directory) || ! is_readable($directory)) {
            return '';
        }
        $paths = glob(rtrim($directory, '/').'/*') ?: [];
        if (count($paths) > 64) {
            return '';
        }
        $networks = [];
        foreach ($paths as $path) {
            if (! ctype_digit(basename($path))) {
                continue;
            }
            if (is_link($path) || ! is_file($path) || ! is_readable($path)) {
                return '';
            }
            $lease = @file_get_contents($path, false, null, 0, 4097);
            if ($lease === false || strlen($lease) > 4096
                || preg_match('/^ADDRESS=([0-9.]+)\r?$/mD', $lease, $address) !== 1
                || preg_match('/^NETMASK=([0-9.]+)\r?$/mD', $lease, $mask) !== 1
                || filter_var($address[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false
                || filter_var($mask[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
                return '';
            }
            $ip = (int) ip2long($address[1]);
            $netmask = (int) ip2long($mask[1]);
            $bits = str_pad(decbin($netmask), 32, '0', STR_PAD_LEFT);
            if (preg_match('/^1{24,32}0*$/D', $bits) !== 1 || $ip < 0x01000000
                || ($ip >> 24) === 127 || ($ip & 0xFFFF0000) === 0xA9FE0000 || $ip >= 0xE0000000) {
                return '';
            }
            $networks[] = long2ip($ip & $netmask).'/'.substr_count($bits, '1');
        }
        $networks = array_values(array_unique($networks));

        return count($networks) === 1 ? $networks[0] : '';
    }
}
