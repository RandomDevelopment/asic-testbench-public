<?php

namespace Tests\Unit;

use App\Domain\LeaseTarget;
use PHPUnit\Framework\TestCase;

class LeaseTargetTest extends TestCase
{
    public function test_mac_forms_share_one_bounded_workflow_lease_key(): void
    {
        foreach (['020000000001', '02:00:00:00:00:01', '02-00-00-00-00-01'] as $mac) {
            $target = new LeaseTarget($mac, '01ARZ3NDEKTSV4RRFFQ69G5FAV', 30);
            $this->assertSame('02:00:00:00:00:01', $target->mac);
        }
    }

    public function test_ranges_unknown_synthetic_and_invalid_leases_fail_closed(): void
    {
        foreach (['192.0.2.0/24', 'synthetic-mac-000', '00:00:00:00:00:00', 'ff:ff:ff:ff:ff:ff', '03:00:00:00:00:01', '020000000001:', '02::::0000000001'] as $mac) {
            try {
                new LeaseTarget($mac, '01ARZ3NDEKTSV4RRFFQ69G5FAV', 30);
                $this->fail('An unsafe MAC was accepted.');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        foreach ([0, 121] as $ttl) {
            try {
                new LeaseTarget('020000000001', '01ARZ3NDEKTSV4RRFFQ69G5FAV', $ttl);
                $this->fail('An unbounded lease was accepted.');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
