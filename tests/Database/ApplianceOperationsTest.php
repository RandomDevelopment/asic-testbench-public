<?php

namespace Tests\Database;

use App\Application\ApplianceEvidence;
use App\Application\Backups;
use App\Application\Maintenance;
use App\Application\Printing;
use App\Application\Releases;
use App\Application\ReportArtifacts;
use App\Application\Reports;
use App\Application\Updates;
use App\Application\Workflows;
use App\Domain\WorkflowFailure;
use App\Infrastructure\Appliance\ReplayRuntime;
use App\Livewire\Appliance;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\CatalogArtifacts;
use Tests\Support\FirmwareFixtures;
use Tests\Support\ReleaseFixtures;
use Tests\Support\ReusesDatabaseSchema;
use Tests\Support\WorkflowFixtures;
use Tests\TestCase;

class ApplianceOperationsTest extends TestCase
{
    use FirmwareFixtures;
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

    public function test_maintenance_reuses_a_completed_workflow_but_rejects_conflicts_and_new_work(): void
    {
        Queue::fake();
        $target = $this->workflowTarget();
        $id = $this->completedWorkflow($target);
        app(Reports::class)->reconcile($id);
        app(ReportArtifacts::class)->render($id);
        $run = DB::table('workflow_runs')->where('id', $id)->first();
        $this->assertSame('complete', $run->state);
        $this->assertGreaterThan(0, app(Maintenance::class)->acquire((string) Str::ulid(), 0));
        $control = DB::table('appliance_control')->first();
        $events = DB::table('workflow_events')->count();
        $leases = DB::table('workflow_lease_claims')->count();
        Queue::fake();

        $this->assertSame($id, app(Workflows::class)->create($target['actor'], $run->miner_id, $run->slot_id, $run->profile_version_id, $run->idempotency_key));
        foreach ([[$run->idempotency_key, (string) Str::ulid(), 'idempotency_conflict'], [(string) Str::uuid(), $run->miner_id, 'maintenance_active']] as [$key, $miner, $expected]) {
            try {
                app(Workflows::class)->create($target['actor'], $miner, $run->slot_id, $run->profile_version_id, $key);
                $this->fail('A conflicting or new workflow was accepted during maintenance.');
            } catch (WorkflowFailure $failure) {
                $this->assertSame($expected, $failure->getMessage());
            }
        }
        $this->assertSame(1, DB::table('workflow_runs')->count());
        $this->assertEquals($run, DB::table('workflow_runs')->where('id', $id)->first());
        $this->assertSame($events, DB::table('workflow_events')->count());
        $this->assertSame($leases, DB::table('workflow_lease_claims')->count());
        $this->assertEquals($control, DB::table('appliance_control')->first());
        Queue::assertNothingPushed();
    }

    public function test_maintenance_reuses_completed_prints_but_rejects_conflicts_and_new_work(): void
    {
        Queue::fake();
        $actor = $this->operator(true);
        $printing = app(Printing::class);
        $printer = $printing->configure($actor, ['name' => 'Synthetic', 'backend' => 'replay', 'uri' => 'ipp://192.0.2.10:631/ipp/print', 'replay_scenario' => 'ready']);
        $id = $printing->request($actor, $printer, null);
        $printing->submit($id);
        $printing->poll($id);
        $intent = (string) Str::uuid();
        $reprint = $printing->request($actor, $printer, null, parentId: $id, intent: $intent, reason: 'Synthetic linked reprint.');
        $printing->submit($reprint);
        $printing->poll($reprint);
        $this->assertSame(2, DB::table('print_jobs')->where('state', 'completed')->count());
        $this->assertGreaterThan(0, app(Maintenance::class)->acquire((string) Str::ulid(), 0));
        $control = DB::table('appliance_control')->first();
        $jobs = DB::table('print_jobs')->orderBy('id')->get();
        $events = DB::table('print_events')->count();
        Queue::fake();

        $this->assertSame($id, $printing->request($actor, $printer, null));
        $this->assertSame($reprint, $printing->request($actor, $printer, null, parentId: $id, intent: $intent, reason: 'Synthetic linked reprint.'));
        foreach ([fn () => $printing->request($actor, $printer, null, copies: 2, parentId: $id, intent: $intent, reason: 'Synthetic linked reprint.'), fn () => $printing->request($actor, $printer, null, parentId: $id, intent: $intent, reason: 'Changed reason.')] as $conflict) {
            try {
                $conflict();
                $this->fail('A changed print retry was accepted.');
            } catch (HttpException $failure) {
                $this->assertSame(409, $failure->getStatusCode());
            }
        }
        foreach ([fn () => $printing->request($actor, $printer, null, copies: 2), fn () => $printing->request($actor, $printer, null, parentId: $id, intent: (string) Str::uuid(), reason: 'New reprint.')] as $newRequest) {
            try {
                $newRequest();
                $this->fail('New print work was accepted during maintenance.');
            } catch (WorkflowFailure $failure) {
                $this->assertSame('maintenance_active', $failure->getMessage());
            }
        }
        $this->assertEquals($jobs, DB::table('print_jobs')->orderBy('id')->get());
        $this->assertSame($events, DB::table('print_events')->count());
        $this->assertEquals($control, DB::table('appliance_control')->first());
        Queue::assertNothingPushed();
    }

