<?php

namespace Tests\Unit;

use App\Domain\DiscoveryScope;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class DiscoveryScopeTest extends TestCase
{
    #[DataProvider('validScopes')]
    public function test_scope_supports_ipv4_ranges_without_expanding_them(string $input, string $first, string $last, int $count): void
    {
        $scope = new DiscoveryScope($input, 10000);
        $this->assertSame($count, $scope->count);
        $this->assertSame($first, $scope->addressAt(0));
        $this->assertSame($last, $scope->addressAt($count - 1));
        $this->assertSame(['start' => $first, 'end' => $last], $scope->bounds());
        $this->assertSame(10000, $scope->timeoutMs);
    }

    public static function validScopes(): array
    {
        return [
            ['192.0.2.0/30', '192.0.2.0', '192.0.2.3', 4],
            ['10.0.0.1/27', '10.0.0.0', '10.0.0.31', 32],
            ['10.2.3.4/16', '10.2.0.0', '10.2.255.255', 65536],
            ['255.255.255.255/0', '0.0.0.0', '255.255.255.255', 4294967296],
            ['255.255.255.255', '255.255.255.255', '255.255.255.255', 1],
            ['0.0.0.0/32', '0.0.0.0', '0.0.0.0', 1],
            ['10.0.0.20-10.0.1.50', '10.0.0.20', '10.0.1.50', 287],
            [' 10.0.0.20 - 50 ', '10.0.0.20', '10.0.0.50', 31],
            ['0.0.0.0-255.255.255.255', '0.0.0.0', '255.255.255.255', 4294967296],
            ['192.0.2.1-192.0.2.1', '192.0.2.1', '192.0.2.1', 1],
        ];
    }

    public function test_malformed_scopes_and_timeouts_fail_closed(): void
    {
        foreach (['', 'example.invalid', '192.0.2.1;sh', '::1', '192.0.2.1/33', '192.0.2.01', '192.0.2.1/30/31', '192.0.2.1/-1', '192.0.2.1/03', '192.0.2.1/', '192.0.2.2-192.0.2.1', '192.0.2.1-256', '192.0.2.1-', '-192.0.2.1', '192.0.2.1-192.0.2.3/30', '192.0.2.1-2-3', '192.0.2.1-example.invalid', str_repeat(' ', 65).'192.0.2.1'.str_repeat('x', 65)] as $input) {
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

    public function test_saved_bounds_and_legacy_lists_must_match_the_entire_scope(): void
    {
        $scope = new DiscoveryScope('192.0.2.1/30', 5000);
        $this->assertTrue($scope->matches($scope->bounds()));
        $this->assertTrue($scope->matches(['192.0.2.0', '192.0.2.1', '192.0.2.2', '192.0.2.3']));
        $this->assertFalse($scope->matches(['192.0.2.0', '192.0.2.2', '192.0.2.1', '192.0.2.3']));
        $this->assertFalse($scope->matches(['start' => '192.0.2.0', 'end' => '192.0.2.4']));
        $this->assertFalse($scope->matches([]));
        $this->assertFalse($scope->matches(['192.0.2.0']));
        foreach ([16, 17, 256] as $count) {
            $legacy = new DiscoveryScope('192.0.2.0-'.($count - 1), 5000);
            $addresses = array_map($legacy->addressAt(...), range(0, $count - 1));
            $this->assertTrue($legacy->matches($addresses));
        }
        $larger = new DiscoveryScope('192.0.2.0-192.0.3.0', 5000);
        $this->assertTrue($larger->matches($larger->bounds()));
        $this->assertFalse($larger->matches(array_map($larger->addressAt(...), range(0, 256))));
    }

    public function test_overlap_uses_inclusive_endpoints_across_notations(): void
    {
        $scope = new DiscoveryScope('10.0.0.20-10.0.1.50', 5000);
        foreach (['10.0.0.1/24', '10.0.0.20', '10.0.1.50', '0.0.0.0/0', '10.0.0.30-40'] as $input) {
            $other = new DiscoveryScope($input, 5000);
            $this->assertTrue($scope->overlaps($other));
            $this->assertTrue($other->overlaps($scope));
        }
        foreach (['10.0.0.19', '10.0.1.51-255', '192.0.2.0/24'] as $input) {
            $other = new DiscoveryScope($input, 5000);
            $this->assertFalse($scope->overlaps($other));
            $this->assertFalse($other->overlaps($scope));
        }
    }

    public function test_address_cursor_cannot_leave_the_scope(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new DiscoveryScope('192.0.2.1-20', 5000))->addressAt(20);
    }

    public function test_a_dhcp_sized_subnet_uses_compact_bounds(): void
    {
        $scope = new DiscoveryScope('192.0.2.0/24', 30000);
        $this->assertSame(256, $scope->count);
        $this->assertSame('192.0.2.0', $scope->addressAt(0));
        $this->assertSame('192.0.2.255', $scope->addressAt(255));
        $this->assertSame(['start' => '192.0.2.0', 'end' => '192.0.2.255'], $scope->bounds());
    }
}
