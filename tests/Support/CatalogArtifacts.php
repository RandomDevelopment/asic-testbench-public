<?php

namespace Tests\Support;

final class CatalogArtifacts
{
    public const BYTES = "Harmless synthetic firmware catalog test bytes.\n";

    public static function manifest(): array
    {
        return [
            'schema_version' => 'firmware-catalog-1.0', 'kind' => 'firmware', 'family' => 'vnish',
            'distributor' => 'synthetic', 'version' => 'synthetic-2.0', 'models' => ['S21'],
            'control_boards' => ['synthetic-board'], 'source_class' => 'synthetic',
            'origin_ref' => 'synthetic/origin', 'notices_ref' => 'synthetic/notices',
            'notices' => 'Synthetic test text. No vendor firmware or vendor license is included.',
            'license' => 'Unlicense', 'redistribution' => 'private',
            'acquired_at' => '2026-10-22T00:00:00Z', 'released_at' => '2026-10-21T00:00:00Z',
            'sha256' => hash('sha256', self::BYTES), 'size_bytes' => strlen(self::BYTES),
            'verification_policy' => 'synthetic-only-1.0', 'support_status' => 'synthetic-only',
            'transition_requirements' => ['source_families' => ['stock', 'braiins', 'vnish'], 'requires_stock' => true, 'credentials' => [], 'physical_preparation' => []],
        ];
    }
}
