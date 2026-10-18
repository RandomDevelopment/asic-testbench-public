<?php

namespace App\Domain;

final class StoppedEvidence
{
    public const VERSION = 'stopped-evidence-1.0';

    /** @param array<string, mixed> $reading
     * @param  array<string, mixed>  $expected
     * @return array{state: string, reason: string}
     */
    public static function assess(array $reading, array $expected, int $notBeforeMs, int $nowMs): array
    {
        $attention = ['state' => 'attention_required', 'reason' => 'missing_stop_evidence'];
        $keys = ['schema_version', 'source_class', 'observed_at_ms', 'identity', 'runtime', 'capabilities', 'hashrate_ths', 'power_w', 'fan_rpm', 'read_refs'];
        if (array_diff(array_keys($reading), $keys) || array_diff($keys, array_keys($reading)) || $reading['schema_version'] !== self::VERSION || ! in_array($reading['source_class'], ['synthetic', 'sanitized-capture'], true) || ! is_array($reading['identity']) || ! is_array($reading['runtime']) || ! is_array($reading['capabilities']) || ! is_int($reading['observed_at_ms']) || ! is_array($reading['read_refs']) || ! array_is_list($reading['read_refs']) || count($reading['read_refs']) !== 3) {
            return $attention;
        }
        if ($reading['observed_at_ms'] < $notBeforeMs || $reading['observed_at_ms'] > $nowMs) {
            return ['state' => 'attention_required', 'reason' => 'stale_stop_evidence'];
        }
        foreach ($reading['read_refs'] as $ref) {
            if (! is_array($ref) || array_diff(array_keys($ref), ['ref', 'sha256']) || ! is_string($ref['ref'] ?? null) || ! preg_match('#^target-read-artifacts/[0-7][0-9A-HJKMNP-TV-Z]{25}$#D', $ref['ref']) || ! is_string($ref['sha256'] ?? null) || ! preg_match('/^[a-f0-9]{64}$/D', $ref['sha256'])) {
                return $attention;
            }
        }
        if (count(array_unique(array_column($reading['read_refs'], 'ref'))) !== 3) {
            return $attention;
        }
        try {
            TargetManifest::assertMatches($expected, $reading['identity']);
        } catch (WorkflowFailure|\InvalidArgumentException) {
            return ['state' => 'attention_required', 'reason' => 'target_mismatch'];
        }
        if (array_diff(array_keys($reading['runtime']), ['mining', 'paused']) || ($reading['runtime']['mining'] ?? null) !== false || ($reading['runtime']['paused'] ?? null) !== true) {
            return ['state' => 'attention_required', 'reason' => 'not_stopped'];
        }
        if (array_diff(array_keys($reading['capabilities']), ['hashrate', 'power', 'fans']) || array_diff(['hashrate', 'power', 'fans'], array_keys($reading['capabilities']))) {
            return $attention;
        }
        foreach (['hashrate' => 'hashrate_ths', 'power' => 'power_w', 'fans' => 'fan_rpm'] as $capability => $field) {
            $supported = $reading['capabilities'][$capability];
            $value = $reading[$field];
            if (! is_bool($supported) || (! $supported && $value !== null)) {
                return $attention;
            }
            if (! $supported) {
                continue;
            }
            if ($field === 'fan_rpm') {
                if (! is_array($value) || ! array_is_list($value) || $value === [] || count($value) > 16) {
                    return $attention;
                }
                foreach ($value as $rpm) {
                    if (! is_int($rpm) || $rpm < 0 || $rpm > 100000) {
                        return $attention;
                    }
                }
            } elseif ((! is_int($value) && ! is_float($value)) || ! is_finite((float) $value) || $value < 0 || $value > 1000000) {
                return $attention;
            } elseif ($value != 0) {
                return ['state' => 'attention_required', 'reason' => 'not_stopped'];
            }
        }

        return ['state' => 'verified_stopped', 'reason' => 'stop_verified'];
    }
}
