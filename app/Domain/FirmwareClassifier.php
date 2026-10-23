<?php

namespace App\Domain;

use InvalidArgumentException;

final class FirmwareClassifier
{
    public const VERSION = 'firmware-detection-1.0';

    public const PARSER = 'firmware-classifier-1.2';

    /** @param array<string, mixed> $artifact
     * @return array<string, mixed>
     */
    public static function parse(string $json, array $artifact, string $format = 'asicrs'): array
    {
        if (! in_array($format, ['asicrs', 'bitmain-system-info', 'vnish-info', 'observation'], true)) {
            throw new InvalidArgumentException('Unsupported firmware observation format.');
        }
        // Keep the stock detector's byte integrity, size and duplicate-member checks.
        $stock = StockFirmwareDetection::parse($json, $artifact, $format === 'bitmain-system-info' ? $format : 'asicrs');
        $data = in_array('malformed_payload', $stock['warnings'], true) ? new \stdClass : CanonicalJson::decode($json, false);
        $paths = match ($format) {
            'vnish-info' => ['family' => 'fw_name', 'version' => 'fw_version', 'model' => 'model', 'control_board' => 'platform'],
            'observation' => ['family' => 'firmware_family', 'version' => 'firmware_version', 'model' => 'model', 'control_board' => 'control_board'],
            default => [],
        };
        $fields = $stock['fields'];
        foreach ($paths + ['firmware' => 'firmware', 'fw_name' => 'fw_name', 'firmware_family' => 'firmware_family', 'build_name' => 'build_name', 'distributor' => 'distributor'] as $name => $path) {
            $fields[$name] = self::field($data, $path);
        }
        $warnings = array_values(array_filter($stock['warnings'], fn ($warning) => $warning === 'malformed_payload'));
        foreach ($fields as $name => $field) {
            if ($field['state'] === 'malformed') {
                $warnings[] = $name.':malformed';
            }
        }
        $families = [];
        $unknown = false;
        $signatures = [];
        foreach (['family', 'firmware', 'fw_name', 'firmware_family'] as $name) {
            $value = $fields[$name]['value'];
            if ($value === null) {
                continue;
            }
            $family = match (strtolower($value)) {
                'stock', 'bitmain', 'bitmain stock' => 'stock',
                'vnish' => 'vnish',
                'braiins', 'braiins os', 'braiinsos' => 'braiins',
                'luxos' => 'luxos',
                default => null,
            };
            if ($family === null) {
                $unknown = true;
            } else {
                $families[$family] = true;
                $signatures[$fields[$name]['path']] = $family;
            }
        }
        $family = count($families) === 1 ? array_key_first($families) : null;
        $version = $fields['version']['value'];
        $build = $fields['build_name']['value'];
        $distributor = $fields['distributor']['value'];
        $brandConflict = $build !== null && $distributor !== null && strcasecmp($build, $distributor) !== 0;
        if (count($families) > 1 || ($families !== [] && $unknown) || $brandConflict || ($family !== null && $family !== 'vnish' && strcasecmp($build ?? '', 'megaminer') === 0)) {
            $confidence = 'conflicting';
            $family = null;
        } elseif ($warnings !== []) {
            $confidence = 'unknown';
            $family = null;
        } elseif ($family === null) {
            $confidence = 'unknown';
            if (! $unknown && in_array($format, ['asicrs', 'bitmain-system-info'], true)
                && in_array($stock['confidence'], ['probable', 'conflicting'], true)) {
                $confidence = $stock['confidence'];
                $family = $stock['family'];
            }
        } elseif ($family === 'stock') {
            $confidence = $format === 'vnish-info' ? 'unsupported' : $stock['confidence'];
            if (in_array($confidence, ['conflicting', 'unknown'], true)) {
                $family = null;
            }
        } elseif ($version === null) {
            $confidence = 'probable';
        } elseif (preg_match('/^[0-9]+\.[0-9]+\.[0-9]+(?:-[a-zA-Z0-9]+(?:[.-][a-zA-Z0-9]+)*)?$/D', $version) !== 1) {
            $confidence = 'unsupported';
        } else {
            $confidence = 'confirmed';
        }
        // Branding requires the vendor's own family/build pair, not an ASIC.rs label.
        $branding = $confidence === 'confirmed' && $family === 'vnish' && $format === 'vnish-info' && strtolower($fields['family']['value'] ?? '') === 'vnish' ? $build : null;
        if ($branding !== null && strcasecmp($branding, 'megaminer') === 0) {
            $branding = 'megaminer';
        }

        return [
            'schema_version' => self::VERSION,
            'parser_version' => self::PARSER,
            'stock_parser_version' => StockFirmwareDetection::PARSER,
            'format' => $format,
            'family' => $family,
            'distributor' => $branding,
            'branding_confidence' => $branding === null ? 'unknown' : 'confirmed',
            'version' => $version,
            'model' => $fields['model']['value'],
            'control_board' => $fields['control_board']['value'],
            'compatibility' => 'unverified',
            'confidence' => $confidence,
            'transition_authorized' => false,
            'fields' => $fields,
            'signatures' => $signatures,
            'warnings' => $warnings,
            'evidence' => $artifact,
        ];
    }

    /** @return array<string, mixed> */
    private static function field(\stdClass $data, string $path): array
    {
        $value = $data->{$path} ?? null;
        $valid = is_string($value) && strlen($value) > 0 && strlen($value) <= 80 && preg_match('/^[\x20-\x7e]+$/D', $value);

        return ['value' => $valid ? $value : null, 'raw' => $value, 'path' => '$.'.$path, 'state' => $value === null ? 'unknown' : ($valid ? 'present' : 'malformed')];
    }
}
