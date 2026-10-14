<?php

namespace App\Infrastructure\MinerAgent;

use Closure;

final class Client
{
    public function __construct(private Closure $transport, private string $credential, private Closure $clock, private string $apiVersion = Contract::VERSION) {}

    /** @return array<string, mixed> */
    public function read(string $operation, ?string $target, string $correlationId, int $replayTimeMs = 366000, int $timeoutMs = 5000, ?Closure $cancelled = null): array
    {
        $now = ($this->clock)();
        $request = ['api_version' => $this->apiVersion, 'correlation_id' => $correlationId, 'operation' => $operation, 'target' => $target, 'deadline_ms' => $now + $timeoutMs, 'timeout_ms' => $timeoutMs, 'cancelled' => false, 'replay_time_ms' => $replayTimeMs, 'max_age_ms' => $this->apiVersion === Contract::TARGET_VERSION ? 0 : 30000];
        Contract::request($request, $now);
        Contract::checkpoint($request, $now, $cancelled !== null && $cancelled());
        if (strlen($this->credential) < 32) {
            throw new Failure('unauthenticated');
        }
        try {
            $json = ($this->transport)(json_encode($request, JSON_THROW_ON_ERROR), 'Bearer '.$this->credential, $timeoutMs);
        } catch (\Throwable $failure) {
            Contract::checkpoint($request, ($this->clock)(), $cancelled !== null && $cancelled());
            if ($failure instanceof Failure && in_array($failure->getMessage(), ['timeout', 'cancelled', 'malformed_result'], true)) {
                throw new Failure($failure->getMessage());
            }
            throw new Failure('transport_error');
        }
        $receivedAtMs = ($this->clock)();
        Contract::checkpoint($request, $receivedAtMs, $cancelled !== null && $cancelled());
        if (! is_string($json)) {
            throw new Failure('malformed_result');
        }

        return Contract::response($json, $request, $receivedAtMs);
    }
}
