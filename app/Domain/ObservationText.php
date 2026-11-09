<?php

namespace App\Domain;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

final class ObservationText
{
    public const VERSION = 'observation-text-1.0';

    /** Freeze a diagnostic assessment once, independently of the full profile evaluator.
     * @param  array<string, mixed>  $report
     * @return array<string, string>
     */
    public static function freeze(array $report): array
    {
        $faults = self::faults($report);
        $missing = self::missing($report);
        $status = $faults !== [] ? 'FAIL, miner-reported fault; diagnostic observation' : ($missing > 0 || $report['samples'] === [] ? 'INCOMPLETE, telemetry unavailable' : 'DIAGNOSTIC ONLY, no qualifying PASS');
        $content = self::render($report, $status);

        return ['template' => self::VERSION, 'status' => $status, 'content' => $content, 'sha256' => hash('sha256', $content), 'source_sha256' => hash('sha256', CanonicalJson::encode($report))];
    }

    /** @param array<string, mixed> $report */
    public static function read(array $report): string
    {
        if (isset($report['text_report'])) {
            $artifact = $report['text_report'];
            unset($report['text_report']);
            if (! is_array($artifact) || ! is_string($artifact['content'] ?? null) || hash('sha256', $artifact['content']) !== ($artifact['sha256'] ?? null) || hash('sha256', CanonicalJson::encode($report)) !== ($artifact['source_sha256'] ?? null)) {
                throw new InvalidArgumentException('Saved observation report integrity check failed.');
            }

            return $artifact['content'];
        }

        return self::render($report, self::text($report['outcome'] ?? null).'. Legacy saved outcome; no frozen diagnostic fault verdict.');
    }

    /** @param array<string, mixed> $report
     * @return list<string>
     */
    private static function faults(array $report): array
    {
        $faults = [];
        foreach ($report['samples'] as $sample) {
            if ($sample['mode'] !== $report['mode'] || ! is_array($sample['data'])) {
                continue;
            }
            $data = $sample['data'];
            if (in_array(strtolower($data['reported_state'] ?? ''), ['failure', 'failed', 'error', 'fault'], true)) {
                $faults[] = 'Miner reported '.self::text($data['reported_state']);
            }
            foreach ($data['boards'] ?? [] as $board) {
                if (! empty($board['reported_fault'])) {
                    $faults[] = 'HB'.self::text($board['chain'] ?? null).': '.self::text($board['reported_fault']);
                } elseif (in_array(strtolower($board['reported_state'] ?? ''), ['failure', 'failed', 'error', 'fault'], true)) {
                    $faults[] = 'HB'.self::text($board['chain'] ?? null).' reported '.self::text($board['reported_state']);
                }
            }
        }

        return array_values(array_unique($faults));
    }

    /** @param array<string, mixed> $report */
    private static function missing(array $report): int
    {
        return count(array_filter($report['samples'], fn ($sample) => $sample['mode'] !== $report['mode'] || ! is_array($sample['data'])));
    }

