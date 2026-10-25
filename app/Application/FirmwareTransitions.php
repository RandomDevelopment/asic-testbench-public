<?php

namespace App\Application;

use App\Domain\FirmwarePlan;
use App\Domain\WorkflowFailure;
use App\Infrastructure\Firmware\ReplayFirmware;
use App\Infrastructure\Firmware\ReplaySession;
use App\Infrastructure\Firmware\TransitionEvidence;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class FirmwareTransitions
{
    /** @param array<string, mixed> $request */
    public function plan(User $actor, string $runId, array $request, string $key): string
    {
        $plan = app(ReplayFirmware::class)->driver()->plan($request);

        return DB::transaction(function () use ($actor, $runId, $plan, $key, $request): string {
            // Execution locks the identity registry before catalog rows.
            $id = app(ExactTargets::class)->plan($actor, $runId, 'firmware', $plan, $key, FirmwarePlan::destination($request['destination']));
            $revisions = app(CatalogFirmwareTransitions::class)->approve($actor, $runId, $plan);
            if ($revisions !== []) {
                $artifacts = [];
                foreach ($revisions as $stage => $revision) {
                    $artifacts[] = ['stage' => $stage, 'ref' => 'firmware-artifacts/'.$revision['id'], 'sha256' => $revision['manifest_hash'], 'artifact_hash' => $revision['manifest']['sha256'], 'version' => $revision['manifest']['version'], 'reviewed_by' => $revision['review']['reviewed_by']];
                }
                $manifest = DB::table('target_manifests')->where('id', $id)->first();
                (new ReplaySession($manifest, $plan))->record(['schema_version' => 'firmware-catalog-1.0', 'artifacts' => $artifacts], 'firmware_catalog');
            }

            return $id;
        });
    }

    /** @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public function dryRun(array $request): array
    {
        $driver = app(ReplayFirmware::class)->driver();

        return $driver->dryRun($driver->plan($request));
    }

    /** @return array<string, mixed> */
    public function timeline(User $actor, string $workflowId): array
    {
        Gate::forUser($actor)->authorize('workflow-approval');
        abort_unless(DB::table('workflow_runs')->where('id', $workflowId)->exists(), 404);

        return TransitionEvidence::timeline($workflowId);
    }

    /** @return array<string, mixed> */
    public function diagnosticBundle(User $actor, string $workflowId): array
    {
        Gate::forUser($actor)->authorize('workflow-approval');
        abort_unless(DB::table('workflow_runs')->where('id', $workflowId)->exists(), 404);

        return TransitionEvidence::bundle($workflowId);
    }

    /** @return array<string, mixed> */
    public function reconcile(User $actor, string $id, ?Closure $cancelled = null, ?int $deadlineMs = null): array
    {
        Gate::forUser($actor)->authorize('workflow-approval');
        Gate::forUser($actor)->authorize('replay-mutation');
        $cancelled ??= fn () => false;
        $deadlineMs = min($deadlineMs ?? PHP_INT_MAX, now()->getTimestampMs() + 10000);
        $manifest = DB::table('target_manifests')->where('id', $id)->first();
        abort_unless($manifest !== null, 404);
        $plan = json_decode(Crypt::decryptString($manifest->encrypted_payload), true, flags: JSON_THROW_ON_ERROR);
        $session = new ReplaySession($manifest, $plan);
        $attempt = DB::table('target_attempts')->where('manifest_id', $id)->first();
        if ($attempt === null) {
            throw new WorkflowFailure('changed_plan');
        }
        // Existing-attempt recovery cannot dispatch again; target attempt rows cannot be deleted.
        $historical = app(ExactTargets::class)->execute($id);
        if ($historical['state'] !== 'unknown') {
            throw new WorkflowFailure($historical['state'] === 'running' ? 'busy' : 'changed_plan');
        }
        $result = app(ReplayFirmware::class)->driver()->reconcile(json_decode($manifest->document, true, flags: JSON_THROW_ON_ERROR), $plan, $session, $cancelled, $deadlineMs);
        $session->record(['schema_version' => FirmwarePlan::VERSION, 'actor_id' => $actor->getKey(), 'historical_attempt' => $historical, 'observation_result' => $result], 'firmware_reconciliation');

        return $result;
    }
}
