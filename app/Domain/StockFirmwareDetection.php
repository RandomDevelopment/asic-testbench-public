<?php

namespace App\Domain;

use InvalidArgumentException;

final class StockFirmwareDetection
{
    public const VERSION = 'stock-detection-1.0';

    public const PARSER = 'stock-signatures-1.2';

    /** @param array<string, mixed> $artifact
     * @return array<string, mixed>
     */
    public static function parse(string $json, array $artifact, string $format = 'asicrs'): array
    {
        self::artifact($json, $artifact);
        if (! in_array($format, ['asicrs', 'bitmain-system-info'], true)) {
            throw new InvalidArgumentException('Unsupported firmware observation format.');
        }
        $paths = $format === 'asicrs'
            ? ['family' => ['firmware'], 'version' => ['firmware_version'], 'model' => ['model'], 'control_board' => ['control_board'], 'make' => ['make']]
            : ['family' => ['fw_name'], 'version' => ['system_filesystem_version'], 'model' => ['minertype'], 'control_board' => ['platform'], 'make' => ['manufacturer']];
        $paths += ['fw_name' => ['fw_name'], 'build_name' => ['build_name'], 'firmware_family' => ['firmware_family']];
        $warnings = [];
        try {
            if (strlen($json) > 65536) {
                throw new \JsonException('Oversized firmware observation.');
            }
            $data = CanonicalJson::decode($json, false);
            if (! $data instanceof \stdClass) {
                throw new \JsonException('Firmware observation must be an object.');
            }
        } catch (\JsonException) {
            $data = new \stdClass;
            $warnings[] = 'malformed_payload';
        }
        $fields = [];
        foreach ($paths as $name => $path) {
            $value = $data;
            foreach ($path as $part) {
                $value = $value instanceof \stdClass ? ($value->{$part} ?? null) : null;
            }
            if ($name === 'control_board' && $value instanceof \stdClass) {
                $path[] = 'name';
                $value = $value->name ?? null;
            }
            $valid = is_string($value) && strlen($value) > 0 && strlen($value) <= 80 && preg_match('/^[\x20-\x7e]+$/D', $value);
            $fields[$name] = ['value' => $valid ? $value : null, 'raw' => $value, 'path' => '$.'.implode('.', $path), 'state' => $value === null ? 'unknown' : ($valid ? 'present' : 'malformed')];
            if ($fields[$name]['state'] === 'malformed') {
                $warnings[] = $name.':malformed';
            }
        }
        $version = $fields['version']['value'];
        $model = $fields['model']['value'];
        $stock = false;
        $otherFamily = false;
        $aftermarket = preg_match('/vnish|braiins|luxos|megaminer/i', $version ?? '') === 1;
        foreach (['family', 'fw_name', 'firmware_family', 'build_name'] as $label) {
            $value = strtolower($fields[$label]['value'] ?? '');
            $aftermarket = $aftermarket || preg_match('/vnish|braiins|luxos|megaminer/i', $value) === 1;
            if ($label !== 'build_name' && $value !== '') {
                $isStock = in_array($value, ['stock', 'bitmain', 'bitmain stock'], true);
                $stock = $stock || $isStock;
                $otherFamily = $otherFamily || ! $isStock;
            }
        }
        $productVersion = $version !== null && preg_match('/^FR-[0-9]+\.[0-9]+(?:\.[0-9]+)?\([0-9]{6}-([A-Za-z0-9+_-]+)\)$/D', $version, $versionParts) === 1;
        $signatures = [];
        if ($stock) {
            $signatures[] = 'explicit_stock_family';
        }
        if ($productVersion) {
            $signatures[] = 'bitmain_product_version';
        }
        if ($aftermarket) {
            $signatures[] = 'aftermarket_label';
        }
        $modelMatch = ! $productVersion || $model === null || self::model($model) === self::model($versionParts[1]);
        $make = strtolower($fields['make']['value'] ?? '');
        if (($stock && ($aftermarket || $otherFamily)) || ($stock && $make !== '' && $make !== 'bitmain') || ! $modelMatch) {
            $confidence = 'conflicting';
        } elseif ($warnings !== []) {
            $confidence = 'unknown';
        } elseif ($aftermarket || $otherFamily) {
            $confidence = 'unsupported';
        } elseif ($version !== null && ! $productVersion) {
            $confidence = 'unsupported';
        } elseif ($stock && $productVersion) {
            $confidence = 'confirmed';
        } elseif ($stock || ($productVersion && $make === 'bitmain')) {
            $confidence = 'probable';
        } else {
            $confidence = 'unknown';
        }

        return [
            'schema_version' => self::VERSION,
            'parser_version' => self::PARSER,
            'format' => $format,
            'family' => in_array($confidence, ['confirmed', 'probable'], true) ? 'stock' : null,
            'confidence' => $confidence,
            'version' => $version,
            'model' => $model,
            'control_board' => $fields['control_board']['value'],
            'compatibility' => 'unverified',
            'fields' => $fields,
            'signatures' => $signatures,
            'warnings' => $warnings,
            'evidence' => $artifact,
        ];
    }

    private static function model(string $name): string
    {
        $model = strtolower($name);
        $model = str_starts_with($model, 'antminer ') ? substr($model, 9) : $model;

        return match ($model) {
            's19j pro' => 's19jpro',
            's21 pro' => 's21pro',
            default => $model,
        };
    }

    /** @param array<string, mixed> $artifact */
    private static function artifact(string $json, array $artifact): void
    {
        $keys = ['ref', 'sha256', 'source_class', 'parser_version'];
        if (array_diff(array_keys($artifact), $keys) || array_diff($keys, array_keys($artifact))
            || ! is_string($artifact['ref']) || ! preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._\/-]{0,159}$/D', $artifact['ref'])
            || ! is_string($artifact['sha256']) || ! hash_equals(hash('sha256', $json), $artifact['sha256'])
            || ! in_array($artifact['source_class'], ['synthetic', 'sanitized-capture', 'live-read'], true)
            || ! is_string($artifact['parser_version']) || ! preg_match('/^[a-zA-Z0-9._-]{1,80}$/D', $artifact['parser_version'])) {
            throw new InvalidArgumentException('Invalid firmware evidence reference.');
        }
    }
}
