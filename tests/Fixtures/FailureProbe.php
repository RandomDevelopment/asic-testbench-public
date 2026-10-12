<?php

namespace Tests\Fixtures;

use PHPUnit\Framework\TestCase;

final class FailureProbe extends TestCase
{
    public function test_controlled_failure(): void
    {
        $this->fail('Expected lifecycle failure probe.');
    }
}
