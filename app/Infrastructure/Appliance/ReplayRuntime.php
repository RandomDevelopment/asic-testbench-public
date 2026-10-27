<?php

namespace App\Infrastructure\Appliance;

use RuntimeException;

class ReplayRuntime
{
    /** @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function step(string $operation, array $context): array
    {
        if (config('appliance.mode') !== 'replay' || ! in_array($operation, ['prefetch', 'quiesce', 'migrate', 'health', 'rollback'], true)) {
            throw new RuntimeException('appliance_runtime_disabled');
        }
        if (config('appliance.replay_failure') === $operation) {
            throw new RuntimeException('synthetic_appliance_failure');
        }

        return ['mode' => 'replay', 'operation' => $operation, 'operation_id' => $context['id'], 'fence' => $context['fence'], 'manifest_hash' => $context['manifest_hash'], 'verified' => true, 'deployed' => false];
    }
}
