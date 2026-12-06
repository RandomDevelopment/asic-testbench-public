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

    /** @param array<string,mixed> $report
     * @return array<string,string>
     */
    public static function freezeBench(array $report): array
    {
        $identity = $report['identity'];
        $reading = $report['readback'] ?? [];
        $boards = $reading['boards'] ?? [];
        $active = count(array_filter($boards, fn ($board) => $board['active']));
        $counts = $hashrates = [];
        foreach ($boards as $board) {
            $label = 'HB'.$board['id'];
            $counts[] = $label.' '.self::number($board['chips'], 0).'/'.self::number($board['expected_chips'], 0);
            $hashrates[] = $label.' '.self::measure($board['hashrate_ths'], 'TH/s');
        }
        $ranges = [];
        foreach (['pcb' => 'PCB', 'chip' => 'chip'] as $key => $label) {
            $values = array_filter(array_column($boards, $key), is_array(...));
            if ($values !== []) {
                $ranges[] = $label.' '.min(array_column($values, 'min')).'-'.max(array_column($values, 'max')).' C';
            }
        }
        $fans = array_filter(array_column($reading['fans'] ?? [], 'rpm'), is_int(...));
        $status = match ($report['outcome']) {
            'BLOCKED' => $report['measured_samples'] === 0 ? 'BLOCKED - TEST NOT RUN' : 'BLOCKED - TEST INCOMPLETE',
            'UNRATED' => 'UNRATED - STICKER RATING REQUIRED',
            default => $report['outcome'],
        };
        $platform = match ($identity['board']) {
            'aml' => 'AMLogic', 'bb' => 'BeagleBone', 'cv' => 'Cvitek', 'stm' => 'STM', 'xil' => 'Xilinx',
            default => $identity['board'],
        };
        $date = (new DateTimeImmutable($report['started_at'], new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone($report['timezone']))->format('Y-m-d H:i T');
        $errors = array_values(array_unique(array_merge($report['errors'], $reading['messages'] ?? [])));
        $lines = [
            'MINER TEST REPORT',
            'Date: '.$date,
            'Unit: '.$identity['label'].($report['rating'] === null ? '' : ' '.self::rating($report['rating']).'T'),
            'IP: '.$identity['address'],
            'MAC: '.strtoupper($identity['mac']),
            'Serial: '.self::text($identity['serial']),
            'Firmware: MegaMiner VNish '.$identity['version'],
            'Owner: '.self::text($report['owner']),
            'Control board: '.$platform,
            'Worker suffix: '.str_replace(':', '', $identity['mac']),
            'Runtime: '.intdiv($report['elapsed_seconds'], 60).' min',
            'Status: '.$status,
            'Hashrate: '.self::measure($reading['hashrate_ths'] ?? null, 'TH/s').' current / '.self::measure($report['rating'], 'TH/s').' target',
            'Power: '.(($identity['power_metering'] ?? null) === false ? 'not metered by miner API' : self::measure($reading['power_w'] ?? null, 'W', 0)),
            'Efficiency: '.self::measure($reading['efficiency'] ?? null, 'J/TH'),
            'Boards: '.$active.'/'.$identity['expected_boards'].' active'.($counts === [] ? '' : ', chips '.implode('; ', $counts)),
            'Board hash: '.($hashrates === [] ? 'unavailable' : implode(', ', $hashrates)),
            'Temps: '.($ranges === [] ? 'unavailable' : implode(', ', $ranges)),
            'Fans: '.($fans === [] ? 'unavailable' : implode(' / ', $fans).' RPM'),
            'Errors: '.($errors === [] ? 'none reported' : implode('; ', $errors)),
            'Fault light: not available from API',
        ];
        if ($status === 'FAIL') {
            $lines[] = 'Result: '.$report['reason'];
        }

        $content = implode("\n", $lines)."\n";

        return ['template' => 'megaminer-test-sheet-1.0', 'status' => $status, 'content' => $content, 'sha256' => hash('sha256', $content),
            'source_sha256' => hash('sha256', CanonicalJson::encode($report))];
    }

    private static function rating(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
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
        $faultStates = ['failure', 'failed', 'error', 'errored', 'fault'];
        $faultSeverities = ['error', 'errored', 'critical', 'fatal', 'failure', 'failed', 'fault'];
        $faults = [];
        foreach ($report['samples'] as $sample) {
            if ($sample['mode'] !== $report['mode'] || ! is_array($sample['data'])) {
                continue;
            }
            $data = $sample['data'];
            if (is_string($data['reported_state'] ?? null) && in_array(strtolower($data['reported_state']), $faultStates, true)) {
                $faults[] = 'Miner reported '.self::text($data['reported_state']);
            }
            foreach (is_array($data['boards'] ?? null) ? $data['boards'] : [] as $board) {
                if (! is_array($board)) {
                    continue;
                }
                if (! empty($board['reported_fault'])) {
                    $faults[] = 'HB'.self::text($board['chain'] ?? null).': '.self::text($board['reported_fault']);
                } elseif (is_string($board['reported_state'] ?? null) && in_array(strtolower($board['reported_state']), $faultStates, true)) {
                    $faults[] = 'HB'.self::text($board['chain'] ?? null).' reported '.self::text($board['reported_state']);
                }
            }
            foreach (is_array($data['messages'] ?? null) ? $data['messages'] : [] as $message) {
                if (! is_array($message)) {
                    continue;
                }
                $severity = $message['severity'] ?? $message['level'] ?? null;
                if (! is_string($severity) || ! in_array(strtolower(trim($severity)), $faultSeverities, true)) {
                    continue;
                }
                $detail = $message['message'] ?? $message['text'] ?? $message['description'] ?? null;
                if (is_string($detail) && trim($detail) !== '') {
                    $faults[] = self::text(trim($detail));
                } elseif (is_scalar($message['code'] ?? null) && trim((string) $message['code']) !== '') {
                    $faults[] = 'Miner error code '.self::text(trim((string) $message['code']));
                } else {
                    $faults[] = 'Miner reported '.self::text(trim($severity));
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
    private static function messagesTruncated(array $report): bool
    {
        foreach ($report['samples'] as $sample) {
            if ($sample['mode'] === $report['mode'] && is_array($sample['data']) && ($sample['data']['messages_truncated'] ?? false) === true) {
                return true;
            }
        }

        return false;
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
        $truncatedMessages = self::messagesTruncated($report);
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
            'Errors: '.($faults === [] ? 'none reported in retained readings; '.($truncatedMessages ? 'miner messages were truncated; ' : '').'missing data does not prove absence of faults' : implode('; ', $faults).($truncatedMessages ? '; additional miner messages truncated' : '')),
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
