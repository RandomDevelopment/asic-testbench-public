<?php

namespace Tests\Support;

use App\Application\MinerIdentity;
use App\Application\Profiles;
use App\Application\Workflows;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

trait WorkflowFixtures
{
    use InventoryFixtures;

    /** @param array<string, mixed> $facts
     * @return array<string, mixed>
     */
    protected function workflowTarget(array $facts = []): array
    {
        $actor = $this->operator(true);
        $candidate = $this->observation($actor, array_replace(['firmware_family' => 'vnish', 'firmware_version' => 'synthetic-1.0'], $facts));
        $decision = app(MinerIdentity::class)->match($actor, $candidate);
        $site = (string) Str::ulid();
        $slot = (string) Str::ulid();
        $profile = app(Profiles::class)->create($actor, 'Synthetic '.Str::uuid(), config('profiles.defaults'));
        DB::table('sites')->insert(['id' => $site, 'name' => 'Synthetic site']);
        DB::table('bench_slots')->insert(['id' => $slot, 'site_id' => $site, 'name' => 'Synthetic slot', 'active_miner_id' => $decision['miner_id']]);

        return ['actor' => $actor, 'decision' => $decision, 'candidate' => $candidate, 'miner' => $decision['miner_id'], 'site' => $site, 'slot' => $slot, 'profile' => DB::table('profile_versions')->where('profile_id', $profile)->value('id')];
    }

    /** @param array<string, mixed> $target */
    protected function completedWorkflow(array $target): string
    {
        $workflows = app(Workflows::class);
        $id = $workflows->create($target['actor'], $target['miner'], $target['slot'], $target['profile'], (string) Str::uuid());
        $workflows->abort($target['actor'], $id, 1, (string) Str::uuid());
        foreach (['final_pause', 'verifying_stopped', 'complete'] as $index => $state) {
            $workflows->advance($id, $index + 2, $state, $state === 'complete' ? 'stop_verified' : 'stage_verified', (string) Str::uuid(), [['ref' => 'synthetic/stopped.json', 'sha256' => hash('sha256', 'synthetic stopped state')]], null, (string) Str::uuid(), $state === 'complete' ? 'verified_stopped' : null);
        }

        return $id;
    }
}
