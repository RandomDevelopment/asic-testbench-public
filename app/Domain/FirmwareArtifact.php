<?php

namespace App\Domain;

use DateTimeImmutable;

final class FirmwareArtifact
{
    public const VERSION = 'firmware-catalog-1.0';

    public const MAX_BYTES = 12582912;

    /** @param array<string, mixed> $manifest */
    public static function validate(array $manifest): void
    {
        self::keys($manifest, ['schema_version', 'kind', 'family', 'distributor', 'version', 'models', 'control_boards', 'source_class', 'origin_ref', 'notices_ref', 'notices', 'license', 'redistribution', 'acquired_at', 'released_at', 'sha256', 'size_bytes', 'verification_policy', 'support_status', 'transition_requirements']);
        if ($manifest['schema_version'] !== self::VERSION || ! in_array($manifest['kind'], ['firmware', 'vendor-tool'], true) || ! in_array($manifest['family'], ['stock', 'braiins', 'vnish', 'luxos', 'other'], true) || ! self::identifier($manifest['distributor']) || ! self::identifier($manifest['version']) || ! preg_match('/[0-9]/', $manifest['version']) || preg_match('/(?:^|[._-])(latest|stable|current|nightly|rolling|main|master|head)(?:$|[._-])|\.(bin|img|tar|gz|zip)$/i', $manifest['version'])) {
            throw new WorkflowFailure('invalid_destination');
        }
        self::identifiers($manifest['models'], 32, false);
        self::identifiers($manifest['control_boards'], 32, false);
        if (! in_array($manifest['source_class'], ['synthetic', 'user-supplied'], true) || ! self::reference($manifest['origin_ref']) || ! self::reference($manifest['notices_ref']) || ! self::identifier($manifest['license']) || ! in_array($manifest['redistribution'], ['private', 'permitted'], true) || ! is_string($manifest['notices']) || trim($manifest['notices']) === '' || strlen($manifest['notices']) > 8192 || preg_match('/(?:password|token|secret|authorization|private_key)\s*[:=]|-----BEGIN.*PRIVATE KEY/i', $manifest['notices'])) {
            throw new WorkflowFailure('invalid_destination');
        }
        if (! self::date($manifest['acquired_at']) || ! self::date($manifest['released_at']) || $manifest['released_at'] > $manifest['acquired_at'] || ! is_string($manifest['sha256']) || preg_match('/^[a-f0-9]{64}$/D', $manifest['sha256']) !== 1 || ! is_int($manifest['size_bytes']) || $manifest['size_bytes'] < 1 || $manifest['size_bytes'] > self::MAX_BYTES) {
            throw new WorkflowFailure('invalid_destination');
        }
        $synthetic = $manifest['source_class'] === 'synthetic';
        if ($manifest['verification_policy'] !== ($synthetic ? 'synthetic-only-1.0' : 'operator-sha256-1.0') || ! in_array($manifest['support_status'], ['synthetic-only', 'unsupported'], true) || (! $synthetic && $manifest['support_status'] !== 'unsupported') || ($synthetic && $manifest['distributor'] !== 'synthetic')) {
            throw new WorkflowFailure('invalid_destination');
        }
        $requirements = $manifest['transition_requirements'];
        self::keys($requirements, ['source_families', 'requires_stock', 'credentials', 'physical_preparation']);
        self::identifiers($requirements['source_families'], 5, false);
        self::identifiers($requirements['credentials'], 10);
        self::identifiers($requirements['physical_preparation'], 10);
        if (array_diff($requirements['source_families'], ['stock', 'braiins', 'vnish', 'luxos', 'other']) || ! is_bool($requirements['requires_stock'])) {
            throw new WorkflowFailure('invalid_destination');
        }
    }

    private static function identifier(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._-]{0,79}$/D', $value) === 1 && ! str_contains($value, '..');
    }

    private static function reference(mixed $value): bool
    {
        return is_string($value) && preg_match('#^[a-zA-Z0-9_-]+/[a-zA-Z0-9._-]{1,100}$#D', $value) === 1 && ! str_contains($value, '..');
    }

    private static function date(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z$/D', $value) === 1 && ($date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $value)) !== false && $date->format('Y-m-d\TH:i:s\Z') === $value;
    }

    /** @param list<string> $keys */
    private static function keys(mixed $document, array $keys): void
    {
        if (! is_array($document) || array_diff(array_keys($document), $keys) || array_diff($keys, array_keys($document))) {
            throw new WorkflowFailure('invalid_destination');
        }
    }

    private static function identifiers(mixed $values, int $max, bool $empty = true): void
    {
        if (! is_array($values) || ! array_is_list($values) || count($values) > $max || (! $empty && $values === [])) {
            throw new WorkflowFailure('invalid_destination');
        }
        foreach ($values as $value) {
            if (! self::identifier($value)) {
                throw new WorkflowFailure('invalid_destination');
            }
        }
        if (count(array_unique($values)) !== count($values)) {
            throw new WorkflowFailure('invalid_destination');
        }
    }
}
