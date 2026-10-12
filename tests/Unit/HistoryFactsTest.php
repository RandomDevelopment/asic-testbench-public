<?php

namespace Tests\Unit;

use App\Domain\HistoryFacts;
use PHPUnit\Framework\TestCase;

class HistoryFactsTest extends TestCase
{
    public function test_unknown_values_are_distinct_from_zero_identifiers_and_empty_board_lists(): void
    {
        $facts = HistoryFacts::fromObservation(['serial_number' => '0', 'board_identifiers' => []]);
        $this->assertSame('0', $facts['serial_number']);
        $this->assertSame([], $facts['board_identifiers']);
        $this->assertNull($facts['firmware_family']);
        $this->assertNull(HistoryFacts::fromObservation([])['board_identifiers']);
    }

    public function test_boolean_identity_and_unbounded_board_data_are_rejected(): void
    {
        foreach ([['serial_number' => false], ['board_identifiers' => array_fill(0, 17, 'board')], ['firmware_version' => 'https://private.invalid/token']] as $facts) {
            try {
                HistoryFacts::fromObservation($facts);
                $this->fail('Unsafe history facts were accepted.');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
