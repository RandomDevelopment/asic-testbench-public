<?php

namespace App\Infrastructure\MinerAgent;

use RuntimeException;

final class VnishReadback
{
    /** @param array<string, mixed> $info
     * @param  array<string, mixed>  $model
     * @return array<string, mixed>
     */
    public static function identity(string $address, array $info, array $model): array
    {
        $label = self::identifier($info['miner'] ?? $info['model'] ?? null);
        $family = strtolower(self::identifier($info['fw_name'] ?? null) ?? '');
        $brand = strtolower(self::identifier($info['build_name'] ?? null) ?? '');
        $version = self::identifier($info['fw_version'] ?? null);
        $identity = ['address' => $address, 'label' => $label, 'family' => $family, 'brand' => $brand, 'version' => $version];
        $code = self::model($info['model'] ?? null);
        if ($code === null || $family !== 'vnish' || $brand !== 'megaminer') {
            return $identity + ['supported' => false];
        }

        $network = $info['system']['network_status'] ?? [];
        $mac = self::mac($network['mac'] ?? null);
        $platform = self::identifier($info['platform'] ?? null);
        $serial = self::serial($info['serial'] ?? null);
        $modelSerial = self::serial($model['serial'] ?? null);
        $unit = $info['hr_measure'] ?? null;
        if ($mac === null || ($network['ip'] ?? null) !== $address || self::model($model['model'] ?? null) !== $code ||
            ($platform !== ($model['platform'] ?? null)) || ! in_array($platform, ['aml', 'bb', 'cv', 'stm', 'xil'], true) ||
            ($serial !== null && $modelSerial !== null && $serial !== $modelSerial) ||
            ! is_string($version) || ! preg_match('/^\d+\.\d+\.\d+(?:[-.][A-Za-z0-9.-]+)?$/D', $version) ||
            ($model['chain']['num_chains'] ?? null) !== 3 || ! in_array($unit, ['GH/s', 'MH/s'], true)) {
            throw new RuntimeException('identity_unverified');
        }
        $identity['label'] = $code === 's21' ? 'Bitmain Antminer S21' : 'Bitmain Antminer S19j Pro';

        $metering = $model['overclock']['power_metering'] ?? null;

        return $identity + ['supported' => true, 'mac' => $mac, 'model' => $code, 'serial' => $serial ?? $modelSerial,
            'board' => $platform, 'unit' => $unit, 'expected_boards' => 3, 'chips_per_board' => self::integer($model['chain']['chips_per_chain'] ?? null),
            'power_metering' => is_bool($metering) ? $metering : null];
    }

    public static function model(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $code = preg_replace('/^(?:bitmain[\s_-]+)?(?:antminer[\s_-]+)?/i', '', trim($value));

        return match (strtolower(str_replace([' ', '-', '_'], '', $code ?? ''))) {
            's21' => 's21',
            's19jpro' => 's19jpro',
            default => null,
        };
    }

    public static function mac(mixed $value): ?string
    {
        $mac = self::identifier($value);

        return $mac !== null && preg_match('/^(?:[a-f0-9]{2}:){5}[a-f0-9]{2}$/iD', $mac)
            && $mac !== '00:00:00:00:00:00' && (hexdec(substr($mac, 0, 2)) & 1) === 0 ? strtolower($mac) : null;
    }

    public static function serial(mixed $value): ?string
    {
        $serial = self::identifier($value);

        return $serial !== null && preg_match('/^[A-Za-z0-9._-]{3,80}$/D', $serial) && preg_match('/[A-Za-z1-9]/', $serial) &&
            ! in_array(strtolower($serial), ['unknown', 'unavailable', 'none', 'null', 'n/a', 'notavailable'], true) ? strtoupper($serial) : null;
    }

    public static function identifier(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^[a-z0-9 ._+():-]{1,120}$/iD', $value) ? trim($value) : null;
    }

