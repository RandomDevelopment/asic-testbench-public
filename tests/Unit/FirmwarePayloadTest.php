<?php

namespace Tests\Unit;

use App\Domain\TargetManifest;
use PHPUnit\Framework\TestCase;

class FirmwarePayloadTest extends TestCase
{
    public function test_versioned_firmware_plan_can_cross_the_existing_typed_payload_boundary(): void
    {
        $artifact = ['schema_version' => 'firmware-driver-1.0', 'ref' => 'synthetic/synthetic-2.0', 'sha256' => hash('sha256', 'synthetic-2.0'), 'family' => 'vnish', 'distributor' => 'synthetic', 'version' => 'synthetic-2.0', 'source_class' => 'synthetic', 'model' => 'S21', 'control_board' => 'synthetic-board', 'provenance' => ['origin_ref' => 'synthetic/origin', 'notices_ref' => 'synthetic/notices', 'reviewed_by' => 1, 'policy' => 'synthetic-only-1.0', 'approved' => true]];
        $request = ['schema_version' => 'firmware-driver-1.0', 'model' => 'S21', 'control_board' => 'synthetic-board', 'source' => ['family' => 'stock', 'version' => 'synthetic-1.0', 'confidence' => 'confirmed', 'evidence' => ['ref' => 'synthetic/detection', 'sha256' => hash('sha256', 'source'), 'source_class' => 'synthetic', 'parser_version' => 'synthetic-detection-1.0']], 'destination' => $artifact, 'intermediate' => null, 'configuration' => ['pools' => [], 'settings' => ['ignore_broken_sensors' => false]]];
        TargetManifest::payload('firmware', ['schema_version' => 'firmware-driver-1.0', 'driver_version' => 'fake-firmware-1.0', 'request' => $request, 'stages' => ['detect_source', 'validate_compatibility', 'install_destination', 'rediscover_destination', 'verify_destination', 'pool_replace', 'settings_apply', 'verify_configuration']]);
        $this->addToAssertionCount(1);
    }
}
