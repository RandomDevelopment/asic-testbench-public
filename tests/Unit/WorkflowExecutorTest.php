<?php

namespace Tests\Unit;

use App\Application\WorkflowExecutor;
use App\Domain\WorkflowFailure;
use Tests\TestCase;

class WorkflowExecutorTest extends TestCase
{
    public function test_unsupported_dispatch_is_proven_to_have_no_effect(): void
    {
        try {
            (new WorkflowExecutor)->execute((object) ['operation' => 'report'], new \stdClass, 100, fn () => false);
            $this->fail('An unsupported operation reached execution.');
        } catch (WorkflowFailure $failure) {
            $this->assertSame('unsupported', $failure->getMessage());
            $this->assertTrue($failure->noEffect);
        }
    }

    public function test_expired_or_cancelled_dispatch_is_proven_to_have_no_effect(): void
    {
        foreach ([[0, false], [10, true]] as [$remaining, $cancelled]) {
            try {
                (new WorkflowExecutor)->execute((object) ['operation' => 'resume'], new \stdClass, $remaining, fn () => $cancelled);
                $this->fail('A rejected dispatch reached execution.');
            } catch (WorkflowFailure $failure) {
                $this->assertSame('cancelled', $failure->getMessage());
                $this->assertTrue($failure->noEffect);
            }
        }
    }
}
