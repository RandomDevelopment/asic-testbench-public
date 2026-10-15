<?php

namespace App\Domain;

use InvalidArgumentException;

final class WorkflowState
{
    public const VERSION = 'workflow-1.0';

    public const OUTCOMES = ['PASS', 'FAIL', 'BLOCKED', 'ABORTED', 'CONTAMINATED'];

    public const TRANSITIONS = [
        'draft' => ['identity_review', 'finalizing'],
        'identity_review' => ['ready', 'finalizing'],
        'ready' => ['firmware_planning', 'finalizing'],
        'firmware_planning' => ['firmware_transition', 'configuring', 'finalizing'],
        'firmware_transition' => ['configuring', 'finalizing'],
        'configuring' => ['resuming', 'finalizing'],
        'resuming' => ['stabilizing', 'finalizing'],
        'stabilizing' => ['testing', 'finalizing'],
        'testing' => ['evaluation', 'finalizing'],
        'evaluation' => ['finalizing'],
        'finalizing' => ['reporting', 'final_pause', 'safety_attention'],
        'reporting' => ['printing', 'final_pause', 'safety_attention'],
        'printing' => ['final_pause', 'safety_attention'],
        'final_pause' => ['verifying_stopped', 'safety_attention'],
        'verifying_stopped' => ['complete', 'safety_attention'],
        'safety_attention' => ['final_pause'],
        'complete' => [],
    ];

    public static function assertTransition(string $from, string $to, ?string $outcome, string $safetyState): void
    {
        if (! in_array($to, self::TRANSITIONS[$from] ?? [], true) || ($outcome !== null && ! in_array($outcome, self::OUTCOMES, true)) || ! in_array($safetyState, ['pending', 'verified_stopped', 'attention_required'], true)) {
            throw new InvalidArgumentException('invalid_transition');
        }
        if (($to === 'finalizing' && ($outcome === null || ($outcome === 'PASS' && $from !== 'evaluation'))) || ($to === 'complete' && ($outcome === null || $safetyState !== 'verified_stopped')) || ($to === 'safety_attention' && $safetyState === 'verified_stopped')) {
            throw new InvalidArgumentException('invalid_transition');
        }
    }
}