    /** @param array<string, mixed> $summary
     * @param  array<string, mixed>  $status
     * @param  array<string, mixed>  $info
     * @param  array<string, mixed>  $identity
     * @param  list<array{url:string,user:string}>  $pools
     * @return array<string, mixed>
     */
    public static function sample(array $summary, array $status, array $info, array $identity, array $pools): array
    {
        $miner = $summary['miner'] ?? [];
        $state = self::identifier($status['miner_state'] ?? null);
        $snapshotState = self::identifier($miner['miner_status']['miner_state'] ?? null);
        $factor = $identity['unit'] === 'GH/s' ? 1000 : 1000000;
        $hash = self::number($miner['hr_realtime'] ?? $miner['instant_hashrate'] ?? null);
        $power = ($identity['power_metering'] ?? null) === false ? null : self::number($miner['power_consumption'] ?? null);
        if ($hash > 0 && $power === 0.0) {
            $power = null;
        }
        $boards = $fans = $poolStates = $faults = $messages = [];
        $activePool = false;
        $boardDetail = array_column(self::rows($summary['board_details'] ?? null), null, 'id');
        foreach (array_slice(self::rows($miner['chains'] ?? null), 0, 16) as $chain) {
            $id = self::integer($chain['id'] ?? null);
            if ($id === null || $id < 1 || $id > 16 || isset($boards[$id])) {
                throw new RuntimeException('invalid_board_evidence');
            }
            $boardState = self::identifier($chain['status']['state'] ?? null);
            $rate = self::number($chain['hashrate_rt'] ?? $chain['hr_realtime'] ?? null);
            $chips = self::integer($chain['chip_count'] ?? $chain['chips_detected'] ?? null);
            if ($chips === null && isset($boardDetail[$id]['chips']) && is_array($boardDetail[$id]['chips'])) {
                $chips = count(array_filter($boardDetail[$id]['chips'], fn ($chip) => is_array($chip) && self::number($chip['hr'] ?? null) > 0));
            }
            $expected = $identity['chips_per_board'];
            $indicators = [];
            foreach (['red', 'orange', 'grey'] as $indicator) {
                $indicators[$indicator] = self::integer($chain['chip_statuses'][$indicator] ?? null);
            }
            $fault = self::hardwareFault($chain['status']['description'] ?? null)
                ?? ($boardState === 'failure' && $snapshotState === 'mining' ? 'firmware reported a board failure' : null);
            if ($fault !== null && $boardState === 'failure') {
                $faults[] = 'HB'.$id.' '.$fault;
            }
            $boards[$id] = ['id' => $id, 'state' => $boardState, 'hashrate_ths' => $rate === null ? null : $rate / $factor,
                'active' => $boardState === 'mining' && $rate !== null && $rate > 0,
                'chips' => $chips, 'expected_chips' => $expected, 'chip_indicators' => $indicators,
                'pcb' => self::temperatures($chain['pcb_temp'] ?? null), 'chip' => self::temperatures($chain['chip_temp'] ?? null),
                'hardware_errors' => self::integer($chain['hw_errors'] ?? null)];
        }
        ksort($boards);
        foreach (array_slice(self::rows($miner['cooling']['fans'] ?? null), 0, 16) as $fan) {
            $id = self::integer($fan['id'] ?? null);
            $fans[] = ['id' => $id, 'rpm' => self::integer($fan['rpm'] ?? null), 'state' => self::identifier($fan['status'] ?? null)];
            if (($fan['status'] ?? null) === 'lost' && in_array($snapshotState, ['mining', 'failure'], true)) {
                $faults[] = $id === null ? 'Firmware reported a lost fan' : 'Fan '.($id + 1).' lost';
            }
        }
        foreach (array_slice(self::rows($miner['pools'] ?? null), 0, 16) as $pool) {
            $id = self::integer($pool['id'] ?? null);
            $type = self::identifier($pool['pool_type'] ?? null);
            $poolState = self::identifier($pool['status'] ?? null);
            $known = false;
            foreach ($pools as $configured) {
                $known = $known || (self::poolUrl($pool['url'] ?? null) === self::poolUrl($configured['url']) && ($pool['user'] ?? null) === $configured['user']);
            }
            $activePool = $activePool || ($known && $type === 'UserPool' && $poolState === 'active');
            $poolStates[] = ['id' => $id, 'type' => $type, 'status' => $poolState, 'configured_pool' => $known,
                'accepted' => self::integer($pool['accepted'] ?? null), 'rejected' => self::integer($pool['rejected'] ?? null), 'stale' => self::integer($pool['stale'] ?? null)];
        }

        foreach ([$status, $miner['miner_status'] ?? []] as $health) {
            $failureCode = self::integer($health['failure_code'] ?? null);
            $fault = self::hardwareFault($health['description'] ?? null);
            if ($failureCode !== null && $failureCode > 0) {
                $message = 'Firmware failure code '.$failureCode;
                $messages[] = $message;
                if ($state === 'mining' && $snapshotState === 'mining') {
                    $faults[] = $message;
                }
            }
            if ($fault !== null) {
                $faults[] = $fault;
            }
            if (strtolower(self::identifier($health['description'] ?? null) ?? '') === 'resume mining failed') {
                $messages[] = 'Resume mining failed';
            }
        }
        foreach (self::rows($summary['messages'] ?? $miner['messages'] ?? null) as $message) {
            $severity = self::identifier($message['severity'] ?? $message['level'] ?? null);
            $fault = self::hardwareFault($message['message'] ?? $message['description'] ?? null);
            if (in_array(strtolower($severity ?? ''), ['critical', 'fatal', 'error'], true)) {
                $faults[] = $fault ?? 'Firmware reported a critical error';
            }
        }

        return ['reported_state' => $state, 'summary_state' => $snapshotState,
            'mining_seconds' => self::integer($miner['miner_status']['miner_state_time'] ?? null),
            'runtime_seconds' => self::uptime($info['system']['uptime'] ?? null),
            'restart_count' => self::integer($miner['restart_count'] ?? null),
            'hashrate_ths' => $hash === null ? null : $hash / $factor, 'power_w' => $power,
            'efficiency' => $hash !== null && $hash > 0 && $power !== null && $power > 0 ? $power * $factor / $hash : null,
            'boards' => array_values($boards), 'fans' => $fans, 'pools' => $poolStates, 'active_pool' => $activePool,
            'faults' => array_values(array_unique($faults)), 'messages' => array_values(array_unique($messages)),
            'hardware_errors' => self::integer($miner['hw_errors'] ?? null), 'fault_light' => null];
    }

