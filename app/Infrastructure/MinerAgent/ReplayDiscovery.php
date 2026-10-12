<?php

namespace App\Infrastructure\MinerAgent;

use Closure;

class ReplayDiscovery
{
    /** @return array<string, mixed>|null */
    public function read(string $address, string $correlation, int $timeoutMs, Closure $cancelled): ?array
    {
        // These two synthetic locations deliberately replay the same device.
        if (! in_array($address, ['192.0.2.1', '192.0.2.2'], true)) {
            return null;
        }
        $credential = bin2hex(random_bytes(32));
        $clock = fn () => (int) floor(microtime(true) * 1000);
        $agent = new ReplayAgent(base_path('tests/fixtures/s21/healthy-pass.json'), $credential, $clock, $cancelled);
        $client = new Client(fn (string $body, string $authorization) => $agent->handle($body, $authorization), $credential, $clock);

        return $client->read('observation', Contract::FIXTURE, $correlation, timeoutMs: $timeoutMs, cancelled: $cancelled);
    }
}
