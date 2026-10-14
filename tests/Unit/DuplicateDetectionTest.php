<?php

namespace Tests\Unit;

use App\Application\DuplicateDetection;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class DuplicateDetectionTest extends TestCase
{
    public function test_retests_warnings_and_unsafe_matches_are_distinct(): void
    {
        foreach ([['new', 0, 0, false, false, 'new_equipment'], ['matched', 1, 0, false, false, 'seen_before'], ['matched', 1, 2, false, false, 'same_device_retest'], ['matched', 1, 2, true, false, 'duplicate_active'], ['ambiguous', 1, 2, false, false, 'probable_match'], ['conflicting', 2, 0, false, false, 'conflicting_identity'], ['matched', 1, 2, false, true, 'conflicting_identity']] as [$identity, $matches, $attempts, $active, $stale, $expected]) {
            $this->assertSame($expected, DuplicateDetection::classify($identity, $matches, $attempts, $active, $stale));
        }
    }

    public function test_an_unknown_identity_result_cannot_be_treated_as_new_equipment(): void
    {
        $this->expectException(InvalidArgumentException::class);
        DuplicateDetection::classify('unknown', 0, 0, false, false);
    }
}
