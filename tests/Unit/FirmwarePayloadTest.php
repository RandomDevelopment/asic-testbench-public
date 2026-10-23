<?php

namespace Tests\Unit;

use App\Domain\TargetManifest;
use PHPUnit\Framework\TestCase;

class FirmwarePayloadTest extends TestCase
{
    public function test_versioned_firmware_plan_can_cross_the_existing_typed_payload_boundary(): void
    {
        $request = FirmwareDriverTest::request();
        TargetManifest::payload('firmware', ['schema_version' => 'firmware-driver-1.0', 'driver_version' => 'fake-firmware-1.0', 'request' => $request, 'stages' => ['detect_source', 'validate_compatibility', 'install_destination', 'rediscover_destination', 'verify_destination', 'pool_replace', 'settings_apply', 'verify_configuration']]);
        $this->addToAssertionCount(1);
    }
}
