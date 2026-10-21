<?php

namespace Tests\Support;

use App\Application\Components;
use App\Application\ExactTargets;
use App\Application\WorkflowLeases;
use App\Application\Workflows;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

trait TimedWorkflowFixtures
{
    use WorkflowFixtures;

    /** @return array<string, mixed> */
    protected function timedWorkflow(bool $resume = true): array
    {
        Carbon::setTestNow(Carbon::createFromTimestampMs(Carbon::now()->getTimestampMs()));
        $target = $this->workflowTarget();
        $target['run'] = app(Workflows::class)->create($target['actor'], $target['miner'], $target['slot'], $target['profile'], (string) Str::uuid());
        foreach (['identity_review', 'ready', 'firmware_planning', 'configuring', 'resuming'] as $index => $state) {
            app(Workflows::class)->advance($target['run'], $index + 1, $state, 'stage_verified', (string) Str::uuid(), [], null, (string) Str::uuid());
        }
        if ($resume) {
            $target['resume'] = app(ExactTargets::class)->plan($target['actor'], $target['run'], 'resume', [], (string) Str::uuid());
            $this->assertSame('verified', app(ExactTargets::class)->execute($target['resume'])['state']);
        }

        return $target;
    }

    protected function timingClock(string $id, int $atMs): void
    {
        Carbon::setTestNow(Carbon::createFromTimestampMs($atMs));
        $run = DB::table('workflow_runs')->where('id', $id)->first();
        $snapshot = json_decode($run->target_snapshot, true);
        $actor = User::findOrFail($run->actor_id);
        $lease = app(WorkflowLeases::class)->acquire($actor, $run->miner_id, $run->slot_id, $snapshot['identity']['mac_address'], $id, 60);
        DB::table('workflow_runs')->where('id', $id)->update(['lease_claim_id' => $lease['id'], 'mac_fence' => $lease['mac_fence'], 'slot_fence' => $lease['slot_fence']]);
    }

    protected function importActionRequest(\Closure $import): void
    {
        $definition = DB::selectOne('SHOW CREATE TRIGGER freeze_workflow_action_request')->{'SQL Original Statement'};
        DB::unprepared('DROP TRIGGER freeze_workflow_action_request');
        // Model an imported action identity without changing production guards.
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        try {
            $import();
        } finally {
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
            DB::unprepared($definition);
        }
    }

    protected function importEvidence(string $table, \Closure $import): void
    {
        if (! in_array($table, ['telemetry_samples', 'component_evidence'], true)) {
            throw new \InvalidArgumentException('Unsupported synthetic import table.');
        }
        // Simulate restored evidence only in the disposable test database.
        DB::unprepared("DROP TRIGGER immutable_{$table}_UPDATE");
        try {
            $import();
        } finally {
            DB::unprepared("CREATE TRIGGER immutable_{$table}_UPDATE BEFORE UPDATE ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Evidence is immutable'");
        }
    }

    /** @return array{ref: string, sha256: string, component: array{ref: string, sha256: string}} */
    protected function componentSource(string $sampleId): array
    {
        $sample = DB::table('telemetry_samples')->where('id', $sampleId)->first();
        $componentId = app(Components::class)->extract($sampleId);

        return ['ref' => 'telemetry-samples/'.$sampleId, 'sha256' => $sample->content_hash, 'component' => ['ref' => 'component-evidence/'.$componentId, 'sha256' => DB::table('component_evidence')->where('id', $componentId)->value('content_hash')]];
    }
}
