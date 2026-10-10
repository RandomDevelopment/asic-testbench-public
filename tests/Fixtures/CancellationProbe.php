<?php

namespace Tests\Fixtures;

use PHPUnit\Framework\TestCase;

final class CancellationProbe extends TestCase
{
    public function test_wait_for_cancellation(): void
    {
        fwrite(STDOUT, "Cancellation probe ready\n");
        sleep(120);
        $this->fail('Cancellation never arrived.');
    }
}
