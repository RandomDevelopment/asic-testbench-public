<?php

namespace Tests\Fixtures;

use PHPUnit\Framework\TestCase;

final class CancellationProbe extends TestCase
{
    public function test_wait_for_cancellation(): void
    {
        fwrite(STDOUT, "Cancellation probe ready\n");
        if (sleep(120) > 0) {
            fwrite(STDOUT, "Cancellation probe interrupted\n");
            exit(143);
        }
        $this->fail('Cancellation never arrived.');
    }
}
