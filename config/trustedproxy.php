<?php

$proxies = array_values(array_filter(array_map('trim', explode(',', (string) env('TRUSTED_PROXIES', ''))), static fn (string $proxy) => $proxy !== ''));
foreach ($proxies as $proxy) {
    $parts = explode('/', $proxy);
    $maximum = str_contains($parts[0], ':') ? 128 : 32;
    if (! filter_var($parts[0], FILTER_VALIDATE_IP) || count($parts) > 2
        || (isset($parts[1]) && (! ctype_digit($parts[1]) || (int) $parts[1] < 1 || (int) $parts[1] > $maximum))) {
        throw new InvalidArgumentException('TRUSTED_PROXIES requires explicit IP addresses or CIDRs and cannot trust every address.');
    }
}

return ['proxies' => $proxies];
