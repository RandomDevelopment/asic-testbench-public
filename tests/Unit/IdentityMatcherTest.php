<?php

namespace Tests\Unit;

use App\Domain\IdentityMatcher;
use PHPUnit\Framework\TestCase;

class IdentityMatcherTest extends TestCase
{
    public function test_new_and_matching_identity_need_independent_evidence(): void
    {
        $facts = ['model' => 'S21', 'mac_address' => '020000000001', 'serial_number' => 'unit-1', 'controller_id' => 'controller-1'];
        $this->assertSame('new', IdentityMatcher::decide($facts, [])['outcome']);
        $known = [['id' => 'miner-1', 'facts' => $facts]];
        $this->assertSame('matched', IdentityMatcher::decide($facts, $known)['outcome']);
        $facts['serial_number'] = null;
        $facts['controller_id'] = null;
        $this->assertSame('ambiguous', IdentityMatcher::decide($facts, $known)['outcome']);
    }

    public function test_reused_locations_controller_swaps_and_split_identifiers_do_not_merge_records(): void
    {
        $a = ['model' => 'S21', 'mac_address' => '020000000001', 'serial_number' => 'a', 'controller_id' => 'ca'];
        $b = ['model' => 'S21', 'mac_address' => '020000000002', 'serial_number' => 'b', 'controller_id' => 'cb'];
        $known = [['id' => 'a', 'facts' => $a], ['id' => 'b', 'facts' => $b]];
        $this->assertSame('new', IdentityMatcher::decide(array_replace($b, ['mac_address' => '020000000003', 'serial_number' => 'c', 'controller_id' => 'cc']), $known)['outcome']);
        $this->assertSame('conflicting', IdentityMatcher::decide(array_replace($a, ['controller_id' => 'changed']), $known)['outcome']);
        $this->assertSame('conflicting', IdentityMatcher::decide(array_replace($a, ['serial_number' => 'b']), $known)['outcome']);
        $this->assertSame('ambiguous', IdentityMatcher::decide(['model' => null, 'mac_address' => null, 'serial_number' => null, 'controller_id' => null], $known)['outcome']);
    }

    public function test_retained_legacy_model_keeps_matching_and_model_conflict_detection(): void
    {
        $retained = ['model' => 'Retained legacy model', 'mac_address' => '020000000001', 'serial_number' => 'unit-1', 'controller_id' => 'controller-1'];
        $known = [['id' => 'legacy', 'facts' => $retained]];
        $facts = array_replace($retained, ['model' => null, 'mac_address' => '02:00:00:00:00:01']);
        $this->assertSame('matched', IdentityMatcher::decide($facts, $known)['outcome']);
        $this->assertSame('conflicting', IdentityMatcher::decide(array_replace($facts, ['model' => 'S21']), $known)['outcome']);
        $this->expectException(\InvalidArgumentException::class);
        IdentityMatcher::decide($retained, []);
    }
}
