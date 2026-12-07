<?php

namespace App\Domain;

final class BenchTimeline
{
    /** @param array<string,mixed> $progress
     * @return array<string,mixed>
     */
    public static function advance(array $progress, string $stage, int $now, bool $claimed = false): array
    {
        $tail = array_key_last($progress['timeline'] ?? []);
        if ($tail === null || $progress['timeline'][$tail]['stage'] !== $stage || isset($progress['timeline'][$tail]['finished_at'])) {
            $progress = self::finish($progress, 'Complete', $now);
            $progress['timeline'][] = ['stage' => $stage, 'status' => 'Pending'];
            $tail = array_key_last($progress['timeline']);
        }
        if ($claimed) {
            $progress['timeline'][$tail]['started_at'] ??= $now;
            $progress['timeline'][$tail]['status'] = 'In progress';
        }

        return $progress;
    }

    /** @param array<string,mixed> $progress
     * @return array<string,mixed>
     */
    public static function finish(array $progress, string $status, int $now): array
    {
        $tail = array_key_last($progress['timeline'] ?? []);
        if ($tail !== null && ! isset($progress['timeline'][$tail]['finished_at'])) {
            $progress['timeline'][$tail]['finished_at'] = $now;
            $progress['timeline'][$tail]['status'] = $status;
        }

        return $progress;
    }

    public static function label(string $stage): string
    {
        return match ($stage) {
            'identify' => 'Identify and authenticate',
            'firmware_preflight' => 'Check firmware install readiness',
            'pools' => 'Set and verify bench pools',
            'sensors' => 'Check sensor settings',
            'restart' => 'Restart mining service',
            'reboot' => 'Reboot miner',
            'verify_preparation' => 'Wait for miner and verify settings',
            'resume' => 'Resume mining',
            'warm_up' => 'Warm up',
            'measuring' => 'Measure hashrate',
            'pause' => 'Request mining stop',
            'verify_stop' => 'Verify mining stopped',
            default => 'Bench step',
        };
    }

    /** @param array<string,mixed> $identity */
    public static function detected(array $identity): string
    {
        $firmware = $identity['family'] ?? 'unknown firmware';
        if ($firmware === 'vnish') {
            $brand = $identity['brand'] ?? '';
            $firmware = $brand === 'megaminer' ? 'MegaMiner VNish' : trim($brand.' VNish');
        }

        return ($identity['label'] ?? 'unknown model').' running '.trim($firmware.' '.($identity['version'] ?? ''));
    }

    public static function failureReason(string $code): ?string
    {
        return match ($code) {
            'auth_failed', 'authentication_failed' => 'Miner authentication failed. Verify the address and the credentials for its installed firmware, then retry.',
            'unreachable', 'miner_unavailable' => 'The miner did not respond. Check its power, network cable, and IPv4 address, then retry.',
            'unknown_firmware' => 'Bench could not identify the installed firmware. Check the model and firmware version in the miner interface.',
            'identity_changed' => 'The live identity changed. Check the physical miner and address.',
            'identity_unverified' => 'The exact miner identity could not be verified. Check the model, serial, and network address before retrying.',
            'destination_denied' => 'The address is outside the allowed miner destinations. Check the reviewed miner network and exclusions.',
            default => null,
        };
    }
}
