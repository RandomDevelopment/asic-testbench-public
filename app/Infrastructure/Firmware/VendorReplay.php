<?php

namespace App\Infrastructure\Firmware;

use App\Domain\CanonicalJson;
use App\Domain\WorkflowFailure;
use Closure;

final class VendorReplay
{
    public const VERSION = 'synthetic-vendor-output-1.0';

    public int $calls = 0;

    public function __construct(private ?Closure $exchange = null) {}

    /** @param array<string, mixed> $invocation
     * @return array<string, mixed>
     */
    public function exchange(array $invocation, int $deadlineMs, Closure $cancelled): array
    {
        $this->calls++;

        return $this->exchange === null ? self::fixture($invocation) : ($this->exchange)($invocation, $deadlineMs, $cancelled);
    }

    /** @param array<string, mixed> $invocation
     * @return array<string, mixed>
     */
    public static function fixture(array $invocation, string $scenario = 'success'): array
    {
        if (! in_array($scenario, ['success', 'failure', 'interrupted', 'timeout', 'ambiguous', 'firmware_mismatch', 'identity_mismatch', 'no_reboot', 'no_rediscovery'], true)) {
            throw new WorkflowFailure('unsupported');
        }
        $outcome = in_array($scenario, ['failure', 'interrupted', 'timeout', 'ambiguous'], true) ? $scenario : 'success';
        $artifact = $invocation['artifact'];
        $readback = ['identity' => array_replace($invocation['target'], ['firmware_family' => $artifact['family'], 'firmware_version' => $artifact['version']]),
            'firmware' => array_intersect_key($artifact, array_flip(['family', 'version', 'distributor', 'control_board', 'sha256']))];
        if ($scenario === 'firmware_mismatch') {
            $readback['firmware']['version'] = 'synthetic-wrong';
        }
        if ($scenario === 'identity_mismatch') {
            $readback['identity']['mac_address'] = '020000000002';
        }
        $stages = [$invocation['operation'], 'reboot', 'rediscover', 'verify'];
        if (in_array($scenario, ['no_reboot', 'no_rediscovery'], true)) {
            $stages = array_values(array_diff($stages, [$scenario === 'no_reboot' ? 'reboot' : 'rediscover']));
        }

        return ['schema_version' => self::VERSION, 'source_class' => 'synthetic', 'execution_key' => $invocation['execution_key'],
            'invocation_sha256' => hash('sha256', CanonicalJson::encode($invocation)), 'outcome' => $outcome,
            'exit_code' => match ($outcome) {
                'success' => 0, 'failure' => 1, default => null
            }, 'elapsed_ms' => 4,
            'completed_stages' => $outcome === 'success' ? $stages : [$invocation['operation']],
            'stdout' => 'synthetic: '.$outcome, 'stderr' => '', 'readback' => $outcome === 'success' ? $readback : null];
    }
}
