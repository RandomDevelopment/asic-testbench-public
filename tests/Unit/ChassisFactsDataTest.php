<?php

namespace Tests\Unit;

use App\Domain\ChassisFactsData;
use PHPUnit\Framework\TestCase;

class ChassisFactsDataTest extends TestCase
{
    public function test_unknown_and_zero_facts_remain_distinct(): void
    {
        $facts = ['sticker_model' => null, 'sticker_hashrate_ths' => 0, 'owner' => '0', 'visual_condition' => null];
        $this->assertSame($facts, ChassisFactsData::validate($facts));
    }

    public function test_wrong_types_extra_fields_and_nonfinite_ratings_are_rejected(): void
    {
        $base = ['sticker_model' => null, 'sticker_hashrate_ths' => null, 'owner' => null, 'visual_condition' => null];
        foreach ([['owner' => false], ['sticker_hashrate_ths' => INF], ['sticker_hashrate_ths' => -1], ['sticker_hashrate_ths' => '188'], ['pool_password' => 'unexpected']] as $changes) {
            try {
                ChassisFactsData::validate(array_replace($base, $changes));
                $this->fail('Unsafe chassis facts were accepted.');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
