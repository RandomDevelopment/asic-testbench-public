<?php

namespace Tests\Unit;

use App\Domain\WorkflowAction;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class WorkflowActionTest extends TestCase
{
    public function test_operations_are_typed_and_each_attempt_is_bounded(): void
    {
        $this->assertFalse((new WorkflowAction('sample', ['sample_at_ms' => 0]))->mutation);
        $this->assertTrue((new WorkflowAction('pause', []))->mutation);
        $this->assertLessThan(15, WorkflowAction::ATTEMPT_SECONDS);
        foreach ([['shell', []], ['sample', ['command' => 'private-input']], ['sample', ['sample_at_ms' => -1]], ['pause', ['manifest_id' => 'invalid']]] as [$operation, $input]) {
            try {
                new WorkflowAction($operation, $input);
                $this->fail('An untyped action was accepted.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
