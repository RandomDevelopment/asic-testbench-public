<?php

namespace Tests\Unit;

use App\Domain\DiscoveryScope;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class DiscoveryScopeTest extends TestCase
{
    public function test_scope_expands_a_bounded_ipv4_range_without_network_access(): void
    {
        $scope = new DiscoveryScope('192.0.2.0/30', 10000);
        $this->assertSame(['192.0.2.0', '192.0.2.1', '192.0.2.2', '192.0.2.3'], $scope->addresses);
        $this->assertSame(10000, $scope->timeoutMs);
    }

    public function test_unbounded_or_malformed_scopes_and_timeouts_fail_closed(): void
    {
        foreach (['0.0.0.0/0', '192.0.2.0/23', 'example.invalid', '192.0.2.1;sh', '::1', '192.0.2.1/33', '192.0.2.01', '192.0.2.1/30'] as $input) {
            try {
                new DiscoveryScope($input, 5000);
                $this->fail('An unsafe scope was accepted: '.$input);
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        foreach ([0, 30001] as $timeout) {
            try {
                new DiscoveryScope('192.0.2.1', $timeout);
                $this->fail('An unsafe timeout was accepted.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_a_dhcp_sized_subnet_is_bounded_to_256_addresses(): void
    {
        $scope = new DiscoveryScope('192.0.2.0/24', 30000);
        $this->assertCount(256, $scope->addresses);
        $this->assertSame('192.0.2.0', $scope->addresses[0]);
        $this->assertSame('192.0.2.255', $scope->addresses[255]);
    }
}
