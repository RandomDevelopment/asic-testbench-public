<?php

namespace App\Application;

use App\Domain\WorkflowFailure;
use Closure;
use Illuminate\Support\Facades\DB;

class WorkflowExecutor
{
    /** @return array{state: string|null, reason: string, outcome: string|null, safety_state: string|null, verified_manifest_id?: string} */
    public function execute(\stdClass $action, \stdClass $run, int $remainingMs, Closure $cancelled): array
    {
        $deadlineMs = now()->getTimestampMs() + $remainingMs;
        if ($remainingMs < 1 || $cancelled()) {
            throw new WorkflowFailure('cancelled', noEffect: true);
        }
        if (in_array($action->operation, ['configuration', 'resume', 'pause', 'firmware'], true)) {
            $input = json_decode($action->input, true, flags: JSON_THROW_ON_ERROR);
            $manifest = isset($input['manifest_id']) ? DB::table('target_manifests')->where('id', $input['manifest_id'])->first() : null;
            if ($manifest === null || $manifest->workflow_id !== $run->id) {
                throw new WorkflowFailure('unsupported', noEffect: true);
            }
            $document = json_decode($manifest->document, true, flags: JSON_THROW_ON_ERROR);
            $allowed = $action->operation === 'configuration' ? ['pool_replace', 'settings_apply'] : [$action->operation];
            if (! in_array($document['action'] ?? null, $allowed, true)) {
                throw new WorkflowFailure('unsupported', noEffect: true);
            }
            $result = app(ExactTargets::class)->execute($manifest->id, $cancelled, $deadlineMs, fresh: true, jobId: $action->attempt_token);
            if ($result['state'] !== 'verified') {
                throw new WorkflowFailure(in_array($result['state'], ['unknown', 'running'], true) ? 'unknown' : ($result['code'] ?? 'internal_error'), noEffect: $result['state'] === 'blocked');
            }

            return ['state' => null, 'reason' => 'stage_verified', 'outcome' => null, 'safety_state' => null, 'verified_manifest_id' => $manifest->id];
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
        if ($action->operation === 'read' && in_array($run->state, ['resuming', 'stabilizing', 'testing'], true)) {
            $input = json_decode($action->input, true, flags: JSON_THROW_ON_ERROR);
            if (isset($input['sample_at_ms'])) {
                $id = app(TimedTests::class)->watchdog($action, $run);

                $progress = $id === null ? ['state' => null, 'reason' => 'stage_verified', 'outcome' => null, 'safety_state' => null] : app(TimedTests::class)->result($run, $id);
                if ($progress['outcome'] !== null) {
                    return app(Evaluations::class)->transition(app(Evaluations::class)->assess($action, $run, 'watchdog', true));
                }

                return $progress;
            }
            if (! is_string($input['artifact_id'] ?? null)) {
                throw new WorkflowFailure('unsupported', noEffect: true);
            }

            $progress = app(TimedTests::class)->result($run, $input['artifact_id']);
            if ($progress['outcome'] !== null) {
                return app(Evaluations::class)->transition(app(Evaluations::class)->assess($action, $run, 'recovery', true));
            }

            return $progress;
        }
        if ($action->operation === 'sample' && in_array($run->state, ['resuming', 'stabilizing', 'testing'], true)) {
            return app(Telemetry::class)->execute($action, $run, $remainingMs, $cancelled);
        }
        if ($action->operation === 'evaluate' && $run->state === 'evaluation') {
            return app(Evaluations::class)->transition(app(Evaluations::class)->assess($action, $run, 'final', true));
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