    public function test_backup_round_trip_verifies_bytes_schema_and_source_identity_without_a_key(): void
    {
        $actor = $this->operator(true);
        $id = app(Backups::class)->create($actor, 'operator_requested');
        $document = app(Backups::class)->verify($id);
        $this->assertSame('database-snapshot-1.0', $document['schema_version']);
        $this->assertSame(hash('sha256', DB::connection()->getDatabaseName()), $document['metadata']['source_database']);
        $this->assertSame(config('app.key'), $document['configuration']['app_key']);
        $this->assertNotEmpty($document['tables']['users']);
        $this->assertSame('verified', DB::table('appliance_backups')->where('id', $id)->value('state'));
        $path = config('appliance.backup_root').'/'.$id.'.bin';
        $this->assertSame(0600, fileperms($path) & 0777);
        file_put_contents($path, 'corrupted', FILE_APPEND);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('backup_integrity_failed');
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

    public function test_backup_counts_encoded_artifacts_in_the_cumulative_budget_and_releases_maintenance(): void
    {
        $actor = $this->operator(true);
        for ($index = 0; $index < 4; $index++) {
            app(ApplianceEvidence::class)->record((string) Str::ulid(), 'synthetic_large_evidence', ['payload' => str_repeat('x', 6 * 1048576)]);
        }
        $artifacts = [];
        foreach (['y', 'z'] as $payload) {
            $bytes = str_repeat($payload, 8 * 1048576);
            $metadata = array_replace(CatalogArtifacts::manifest(), ['version' => 'synthetic-2.0-'.$payload, 'sha256' => hash('sha256', $bytes), 'size_bytes' => strlen($bytes)]);
            $artifacts[] = $this->intakeFirmware($actor, $metadata, $bytes);
        }
        unset($bytes);
        try {
            app(Backups::class)->create($actor, 'Synthetic aggregate budget check.');
            $this->fail('The cumulative backup budget was not enforced.');
        } catch (\RuntimeException $failure) {
            $this->assertSame('backup_failed', $failure->getMessage());
        } finally {
            foreach ($artifacts as $artifact) {
                unlink(storage_path('firmware-private/'.$artifact));
            }
        }
        $this->assertSame('failed', DB::table('appliance_backups')->value('state'));
        $this->assertNull(DB::table('appliance_backups')->value('storage_path'));
        $this->assertSame('idle', DB::table('appliance_control')->value('state'));
        $this->assertNull(DB::table('appliance_control')->value('owner_id'));
    }

    public function test_update_requires_sustained_idle_and_verified_backup_then_commits_only_replay_state(): void
    {
        $actor = $this->operator(true);
        $candidate = app(Releases::class)->admit($actor, $this->localCandidate());
        $id = app(Updates::class)->request($actor, $candidate);
        $this->app->instance(Releases::class, new class extends Releases
        {
            public function verify(string $id, bool $installedRollback = false): array
            {
                if (DB::transactionLevel() !== 0) {
                    throw new \RuntimeException('Artifact verification held database locks.');
                }

                return parent::verify($id, $installedRollback);
            }
        });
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

    public function test_interrupted_backup_reconciles_before_update_rollback_releases_maintenance(): void
    {
        $actor = $this->operator(true);
        $candidate = app(Releases::class)->admit($actor, $this->localCandidate());
        config(['appliance.idle_seconds' => 0]);
        $id = app(Updates::class)->request($actor, $candidate);
        app(Updates::class)->advance($id);
        $backup = (string) Str::ulid();
        DB::table('appliance_backups')->insert(['id' => $backup, 'state' => 'creating', 'document' => '{}', 'content_hash' => hash('sha256', '{}'), 'created_by' => $actor->getKey(), 'created_at' => now()->subMinute(), 'updated_at' => now()->subMinute()]);
        DB::table('appliance_updates')->where('id', $id)->update(['state' => 'backup', 'step_token' => (string) Str::uuid(), 'step_deadline' => now()->subMinute()]);
        app(Updates::class)->advance($id);
        $this->assertSame('interrupted', DB::table('appliance_backups')->where('id', $backup)->value('state'));
        $this->assertSame('maintenance', DB::table('appliance_control')->value('state'));
        $this->assertSame($id, DB::table('appliance_control')->value('owner_id'));
        app(Updates::class)->advance($id);
        $this->assertSame('rolled_back_replay', DB::table('appliance_updates')->where('id', $id)->value('state'));
        $this->assertNotContains('backup_work', app(Maintenance::class)->blockers());
        $replacement = app(Backups::class)->create($actor, 'Retry after interrupted update backup.');
        $this->assertSame('verified', DB::table('appliance_backups')->where('id', $replacement)->value('state'));
    }

    public function test_interrupted_standalone_backup_releases_only_its_own_maintenance_after_its_deadline(): void
    {
        $actor = $this->operator(true);
        $id = (string) Str::ulid();
        $fence = app(Maintenance::class)->acquire($id, 0);
        DB::table('appliance_backups')->insert(['id' => $id, 'state' => 'creating', 'document' => '{}', 'content_hash' => hash('sha256', '{}'), 'created_by' => $actor->getKey(), 'created_at' => now(), 'updated_at' => now()]);
        app(Backups::class)->reconcile();
        $this->assertSame('creating', DB::table('appliance_backups')->where('id', $id)->value('state'));
        $this->assertSame(0, app(Maintenance::class)->acquire((string) Str::ulid(), 0));
        Carbon::setTestNow(now()->addSeconds(31));
        try {
            app(Backups::class)->reconcile();
            $this->assertSame('interrupted', DB::table('appliance_backups')->where('id', $id)->value('state'));
            $this->assertSame('idle', DB::table('appliance_control')->value('state'));
            $owner = (string) Str::ulid();
            $this->assertSame($fence + 1, app(Maintenance::class)->acquire($owner, 0));
            app(Backups::class)->reconcile();
            $this->assertSame($owner, DB::table('appliance_control')->value('owner_id'));
            $this->assertSame(1, DB::table('appliance_events')->where('operation_id', $id)->where('kind', 'backup_interrupted')->count());
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_expired_writers_cannot_publish_or_release_a_replacement_maintenance_owner(): void
    {
        $actor = $this->operator(true);
        foreach ([false, true] as $reconcile) {
            $owner = (string) Str::ulid();
            $race = (object) ['armed' => true, 'backup' => null, 'fence' => null];
            DB::listen(function ($query) use ($race, $reconcile, $owner): void {
                if (! $race->armed || DB::transactionLevel() !== 0 || ! str_contains(strtolower($query->sql), 'information_schema.columns')) {
                    return;
                }
                $race->armed = false;
                $race->backup = DB::table('appliance_backups')->where('state', 'creating')->first();
                Carbon::setTestNow(now()->addSeconds(31));
                if ($reconcile) {
                    app(Backups::class)->reconcile();
                    $race->fence = app(Maintenance::class)->acquire($owner, 0);
                }
            });
            try {
                app(Backups::class)->create($actor, 'Synthetic late writer.');
                $this->fail('An expired backup writer published its archive.');
            } catch (\RuntimeException $failure) {
                $this->assertSame('backup_failed', $failure->getMessage());
                $this->assertFalse($race->armed);
                $this->assertNotNull($race->backup);
                $backup = DB::table('appliance_backups')->where('id', $race->backup->id)->first();
                $this->assertSame($reconcile ? 'interrupted' : 'failed', $backup->state);
                $this->assertNull($backup->archive_hash);
                $this->assertNull($backup->storage_path);
                $this->assertFileDoesNotExist(config('appliance.backup_root').'/'.$backup->id.'.bin');
                $this->assertSame(0, DB::table('appliance_events')->where('operation_id', $backup->id)->where('kind', 'backup_verified')->count());
                $this->assertSame($reconcile ? $owner : null, DB::table('appliance_control')->value('owner_id'));
                if ($reconcile) {
                    $this->assertGreaterThan(0, $race->fence);
                    app(Maintenance::class)->release($owner, $race->fence);
                }
            } finally {
                Carbon::setTestNow();
            }
        }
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
        $fence = DB::table('appliance_control')->value('fence');
        try {
            app(Updates::class)->request($actor, $candidate);
            $this->fail('Recovery started without explicit authorization.');
        } catch (\RuntimeException $failure) {
            $this->assertSame('update_already_pending', $failure->getMessage());
        }
        DB::table('appliance_control')->where('id', 1)->update(['minimum_sequence' => 3, 'minimum_version' => '2.0.0']);
        config(['appliance.revoked_digests' => [str_repeat('a', 64)]]);
        try {
            app(Releases::class)->authorizeRecovery($actor, $candidate, 'A revoked candidate must remain blocked.');
            $this->fail('A revoked recovery candidate was authorized.');
        } catch (\RuntimeException) {
            $this->assertNull(DB::table('appliance_control')->value('recovery_candidate_id'));
            $this->assertSame('maintenance', DB::table('appliance_control')->value('state'));
        }
        config(['appliance.revoked_digests' => []]);
        app(Releases::class)->authorizeRecovery($actor, $candidate, 'Retry the verified candidate after repairing replay health.');
        $this->assertSame('maintenance', DB::table('appliance_control')->value('state'));
        $this->assertSame($id, DB::table('appliance_control')->value('owner_id'));
        $this->app->instance(ReplayRuntime::class, new ReplayRuntime);
        $recovery = app(Updates::class)->request($actor, $candidate);
        $this->assertNotSame($id, $recovery);
        $this->assertSame('rejected', DB::table('appliance_updates')->where('id', $id)->value('state'));
        $this->assertSame('prefetch', DB::table('appliance_updates')->where('id', $recovery)->value('state'));
        $this->assertSame('maintenance', DB::table('appliance_control')->value('state'));
        $this->assertSame($fence + 1, DB::table('appliance_control')->value('fence'));
        $this->assertSame($recovery, DB::table('appliance_control')->value('owner_id'));
        for ($step = 0; $step < 8; $step++) {
            app(Updates::class)->advance($recovery);
        }
        $this->assertSame('complete_replay', DB::table('appliance_updates')->where('id', $recovery)->value('state'));
        $this->assertSame('idle', DB::table('appliance_control')->value('state'));
        $this->assertNull(DB::table('appliance_control')->value('recovery_candidate_id'));
        $this->assertSame(3, DB::table('appliance_control')->value('minimum_sequence'));
        $this->assertSame('2.0.0', DB::table('appliance_control')->value('minimum_version'));
        $this->assertSame(1, DB::table('appliance_events')->where('operation_id', $id)->where('kind', 'recovery_superseded')->count());
    }

    public function test_recovery_authorization_cannot_replace_an_active_update_or_an_isolated_restore_fence(): void
    {
        $actor = $this->operator(true);
        $candidate = app(Releases::class)->admit($actor, $this->localCandidate());
        config(['appliance.idle_seconds' => 0]);
        $id = app(Updates::class)->request($actor, $candidate);
        app(Updates::class)->advance($id);
        foreach (['maintenance', 'recovery_required'] as $state) {
            DB::table('appliance_control')->where('id', 1)->update(['state' => $state]);
            try {
                app(Releases::class)->authorizeRecovery($actor, $candidate, 'Must not bypass an unfinished operation.');
                $this->fail('An unsafe recovery was authorized.');
            } catch (\RuntimeException $failure) {
                $this->assertSame('recovery_candidate_unavailable', $failure->getMessage());
            }
            $this->assertNull(DB::table('appliance_control')->value('recovery_candidate_id'));
        }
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

    public function test_development_update_release_reconciles_the_same_fence_after_interruption(): void
    {
        $owner = (string) Str::ulid();
        $fence = app(Maintenance::class)->acquire($owner, 0);
        $this->assertGreaterThan(0, $fence);

        $release = ['action' => 'release', 'owner' => $owner, 'fence' => $fence];
        $this->assertSame(0, Artisan::call('app:development-update', $release));
        $this->assertSame(0, Artisan::call('app:development-update', $release));
        $newOwner = (string) Str::ulid();
        $this->assertGreaterThan($fence, app(Maintenance::class)->acquire($newOwner, 0));
        $this->assertSame(1, Artisan::call('app:development-update', $release));
        $this->assertSame($newOwner, DB::table('appliance_control')->where('id', 1)->value('owner_id'));
    }

    public function test_appliance_page_requires_administration_and_displays_retained_backup_status(): void
    {
        $operator = $this->operator();
        $this->actingAs($operator)->get('/appliance')->assertForbidden();
        $actor = $this->operator(true);
        Livewire::actingAs($actor)->test(Appliance::class)->assertSee('No backups recorded.')->set('reason', 'Synthetic operator backup.')->call('backup')->assertHasNoErrors()->assertSee('verified');
    }
}
