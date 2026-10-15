<?php

namespace App\Domain;

final class TelemetrySample
{
    public const VERSION = 'telemetry-1.0';

    public const PARSER = 'asicrs-telemetry-1.0';

    /** @return array<string, mixed> */
    public static function parse(string $json): array
    {
        $warnings = [];
        $envelope = null;
        try {
            if (strlen($json) > 65536) {
                throw new \JsonException('Telemetry payload exceeds its parser limit');
            }
            $envelope = CanonicalJson::decode($json, false);
            $data = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
            if (! is_array($data) || ! str_starts_with(ltrim($json), '{') || strlen($json) > 65536) {
                $data = [];
                $warnings[] = 'malformed_payload';
            }
        } catch (\JsonException) {
            $data = [];
            $warnings[] = 'malformed_payload';
        }
        $fields = [];
        $types = ['hashrate_ths' => ['number', 'TH/s'], 'rolling_hashrate_ths' => ['number', 'TH/s'], 'theoretical_hashrate_ths' => ['number', 'TH/s'], 'faults' => ['list', null], 'power_w' => ['number', 'W'], 'temperature_c' => ['number', 'C'], 'mining' => ['boolean', null], 'paused' => ['boolean', null], 'boards' => ['list', null], 'pools' => ['list', null], 'shares' => ['shares', 'shares'], 'messages' => ['list', null]];
        foreach ($types as $name => [$type, $unit]) {
            $value = $data[$name] ?? null;
            $valid = match ($type) {
                'number' => (is_int($value) || is_float($value)) && is_finite((float) $value) && $value >= 0 && $value <= 1000000,
                'boolean' => is_bool($value),
                'list' => is_array($envelope->{$name} ?? null) && is_array($value) && array_is_list($value) && count($value) <= 256,
                default => is_array($value) && is_int($value['accepted'] ?? null) && $value['accepted'] >= 0 && is_int($value['rejected'] ?? null) && $value['rejected'] >= 0,
            };
            $state = $warnings !== [] ? 'malformed' : (! array_key_exists($name, $data) ? 'absent' : ($value === null ? 'unreadable' : ($valid ? 'present' : 'malformed')));
            $fields[$name] = ['value' => $valid ? $value : null, 'state' => $state, 'unit' => $unit, 'path' => '$.'.$name];
        }
        foreach ($fields as $name => $field) {
            if ($field['state'] !== 'present') {
                $warnings[] = $name.':'.$field['state'];
            }
        }

        return ['schema_version' => self::VERSION, 'parser_version' => self::PARSER, 'fields' => $fields, 'warnings' => $warnings, 'complete' => $warnings === []];
    }
}
