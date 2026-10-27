<?php

namespace Tests\Database;

use App\Application\Backups;
use App\Application\Maintenance;
use App\Application\Printing;
use App\Application\Releases;
use App\Application\Updates;
use App\Application\Workflows;
use App\Domain\WorkflowFailure;
use App\Infrastructure\Appliance\ReplayRuntime;
use App\Livewire\Appliance;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\ReleaseFixtures;
use Tests\Support\ReusesDatabaseSchema;
use Tests\Support\WorkflowFixtures;
use Tests\TestCase;

class ApplianceOperationsTest extends TestCase
{
    use ReleaseFixtures;
    use ReusesDatabaseSchema;
    use WorkflowFixtures;

    public function test_maintenance_fences_new_prints_and_never_steals_an_interrupted_lease(): void
    {
        Queue::fake();
        $actor = $this->operator(true);
        $owner = (string) Str::ulid();
        $fence = app(Maintenance::class)->acquire($owner, 0);
        $this->assertGreaterThan(0, $fence);
        $this->assertSame(0, app(Maintenance::class)->acquire((string) Str::ulid(), 0));
        app(Maintenance::class)->release($owner, $fence + 1);
        $printer = app(Printing::class)->configure($actor, ['name' => 'Synthetic', 'backend' => 'replay', 'uri' => 'ipp://192.0.2.10:631/ipp/print', 'replay_scenario' => 'ready']);
        $this->expectException(WorkflowFailure::class);
        app(Printing::class)->request($actor, $printer, null);
    }

    public function test_backup_round_trip_authenticates_bytes_key_schema_and_source_identity(): void
    {
        $actor = $this->operator(true);
        $key = random_bytes(32);
        config(['appliance.backup_key' => base64_encode($key)]);
        $id = app(Backups::class)->create($actor, 'operator_requested');
        $document = app(Backups::class)->verify($id);
        $this->assertSame('database-snapshot-1.0', $document['schema_version']);
        $this->assertNotEmpty($document['tables']['users']);
        $this->assertSame('verified', DB::table('appliance_backups')->where('id', $id)->value('state'));
        config(['appliance.backup_key' => base64_encode(random_bytes(32))]);
        $this->expectException(\RuntimeException::class);
        app(Backups::class)->verify($id);
    }

    public function test_backup_is_blocked_by_unknown_print_outcome_and_stale_active_leases(): void
    {
        Queue::fake();
        $actor = $this->operator(true);
        $printer = app(Printing::class)->configure($actor, ['name' => 'Synthetic', 'backend' => 'replay', 'uri' => 'ipp://192.0.2.10:631/ipp/print', 'replay_scenario' => 'timeout']);
        $id = app(Printing::class)->request($actor, $printer, null);
        app(Printing::class)->submit($id);
        $this->assertContains('print_or_recovery_work', app(Maintenance::class)->blockers());
        $this->expectException(\RuntimeException::class);
        app(Backups::class)->create($actor, 'operator_requested');
    }

