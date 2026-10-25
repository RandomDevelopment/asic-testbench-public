<?php

namespace App\Application;

use App\Domain\CanonicalJson;
use App\Domain\FirmwarePlan;
use App\Domain\WorkflowFailure;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class CatalogFirmwareTransitions
{
    /** @param array<string, mixed> $plan
     * @return array<string, mixed>
     */
    public function approve(User $actor, string $workflowId, array $plan): array
    {
        FirmwarePlan::validate($plan);
        $run = DB::table('workflow_runs')->where('id', $workflowId)->first();
        abort_unless($run !== null, 404);
        $revisions = [];
        foreach ($this->artifacts($plan) as $stage => $artifact) {
            if (str_starts_with($artifact['ref'], 'synthetic/')) {
                continue;
            }
            if (! str_starts_with($artifact['ref'], 'firmware-artifacts/')) {
                throw new WorkflowFailure('invalid_destination', noEffect: true);
            }
            $resolved = app(FirmwareCatalog::class)->resolve($actor, $run->profile_version_id, basename($artifact['ref']), $plan['request']['model'], $plan['request']['control_board']);
            if (CanonicalJson::encode($artifact) !== CanonicalJson::encode($resolved['artifact'])) {
                throw new WorkflowFailure('invalid_destination', noEffect: true);
            }
            $revisions[$stage] = $resolved['revision'];
        }

        return $revisions;
    }

    /** @param array<string, mixed> $plan */
    public function verify(array $plan): void
    {
        FirmwarePlan::validate($plan);
        foreach ($this->artifacts($plan) as $artifact) {
            if (str_starts_with($artifact['ref'], 'firmware-artifacts/')) {
                app(FirmwareCatalog::class)->verify($artifact);
            }
        }
    }

    /** @param array<string, mixed> $plan
     * @return array<string, array<string, mixed>>
     */
    private function artifacts(array $plan): array
    {
        $artifacts = array_filter(array_intersect_key($plan['request'], array_flip(['destination', 'intermediate'])));
        uasort($artifacts, fn (array $left, array $right): int => strcmp($left['ref'], $right['ref']));

        return $artifacts;
    }
}
