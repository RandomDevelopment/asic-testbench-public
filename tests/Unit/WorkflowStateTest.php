<?php

namespace Tests\Unit;

use App\Domain\WorkflowState;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class WorkflowStateTest extends TestCase
{
    public function test_every_state_pair_has_an_explicit_rule(): void
    {
        foreach (WorkflowState::TRANSITIONS as $from => $destinations) {
            foreach (array_keys(WorkflowState::TRANSITIONS) as $to) {
                $allowed = in_array($to, $destinations, true);
                try {
                    WorkflowState::assertTransition($from, $to, $to === 'finalizing' ? 'FAIL' : 'PASS', $to === 'safety_attention' ? 'attention_required' : 'verified_stopped');
                    $this->assertTrue($allowed, "$from to $to unexpectedly succeeded");
                } catch (InvalidArgumentException) {
                    $this->assertFalse($allowed, "$from to $to unexpectedly failed");
                }
            }
        }
    }

    public function test_terminal_paths_require_an_explicit_result_and_verified_safety(): void
    {
        foreach (WorkflowState::OUTCOMES as $outcome) {
            WorkflowState::assertTransition('evaluation', 'finalizing', $outcome, 'pending');
            WorkflowState::assertTransition('verifying_stopped', 'complete', $outcome, 'verified_stopped');
        }
        foreach ([['testing', 'finalizing', null, 'pending'], ['verifying_stopped', 'complete', 'PASS', 'pending'], ['verifying_stopped', 'complete', 'PASS', 'attention_required'], ['draft', 'testing', null, 'pending'], ['complete', 'draft', 'PASS', 'verified_stopped'], ['verifying_stopped', 'safety_attention', 'FAIL', 'verified_stopped']] as $attempt) {
            try {
                WorkflowState::assertTransition(...$attempt);
                $this->fail('An unsafe transition succeeded.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_pass_is_only_available_after_evaluation(): void
    {
        $this->expectException(InvalidArgumentException::class);
        WorkflowState::assertTransition('stabilizing', 'finalizing', 'PASS', 'pending');
    }
}
