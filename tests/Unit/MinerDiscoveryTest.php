<?php

namespace Tests\Unit;

use App\Domain\DiscoveryScope;
use App\Infrastructure\ApplianceNetwork;
use App\Infrastructure\MinerAgent\MinerDiscovery;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class MinerDiscoveryTest extends TestCase
{
    public function test_scan_stays_within_review_and_excludes_appliance_gateway_and_broadcast(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'bench-network-');
        try {
            file_put_contents($path, json_encode(['recorded_at' => time(), 'links' => [['address' => '10.0.3.116', 'prefix' => 22]], 'gateways' => ['10.0.0.1']]));
            $network = ApplianceNetwork::read($path);
            self::assertNotNull($network);
            self::assertSame('10.0.0.0/22', $network->suggestion(22));
            self::assertSame(
                ['10.0.3.116', '10.0.0.1', '10.0.0.0', '10.0.3.255'],
                MinerDiscovery::excludedAddresses(new DiscoveryScope('10.0.0.1/22', 1000), $network),
            );
            foreach (['10.0.3.253-10.0.4.1' => 'network_not_connected', '10.0.0.1/21' => 'range_too_large'] as $scope => $code) {
                try {
                    MinerDiscovery::excludedAddresses(new DiscoveryScope($scope, 1000), $network);
                    self::fail('The scan accepted '.$scope);
                } catch (RuntimeException $exception) {
                    self::assertSame($code, $exception->getMessage());
                }
            }
        } finally {
            unlink($path);
        }
    }
}
