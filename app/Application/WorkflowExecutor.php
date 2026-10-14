<?php

namespace App\Application;

use App\Domain\WorkflowFailure;
use Closure;

class WorkflowExecutor
{
    /** @return array{state: string|null, reason: string, outcome: string|null, safety_state: string|null} */
    public function execute(\stdClass $action, \stdClass $run, int $remainingMs, Closure $cancelled): array
    {
        if ($remainingMs < 1 || $cancelled()) {
            throw new WorkflowFailure('cancelled', noEffect: true);
        }
        if ($action->operation === 'intake' && $run->state === 'draft') {
            return ['state' => 'identity_review', 'reason' => 'stage_ready', 'outcome' => null, 'safety_state' => null];
        }
        if ($action->operation === 'review_identity' && $run->state === 'identity_review') {
            app(Profiles::class)->configuration($run->profile_version_id);
            if (! $this->identityMatches($run)) {
                return ['state' => 'finalizing', 'reason' => 'identity_conflict', 'outcome' => 'BLOCKED', 'safety_state' => null];
            }

            return ['state' => 'ready', 'reason' => 'stage_verified', 'outcome' => null, 'safety_state' => null];
        }
        // Later issue owners implement their typed operation here, with their own evidence tests.
        throw new WorkflowFailure('unsupported', noEffect: true);
    }

    public function identityMatches(\stdClass $run): bool
    {
        $snapshot = json_decode($run->target_snapshot, true, flags: JSON_THROW_ON_ERROR);
        $current = app(MinerIdentity::class)->currentLinks()->firstWhere('miner_id', $run->miner_id);

        return $current !== null && $current->decision_id === $snapshot['decision_id'] && app(MinerHistory::class)->conflicts($run->miner_id)->isEmpty();
    }
}