    public static function poolUrl(mixed $url): ?string
    {
        if (! is_string($url) || ! preg_match('~^(?:(stratum\+(?:tcp|ssl))://)?([A-Za-z0-9.-]+|\[[a-fA-F0-9:]+\]):([1-9][0-9]{0,4})$~D', $url, $parts) || (int) $parts[3] > 65535) {
            return null;
        }

        return ($parts[1] ?: 'stratum+tcp').'://'.strtolower($parts[2]).':'.$parts[3];
    }

    public static function hardwareFault(mixed $description): ?string
    {
        if (! is_string($description)) {
            return null;
        }

        return match (true) {
            preg_match('/failed to detect asic chips/i', $description) === 1 => 'failed to detect ASIC chips',
            preg_match('/overheat|over.temperature|thermal.*protection/i', $description) === 1 => 'thermal protection fault',
            preg_match('/(?:fan.*(?:lost|fault|fail|missing|low speed)|(?:lost|failed|missing).*fan)/i', $description) === 1 => 'fan protection fault',
            preg_match('/(?:psu|power supply|voltage).*(?:fault|fail|protection|out of range)/i', $description) === 1 => 'power protection fault',
            preg_match('/(?:hashboard|chain).*(?:disconnect|broken|failure)/i', $description) === 1 => 'hashboard protection fault',
            default => null,
        };
    }

    /** @return list<string> */
    public static function logFaults(string $body, int $resumeAt, int $observedAt): array
    {
        // Backlog without a trustworthy timestamp cannot identify the current fault.
        preg_match_all('/^(?:\[)?(\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2}))[^\r\n]*?ERROR: chain#([1-3]) - failed to detect ASIC chips\b/im', $body, $matches, PREG_SET_ORDER);
        $faults = [];
        foreach ($matches as [, $stamp, $chain]) {
            $at = strtotime($stamp);
            if ($at !== false && $at >= $resumeAt && $at <= $observedAt) {
                $faults[] = 'HB'.$chain.' failed to detect ASIC chips';
            }
        }

        return array_values(array_unique($faults));
    }

    private static function number(mixed $value): ?float
    {
        return (is_int($value) || is_float($value)) && is_finite((float) $value) && $value >= 0 && $value <= 1e12 ? (float) $value : null;
    }

    private static function integer(mixed $value): ?int
    {
        return is_int($value) && $value >= 0 ? $value : null;
    }

    private static function uptime(mixed $value): ?int
    {
        if (is_int($value)) {
            return self::integer($value);
        }
        if (! is_string($value) || ! preg_match('/^(?:(\d{1,5}) days?,\s*)?(\d{1,5}):([0-5]\d)(?::([0-5]\d))?$/D', trim($value), $parts)) {
            return null;
        }

        return (int) $parts[1] * 86400 + (int) $parts[2] * 3600 + (int) $parts[3] * 60 + (int) ($parts[4] ?? 0);
    }

    /** @return list<array<string, mixed>> */
    private static function rows(mixed $value): array
    {
        return is_array($value) && array_is_list($value) ? array_values(array_filter($value, is_array(...))) : [];
    }

    /** @return array{min:int,max:int}|null */
    private static function temperatures(mixed $value): ?array
    {
        return is_array($value) && is_int($value['min'] ?? null) && is_int($value['max'] ?? null) && $value['min'] <= $value['max'] &&
            $value['min'] >= -40 && $value['max'] <= 200 ? ['min' => $value['min'], 'max' => $value['max']] : null;
    }
}