    public function test_update_requires_sustained_idle_and_verified_backup_then_commits_only_replay_state(): void
    {
        $actor = $this->operator(true);
        $candidate = app(Releases::class)->admit($actor, $this->localCandidate());
        $id = app(Updates::class)->request($actor, $candidate);
        app(Updates::class)->advance($id);
        $this->assertSame('waiting_idle', DB::table('appliance_updates')->where('id', $id)->value('state'));
        Carbon::setTestNow(now()->addSeconds(2));
        try {
            for ($step = 0; $step < 9; $step++) {
                app(Updates::class)->advance($id);
            }
            $attempt = DB::table('appliance_updates')->where('id', $id)->first();
            $this->assertSame('complete_replay', $attempt->state);
            $this->assertNotNull($attempt->backup_id);
            $this->assertSame('idle', DB::table('appliance_control')->value('state'));
            $this->assertSame(2, DB::table('appliance_control')->value('minimum_sequence'));
            $this->assertSame('verified', DB::table('appliance_backups')->where('id', $attempt->backup_id)->value('state'));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_failed_health_rolls_back_with_verified_backup_and_retains_prior_version(): void
    {
        $actor = $this->operator(true);
        $candidate = app(Releases::class)->admit($actor, $this->localCandidate());
        config(['appliance.idle_seconds' => 0, 'appliance.replay_failure' => 'health']);
        $id = app(Updates::class)->request($actor, $candidate);
        for ($step = 0; $step < 10; $step++) {
            app(Updates::class)->advance($id);
        }
        $this->assertSame('rolled_back_replay', DB::table('appliance_updates')->where('id', $id)->value('state'));
        $this->assertSame('0.0.0', DB::table('appliance_control')->value('minimum_version'));
        $this->assertSame('idle', DB::table('appliance_control')->value('state'));
    }

    public function test_interrupted_step_reconciles_to_rollback_instead_of_repeating_migration(): void
    {
        $actor = $this->operator(true);
        $candidate = app(Releases::class)->admit($actor, $this->localCandidate());
        config(['appliance.idle_seconds' => 0]);
        $id = app(Updates::class)->request($actor, $candidate);
        app(Updates::class)->advance($id);
        DB::table('appliance_updates')->where('id', $id)->update(['step_token' => (string) Str::uuid(), 'step_deadline' => now()->subMinute()]);
        app(Updates::class)->advance($id);
        $this->assertSame('rollback', DB::table('appliance_updates')->where('id', $id)->value('state'));
        app(Updates::class)->advance($id);
        $this->assertSame('rolled_back_replay', DB::table('appliance_updates')->where('id', $id)->value('state'));
    }

    public function test_live_workflow_blocks_update_and_new_printing_resets_the_sustained_idle_window(): void
    {
        Queue::fake();
        $actor = $this->operator(true);
        $candidate = app(Releases::class)->admit($actor, $this->localCandidate());
        $id = app(Updates::class)->request($actor, $candidate);
        app(Updates::class)->advance($id);
        $target = $this->workflowTarget();
        app(Workflows::class)->create($target['actor'], $target['miner'], $target['slot'], $target['profile'], (string) Str::uuid());
        app(Updates::class)->advance($id);
        $this->assertSame('waiting_idle', DB::table('appliance_updates')->where('id', $id)->value('state'));
        $this->assertNull(DB::table('appliance_control')->value('idle_since'));
        $this->assertContains('workflow_or_safety_attention', app(Maintenance::class)->blockers());
    }

    public function test_failed_rollback_retains_exclusive_maintenance_and_requires_recovery(): void
    {
        $actor = $this->operator(true);
        $candidate = app(Releases::class)->admit($actor, $this->localCandidate());
        config(['appliance.idle_seconds' => 0]);
        $this->app->instance(ReplayRuntime::class, new class extends ReplayRuntime
        {
            public function step(string $operation, array $context): array
            {
                if (in_array($operation, ['health', 'rollback'], true)) {
                    throw new \RuntimeException('synthetic_failure');
                }

                return parent::step($operation, $context);
            }
        });
        $id = app(Updates::class)->request($actor, $candidate);
        for ($step = 0; $step < 10; $step++) {
            app(Updates::class)->advance($id);
        }
        $this->assertSame('recovery_required', DB::table('appliance_updates')->where('id', $id)->value('state'));
        $this->assertSame('maintenance', DB::table('appliance_control')->value('state'));
        $this->assertSame(0, app(Maintenance::class)->acquire((string) Str::ulid(), 0));
    }

    public function test_valid_signatures_do_not_hide_wrong_provenance_material_or_version(): void
    {
        $actor = $this->operator(true);
        foreach (['material', 'version', 'builder'] as $change) {
            $directory = $this->localCandidate(function (array $provenance) use ($change): array {
                if ($change === 'material') {
                    $provenance['predicate']['buildDefinition']['resolvedDependencies'][0]['digest']['gitCommit'] = str_repeat('c', 40);
                } elseif ($change === 'version') {
                    $provenance['predicate']['buildDefinition']['externalParameters']['version'] = '0.9.0';
                } else {
                    $provenance['predicate']['runDetails']['builder']['id'] = 'https://example.invalid/wrong-builder';
                }

                return $provenance;
            });
            try {
                app(Releases::class)->admit($actor, $directory);
                $this->fail('Inconsistent signed provenance accepted');
            } catch (\RuntimeException $failure) {
                $this->assertSame('release_artifact_verification_failed', $failure->getMessage());
            }
        }
        $this->assertSame(0, DB::table('release_candidates')->count());
    }

    public function test_appliance_page_requires_administration_and_displays_retained_backup_status(): void
    {
        $operator = $this->operator();
        $this->actingAs($operator)->get('/appliance')->assertForbidden();
        $actor = $this->operator(true);
        config(['appliance.backup_key' => base64_encode(random_bytes(32))]);
        Livewire::actingAs($actor)->test(Appliance::class)->assertSee('No backups recorded.')->set('reason', 'Synthetic operator backup.')->call('backup')->assertHasNoErrors()->assertSee('verified');
    }
}