    /** @param array<string, mixed> $report */
    private static function render(array $report, string $status): string
    {
        $reading = [];
        $at = null;
        foreach ($report['samples'] as $sample) {
            if ($sample['mode'] === $report['mode'] && is_array($sample['data'])) {
                $reading = $sample['data'];
                $at = $sample['at'];
            }
        }
        $latest = $report['samples'] === [] ? [] : $report['samples'][array_key_last($report['samples'])];
        $boards = $reading['boards'] ?? [];
        $faulty = count(array_filter($boards, fn ($board) => ! empty($board['reported_fault']) || in_array(strtolower($board['reported_state'] ?? ''), ['failure', 'failed', 'error', 'fault'], true)));
        $boardStates = $boardHash = $temperatures = [];
        foreach ($boards as $board) {
            $label = 'HB'.self::text($board['chain'] ?? null);
            $boardStates[] = $label.' '.self::text($board['reported_state'] ?? null).', chips '.self::number($board['chips'] ?? $board['asic_count'] ?? null, 0);
            $boardHash[] = $label.' '.self::measure($board['hashrate_ths'] ?? null, 'TH/s');
            $temperatures[] = $label.' PCB '.self::measure($board['pcb_temp_c'] ?? null, 'C', 0).', chip '.self::measure($board['chip_temp_c'] ?? null, 'C', 0).', board sensor '.self::measure($board['temperature_c'] ?? null, 'C', 0);
        }
        $mac = $reading['mac'] ?? null;
        $suffix = is_string($mac) && preg_match('/^(?:[0-9a-f]{2}:){5}[0-9a-f]{2}$/iD', $mac) ? strtolower(str_replace(':', '', $mac)).', derived from reported MAC; configured worker not read' : 'unavailable';
        $rate = $reading['hashrate_ths'] ?? null;
        $power = $reading['power_w'] ?? null;
        $efficiency = is_numeric($rate) && $rate > 0 && is_numeric($power) ? self::measure($power / $rate, 'J/TH').', calculated from the same sample' : 'unavailable';
        $fans = $reading['fans_rpm'] ?? [];
        $faults = self::faults($report);
        $replay = $report['mode'] === 'replay';
        $lines = ['MINER TEST REPORT', 'Date: '.self::date($report['started_at']),
            'Source: '.($replay ? 'REPLAY, synthetic sample data; no hardware result' : 'LIVE, read-only observation'),
            'Unit: '.self::text($reading['model'] ?? null).' / sticker rating unavailable',
            'IP: '.self::text($report['address'] ?? null).'   MAC: '.self::text($mac),
            'Serial: '.self::text($reading['serial'] ?? null),
            'Firmware: '.self::text($reading['firmware_version'] ?? null).'   Build: '.self::text($reading['firmware_build'] ?? null),
            'Owner: unavailable   Control board: unavailable', 'Worker suffix: '.$suffix,
            'Runtime: '.self::number($report['elapsed_seconds'], 0).' s observation / '.self::measure($reading['uptime_seconds'] ?? null, 's', 0).' API uptime',
            'Latest sample: '.self::date($latest['at'] ?? null).', '.self::text($latest['mode'] ?? null),
            'Readings from: '.self::date($at).'   Samples: '.count($report['samples']).'; unavailable samples: '.self::missing($report), '',
            'Status: '.($replay ? 'SAMPLE REPLAY; simulated ' : '').$status,
            'Hashrate: '.self::measure($rate, 'TH/s').' current / unavailable target',
            'Power: '.self::measure($power, 'W', 0), 'Efficiency: '.$efficiency, '',
            'Boards: '.($boards === [] ? 'unavailable' : $faulty.'/'.count($boards).' with explicit fault reports; '.implode('; ', $boardStates)),
            'Other inactive boards are not confirmed bad.', 'Board hash: '.($boardHash === [] ? 'unavailable' : implode(', ', $boardHash)),
            'Temps: '.($temperatures === [] ? 'unavailable' : implode('; ', $temperatures)),
            'Fans: '.($fans === [] ? 'unavailable' : implode(' / ', array_map(fn ($rpm) => self::number($rpm, 0), $fans)).' RPM'), '',
            'Errors: '.($faults === [] ? 'none reported in retained readings; missing data does not prove absence of faults' : implode('; ', $faults)),
            'Fault light: unavailable', 'Warm-up: not tracked; no five-minute warm-up or stabilized test is established.',
            'Result: '.($replay ? 'Synthetic replay. ' : '').$status,
            'Qualification: observation only. A qualifying PASS requires 30 continuous healthy minutes under the full test profile.',
            'Miner stopped state: unverified. Configure, resume and stop the miner manually.', '',
            'Observation: '.self::text($report['id']).'   Saved outcome: '.self::text($report['outcome']),
            'Application: '.self::text($report['version']).'   Text template: '.self::VERSION];

        return implode("\n", $lines)."\n";
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) && (string) $value !== '' ? substr(json_encode((string) $value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 1, -1) : 'unavailable';
    }

    private static function number(mixed $value, int $decimals = 2): string
    {
        return (is_int($value) || is_float($value)) && is_finite((float) $value) ? number_format($value, $decimals, '.', '') : 'unavailable';
    }

    private static function measure(mixed $value, string $unit, int $decimals = 2): string
    {
        return $value === null ? 'unavailable' : self::number($value, $decimals).' '.$unit;
    }

    private static function date(?string $value): string
    {
        return $value === null ? 'unavailable' : (new DateTimeImmutable($value, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s T');
    }
}
