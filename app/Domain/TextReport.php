<?php

namespace App\Domain;

final class TextReport
{
    /** @param array<string, mixed> $data */
    public static function render(array $data, string $audience): string
    {
        return implode("\n", self::lines($data, $audience))."\n";
    }

    /** The PDF template consumes the same factual lines.
     * @param  array<string, mixed>  $data
     * @return list<string>
     */
    public static function lines(array $data, string $audience): array
    {
        $view = ReportData::project($data, $audience);
        $lines = ['ASIC Testbench report', 'Audience: '.$audience, 'Text template: '.$data['templates']['text'], 'Report: '.$data['report_id'], 'Version: '.$data['version'], 'Snapshot SHA256: '.hash('sha256', CanonicalJson::encode($data))];
        foreach (['issued_at', 'supersedes_id', 'change', 'run', 'identity', 'physical_facts', 'firmware', 'profile', 'configuration', 'evaluation', 'components', 'print', 'safety', 'physical_source', 'evidence', 'internal'] as $section) {
            if (array_key_exists($section, $view)) {
                $lines[] = '';
                self::flatten($lines, $section, $view[$section]);
            }
        }

        return $lines;
    }

    /** @param list<string> $lines */
    private static function flatten(array &$lines, string $path, mixed $value): void
    {
        if (is_array($value) && array_key_exists('state', $value) && array_key_exists('value', $value) && count($value) === 2) {
            if ($value['state'] !== 'known') {
                $lines[] = $path.': ['.$value['state'].']';

                return;
            }
            self::flatten($lines, $path, $value['value']);

            return;
        }
        if (is_array($value) && $value !== []) {
            if (! array_is_list($value)) {
                ksort($value, SORT_STRING);
            }
            foreach ($value as $key => $child) {
                $segment = substr(json_encode((string) $key, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 1, -1);
                self::flatten($lines, $path.'.'.$segment, $child);
            }

            return;
        }
        $unit = '';
        if (is_int($value) || is_float($value)) {
            $unit = match (true) {
                str_ends_with($path, '_ms') => ' ms',
                str_ends_with($path, '_seconds') => ' s',
                str_ends_with($path, '.count') => '',
                str_contains($path, 'hashrate_ths') => ' TH/s',
                str_contains($path, 'power_w') => ' W',
                str_contains($path, 'temperature_c') => ' C',
                default => '',
            };
        }
        $printed = match (true) {
            $value === null => '[unknown]',
            $value === [] => '[none]',
            is_string($value) => substr(json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 1, -1),
            default => CanonicalJson::encode($value),
        };
        $lines[] = $path.': '.$printed.$unit;
    }
}
