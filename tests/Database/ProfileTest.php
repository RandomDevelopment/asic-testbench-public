<?php

namespace Tests\Database;

use App\Application\Profiles;
use App\Domain\TestTiming;
use App\Livewire\ProfileEditor;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Cache\DatabaseLock;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class ProfileTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate:fresh', ['--force' => true]);
    }

    public function test_startup_deadline_must_exceed_stabilization(): void
    {
        $admin = User::create(['name' => 'Synthetic', 'email' => 'boundary@example.invalid', 'password' => 'synthetic-password-42', 'administrator' => true]);
        $data = config('profiles.defaults');
        $data['test_policy']['startup_timeout_seconds'] = $data['test_policy']['stabilization_seconds'];
        $this->expectException(ValidationException::class);
        app(Profiles::class)->create($admin, 'Synthetic invalid boundary', $data);
    }

    public function test_startup_window_includes_the_initial_sample_phase(): void
    {
        $admin = User::create(['name' => 'Synthetic', 'email' => 'cadence@example.invalid', 'password' => 'synthetic-password-42', 'administrator' => true]);
        $data = config('profiles.defaults');
        $data['test_policy']['stabilization_seconds'] = 61;
        $data['test_policy']['sample_seconds'] = 60;
        $data['test_policy']['max_gap_seconds'] = 60;
        foreach ([62, 120, 121, 180, 181] as $timeout) {
            $data['test_policy']['startup_timeout_seconds'] = $timeout;
            try {
                $id = app(Profiles::class)->create($admin, 'Synthetic cadence '.$timeout, $data);
                $this->assertSame(181, $timeout);
                $this->assertNotEmpty($id);
            } catch (ValidationException $failure) {
                $this->assertLessThanOrEqual(180, $timeout);
                $this->assertArrayHasKey('test_policy', $failure->errors());
            }
        }
        $policy = $data['test_policy'];
        foreach ([1, 1000, 60000] as $delay) {
            $state = TestTiming::initial($policy);
            $state['startup_at_ms'] = 0;
            foreach ([$delay, $delay + 60000, $delay + 120000] as $at) {
                $state = TestTiming::observe($policy, $state, $at, true, true);
            }
            $this->assertSame('testing', $state['status']);
            $this->assertSame($delay + 120000, $state['started_at_ms']);
        }
    }

    public function test_stored_contract_is_independent_of_changed_defaults(): void
    {
        $admin = User::create(['name' => 'Synthetic', 'email' => 'contract@example.invalid', 'password' => 'synthetic-password-42', 'administrator' => true]);
        $profiles = app(Profiles::class);
        $profiles->installDefaults($admin);
        $version = DB::table('profile_versions')->first();
        $this->assertSame(2, $version->schema_version ?? null);
        $data = $profiles->configuration($version->id);
        config(['profiles.defaults' => ['future_field' => 'changed']]);
        $this->assertSame($data, $profiles->configuration($version->id));
        $site = (string) Str::ulid();
        DB::table('sites')->insert(['id' => $site, 'name' => 'Synthetic', 'timezone' => 'UTC']);
        $profiles->select($admin, $site, $version->id);
        $this->assertSame($version->id, DB::table('sites')->value('profile_version_id'));
    }

    public function test_unknown_stored_contract_is_rejected(): void
    {
        $admin = User::create(['name' => 'Synthetic', 'email' => 'unknown-contract@example.invalid', 'password' => 'synthetic-password-42', 'administrator' => true]);
        $profiles = app(Profiles::class);
        $profile = $profiles->create($admin, 'Unknown contract', config('profiles.defaults'));
        $document = json_encode(config('profiles.defaults'), JSON_THROW_ON_ERROR);
        $version = (string) Str::ulid();
        DB::table('profile_versions')->insert(['id' => $version, 'profile_id' => $profile, 'version' => 2, 'schema_version' => 999, 'configuration' => $document, 'content_hash' => hash('sha256', $document), 'created_by' => $admin->getKey()]);
        Livewire::actingAs($admin)->test(ProfileEditor::class)->set('version', $version)->call('loadVersion')
            ->assertHasErrors('configuration')->assertSet('configuration', '')->assertSet('loadedVersion', '');
        $this->expectException(\RuntimeException::class);
        $migration = require database_path('migrations/2026_10_09_000002_version_profile_contract.php');
        $migration->down();
    }

    public function test_historical_duplicate_catalog_entries_remain_readable_and_correctable(): void
    {
        $admin = User::create(['name' => 'Synthetic', 'email' => 'legacy-catalog@example.invalid', 'password' => 'synthetic-password-42', 'administrator' => true]);
        $profiles = app(Profiles::class);
        foreach ([1, 2] as $schema) {
            $profile = (string) Str::ulid();
            DB::table('profiles')->insert(['id' => $profile, 'name' => 'Legacy catalog '.$schema, 'created_by' => $admin->getKey()]);
            $data = config('profiles.defaults');
            $data['firmware_catalog'] = ['approved-v1', 'approved-v1'];
            if ($schema === 1) {
                $data['test_policy'] = ['duration_seconds' => 1800];
            }
            $document = json_encode($data, JSON_THROW_ON_ERROR);
            $version = (string) Str::ulid();
            DB::table('profile_versions')->insert(['id' => $version, 'profile_id' => $profile, 'version' => 1, 'schema_version' => $schema, 'configuration' => $document, 'content_hash' => hash('sha256', $document), 'created_by' => $admin->getKey()]);
            $stored = DB::table('profile_versions')->where('id', $version)->first();

            $this->assertSame($data, $profiles->configuration($version));
            $editor = Livewire::actingAs($admin)->test(ProfileEditor::class)
                ->set('version', $version)->call('loadVersion')->assertHasNoErrors()->assertSet('loadedVersion', $version);
            $this->assertSame($data, json_decode($editor->get('configuration'), true, flags: JSON_THROW_ON_ERROR));
            $corrected = array_replace($data, ['firmware_catalog' => []]);
            $editor->set('configuration', json_encode($corrected, JSON_THROW_ON_ERROR))->call('save')->assertHasNoErrors();
            $this->assertNotSame($version, $editor->get('version'));
            $this->assertSame($corrected, $profiles->configuration($editor->get('version')));
            $this->assertSame($schema, DB::table('profile_versions')->where('id', $editor->get('version'))->value('schema_version'));

            $editor->set('version', $version)->call('loadVersion')->assertHasNoErrors()
                ->set('configuration', json_encode($corrected, JSON_THROW_ON_ERROR))->set('name', 'Corrected clone '.$schema)
                ->call('cloneProfile')->assertHasNoErrors();
            $this->assertSame($corrected, $profiles->configuration($editor->get('version')));
            $this->assertSame($schema, DB::table('profile_versions')->where('id', $editor->get('version'))->value('schema_version'));
            $this->assertEquals($stored, DB::table('profile_versions')->where('id', $version)->first());
            $this->assertSame($data, $profiles->configuration($version));
        }
    }

    public function test_contract_migration_preserves_legacy_documents_and_immutability(): void
    {
        $admin = User::create(['name' => 'Synthetic', 'email' => 'legacy-contract@example.invalid', 'password' => 'synthetic-password-42', 'administrator' => true]);
        $legacy = config('profiles.defaults');
        $legacy['test_policy'] = ['duration_seconds' => 1800];
        app(Profiles::class)->create($admin, 'Legacy', $legacy);
        $before = DB::table('profile_versions')->first();
        $migration = require database_path('migrations/2026_10_09_000002_version_profile_contract.php');
        $migration->down();
        $migration->up();
        $migration->up();
        $after = DB::table('profile_versions')->where('id', $before->id)->first();
        $this->assertSame(1, $after->schema_version);
        $this->assertSame($before->configuration, $after->configuration);
        $this->assertSame($before->content_hash, $after->content_hash);
        $this->expectException(QueryException::class);
        DB::table('profile_versions')->where('id', $before->id)->update(['schema_version' => 2]);
    }

    public function test_clone_selects_its_own_version_before_subsequent_edits(): void
    {
        $admin = User::create(['name' => 'Synthetic', 'email' => 'clone-selection@example.invalid', 'password' => 'synthetic-password-42', 'administrator' => true]);
        $profiles = app(Profiles::class);
        $profiles->installDefaults($admin);
        $source = DB::table('profile_versions')->first();
        $editor = Livewire::actingAs($admin)->test(ProfileEditor::class)
            ->set('version', $source->id)->call('loadVersion')->set('name', 'Selected clone')->call('cloneProfile')->assertHasNoErrors();
        $clone = DB::table('profiles')->where('name', 'Selected clone')->value('id');
        $version = DB::table('profile_versions')->where('profile_id', $clone)->value('id');
        $editor->assertSet('version', $version)->assertSet('loadedVersion', $version);
        $data = $profiles->configuration($version);
        $data['worker_template'] = 'clone-only-{{miner}}';
        $editor->set('configuration', json_encode($data))->call('save')->assertHasNoErrors();
        $this->assertSame(1, DB::table('profile_versions')->where('profile_id', $source->profile_id)->count());
        $this->assertSame(2, DB::table('profile_versions')->where('profile_id', $clone)->count());
        $this->assertSame($source->configuration, DB::table('profile_versions')->where('id', $source->id)->value('configuration'));
    }

    public function test_profile_names_cannot_rewrite_historical_versions(): void
    {
        $admin = User::create(['name' => 'Synthetic', 'email' => 'name-history@example.invalid', 'password' => 'synthetic-password-42', 'administrator' => true]);
        app(Profiles::class)->installDefaults($admin);
        $profile = DB::table('profiles')->first();
        $migration = require database_path('migrations/2026_10_09_000001_protect_profile_identity.php');
        $migration->up();
        $migration->up();
        try {
            DB::table('profiles')->where('id', $profile->id)->update(['name' => 'Rewritten name']);
            $this->fail('A historical profile name was rewritten.');
        } catch (QueryException $exception) {
            $this->assertSame('45000', $exception->errorInfo[0]);
        }
        $this->assertSame($profile->name, DB::table('profiles')->where('id', $profile->id)->value('name'));
    }

    public function test_corrupt_profile_hash_is_rejected_before_loading_or_selection(): void
    {
        $admin = User::create(['name' => 'Synthetic', 'email' => 'hash-check@example.invalid', 'password' => 'synthetic-password-42', 'administrator' => true]);
        $profiles = app(Profiles::class);
        $profile = $profiles->create($admin, 'Synthetic corrupt version', config('profiles.defaults'));
        $version = (string) Str::ulid();
        DB::table('profile_versions')->insert(['id' => $version, 'profile_id' => $profile, 'version' => 2, 'configuration' => json_encode(config('profiles.defaults')), 'content_hash' => str_repeat('0', 64), 'created_by' => $admin->getKey()]);
        $site = (string) Str::ulid();
        DB::table('sites')->insert(['id' => $site, 'name' => 'Synthetic', 'timezone' => 'UTC']);
        Livewire::actingAs($admin)->test(ProfileEditor::class)->set('version', $version)->call('loadVersion')
            ->assertHasErrors('configuration')->assertSet('configuration', '')->assertSet('loadedVersion', '');
        try {
            $profiles->select($admin, $site, $version);
            $this->fail('A corrupt profile version was selected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('configuration', $exception->errors());
        }
        $this->assertNull(DB::table('sites')->where('id', $site)->value('profile_version_id'));
        $this->assertSame(0, DB::table('profile_selection_events')->count());
    }

    public function test_defaults_are_separate_and_edits_preserve_old_versions(): void
    {
        $user = User::query()->create(['name' => 'Synthetic', 'email' => 'profile@example.invalid', 'password' => 'synthetic-password-42', 'administrator' => true]);
        $service = app(Profiles::class);
        $service->installDefaults($user);
        $this->assertSame(3, DB::table('profiles')->count());
        $old = DB::table('profile_versions')->first();
        $data = json_decode($old->configuration, true);
        $data['worker_template'] = 'custom-{{miner}}';
        $new = $service->publish($user, $old->profile_id, $data);
        $this->assertNotSame($old->id, $new);
        $this->assertSame($old->configuration, DB::table('profile_versions')->where('id', $old->id)->value('configuration'));
        $this->assertSame(2, DB::table('profile_versions')->where('profile_id', $old->profile_id)->max('version'));
        $this->assertSame(2, DB::table('profile_versions')->where('profile_id', '!=', $old->profile_id)->count());
    }

    public function test_secret_fields_and_unsafe_templates_are_rejected(): void
    {
        $this->expectException(ValidationException::class);
        Profiles::validate(['pool_password' => 'synthetic', 'worker_template' => '$(unsafe)']);
    }

    public function test_versions_reject_direct_updates_and_selection_keeps_the_exact_version(): void
    {
        $user = User::query()->create(['name' => 'Synthetic', 'email' => 'immutable@example.invalid', 'password' => 'synthetic-password-42', 'administrator' => true]);
        $service = app(Profiles::class);
        $service->installDefaults($user);
        $version = DB::table('profile_versions')->value('id');
        $site = (string) Str::ulid();
        DB::table('sites')->insert(['id' => $site, 'name' => 'Synthetic', 'timezone' => 'UTC']);
        $service->select($user, $site, $version);
        $this->assertSame($version, DB::table('sites')->value('profile_version_id'));
        $this->expectException(QueryException::class);
        DB::table('profile_versions')->where('id', $version)->update(['configuration' => '{}']);
    }

    public function test_operators_cannot_edit_and_clones_do_not_share_values(): void
    {
        $admin = User::query()->create(['name' => 'Synthetic', 'email' => 'clone@example.invalid', 'password' => 'synthetic-password-42', 'administrator' => true]);
        $service = app(Profiles::class);
        $service->installDefaults($admin);
        $version = DB::table('profile_versions')->first();
        $data = json_decode($version->configuration, true);
        $data['worker_template'] = 'clone-{{miner}}';
        $clone = $service->create($admin, 'Synthetic clone', $data);
        $this->assertSame(1, DB::table('profile_versions')->where('profile_id', $clone)->count());
        $this->assertSame($version->configuration, DB::table('profile_versions')->where('id', $version->id)->value('configuration'));
        $operator = User::query()->create(['name' => 'Operator', 'email' => 'operator-profile@example.invalid', 'password' => 'synthetic-password-42']);
        $this->expectException(AuthorizationException::class);
        $service->publish($operator, $clone, $data);
    }

    public function test_editor_binds_saves_to_loaded_version_and_selects_new_version(): void
    {
        $admin = User::query()->create(['name' => 'Synthetic', 'email' => 'editor@example.invalid', 'password' => 'synthetic-password-42', 'administrator' => true]);
        $profiles = app(Profiles::class);
        $profiles->installDefaults($admin);
        $versions = DB::table('profile_versions')->get();
        $editor = Livewire::actingAs($admin)->test(ProfileEditor::class)
            ->set('version', $versions[0]->id)->call('loadVersion')
            ->set('version', $versions[1]->id)->call('save')->assertHasErrors('version');
        $this->assertSame(3, DB::table('profile_versions')->count());
        $editor->set('version', $versions[0]->id)->call('loadVersion')->call('save')->assertHasNoErrors()
            ->assertSee('A new immutable version was saved.');
        $new = DB::table('profile_versions')->where('profile_id', $versions[0]->profile_id)->where('version', 2)->value('id');
        $editor->assertSet('version', $new)->assertSet('loadedVersion', $new);
    }

    public function test_invalid_profile_shapes_and_boundary_values_are_rejected(): void
    {
        $defaults = config('profiles.defaults');
        $cases = [
            ['pools' => [['url' => 'stratum+tcp://pool.example.invalid:0', 'worker_template' => '{{miner}}']]],
            ['pools' => [['url' => 'stratum+tcp://pool.example.invalid:99999', 'worker_template' => '{{miner}}']]],
            ['worker_template' => "{{miner}}\n"],
            ['pools' => [['url' => 'stratum+tcp://pool..example:3333', 'worker_template' => '{{miner}}']]],
            ['pools' => [['url' => 'stratum+tcp://-:3333', 'worker_template' => '{{miner}}']]],
            ['print_default' => '0'],
            ['test_policy' => ['duration_seconds' => '1800']],
            ['firmware_catalog' => ['preferred' => 'manifest-id']],
            ['pools' => ['primary' => ['url' => 'stratum+tcp://pool.example.invalid:3333', 'worker_template' => '{{miner}}']]],
        ];
        foreach ($cases as $case) {
            try {
                Profiles::validate(array_replace($defaults, $case));
                $this->fail('An invalid profile was accepted.');
            } catch (ValidationException $exception) {
                $this->assertNotEmpty($exception->errors());
            }
        }
        foreach (['pool.example.invalid', '192.0.2.1', '[2001:db8::1]'] as $host) {
            Profiles::validate(array_replace($defaults, ['pools' => [['url' => 'stratum+tcp://'.$host.':65535', 'worker_template' => '{{miner}}']]]));
        }
    }

    public function test_livewire_validation_feedback_is_visible_and_defaults_are_idempotent(): void
    {
        $admin = User::query()->create(['name' => 'Synthetic', 'email' => 'feedback@example.invalid', 'password' => 'synthetic-password-42', 'administrator' => true]);
        $editor = Livewire::actingAs($admin)->test(ProfileEditor::class)
            ->call('installDefaults')->assertSee('Default profiles installed.')
            ->call('installDefaults')->assertSee('Default profiles installed.');
        $this->assertSame(3, DB::table('profile_versions')->count());
        $version = DB::table('profile_versions')->value('id');
        $invalid = array_replace(config('profiles.defaults'), ['worker_template' => "unsafe\n"]);
        $editor->set('version', $version)->call('loadVersion')->call('installDefaults')->assertSee('Default profiles installed.')->set('configuration', json_encode($invalid))
            ->call('save')->assertHasErrors('worker_template')->assertSee('Use only letters')->assertDontSee('Default profiles installed.');
    }

    public function test_concurrent_default_installers_both_complete(): void
    {
        $admin = User::query()->create(['name' => 'Synthetic', 'email' => 'concurrent-profile@example.invalid', 'password' => 'synthetic-password-42', 'administrator' => true]);
        $processes = [new Process([PHP_BINARY, base_path('tests/Fixtures/install-profile-defaults.php'), (string) $admin->getKey()]), new Process([PHP_BINARY, base_path('tests/Fixtures/install-profile-defaults.php'), (string) $admin->getKey()])];
        foreach ($processes as $process) {
            $process->start();
        }
        foreach ($processes as $process) {
            $this->assertSame(0, $process->wait(), $process->getErrorOutput().$process->getOutput());
        }
        $this->assertSame(3, DB::table('profiles')->count());
        $this->assertSame(3, DB::table('profile_versions')->count());
    }

    public function test_defaults_lock_is_retained_until_transaction_commit(): void
    {
        $admin = User::query()->create(['name' => 'Synthetic', 'email' => 'lease-profile@example.invalid', 'password' => 'synthetic-password-42', 'administrator' => true]);
        config(['database.connections.defaults_probe' => config('database.connections.'.config('database.default'))]);
        $connection = DB::connection('defaults_probe');
        $connection->statement('SET SESSION innodb_lock_wait_timeout = 1');
        $observed = false;
        DB::listen(function ($query) use ($connection, &$observed) {
            if ($observed || ! str_contains($query->sql, 'insert into `profiles`')) {
                return;
            }
            $observed = true;
            Carbon::setTestNow(now()->addHour());
            $competitor = new DatabaseLock($connection, 'cache_locks', 'profile-default-installation', 30);
            $acquired = false;
            try {
                $acquired = $competitor->get();
                $this->fail('An expired lease allowed another defaults installer into the transaction.');
            } catch (QueryException $exception) {
                $this->assertSame(1205, $exception->errorInfo[1]);
            } finally {
                if ($acquired) {
                    $competitor->release();
                }
                Carbon::setTestNow();
            }
        });
        try {
            app(Profiles::class)->installDefaults($admin);
            $this->assertTrue($observed);
            $this->assertSame(3, DB::table('profiles')->count());
        } finally {
            DB::purge('defaults_probe');
        }
    }

    public function test_selection_migration_can_resume_and_preserves_history(): void
    {
        $this->test_selection_records_previous_version_actor_and_time();
        $event = DB::table('profile_selection_events')->first();
        $migration = require database_path('migrations/2026_10_08_020001_create_profile_selection_events.php');
        $migration->up();
        $this->assertEquals($event, DB::table('profile_selection_events')->where('id', $event->id)->first());
    }

    public function test_selection_history_rejects_updates_and_deletes(): void
    {
        $migration = require database_path('migrations/2026_10_09_000000_protect_profile_selection_history.php');
        $migration->up();
        $migration->up();
        $this->test_selection_records_previous_version_actor_and_time();
        $event = DB::table('profile_selection_events')->first();
        foreach (['update', 'delete'] as $operation) {
            try {
                $query = DB::table('profile_selection_events')->where('id', $event->id);
                if ($operation === 'update') {
                    $query->update(['from_version_id' => null]);
                } else {
                    $query->delete();
                }
                $this->fail('Selection history accepted '.$operation.'.');
            } catch (QueryException $exception) {
                $this->assertSame('45000', $exception->errorInfo[0]);
            }
        }
        $this->assertEquals($event, DB::table('profile_selection_events')->where('id', $event->id)->first());
    }

    public function test_concurrent_profile_name_conflicts_are_validation_errors(): void
    {
        $admin = User::query()->create(['name' => 'Synthetic', 'email' => 'name-race@example.invalid', 'password' => 'synthetic-password-42', 'administrator' => true]);
        config(['database.connections.name_probe' => config('database.connections.'.config('database.default'))]);
        $competitor = DB::connection('name_probe');
        $raced = false;
        DB::listen(function ($query) use ($admin, $competitor, &$raced) {
            if ($raced || ! str_contains($query->sql, 'count(*)') || ! str_contains($query->sql, '`profiles`') || ! in_array('Racing clone', $query->bindings, true)) {
                return;
            }
            $raced = true;
            $competitor->table('profiles')->insert(['id' => (string) Str::ulid(), 'name' => 'Racing clone', 'created_by' => $admin->getKey()]);
        });
        try {
            try {
                app(Profiles::class)->create($admin, 'Racing clone', config('profiles.defaults'));
                $this->fail('A concurrent duplicate name was accepted.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('name', $exception->errors());
            }
            $this->assertTrue($raced);
            $this->assertSame(1, DB::table('profiles')->where('name', 'Racing clone')->count());
            $this->assertSame(0, DB::table('profile_versions')->count());
        } finally {
            DB::purge('name_probe');
        }
    }

    public function test_site_constraint_is_restored_after_column_only_migration(): void
    {
        Schema::table('sites', function ($table) {
            $table->dropForeign(['profile_version_id']);
        });
        $migration = require database_path('migrations/2026_10_08_020000_create_profiles.php');
        $migration->up();
        $this->assertTrue(in_array(['profile_version_id'], array_column(Schema::getForeignKeys('sites'), 'columns'), true));
    }

    public function test_clone_requires_the_selected_version_to_be_loaded(): void
    {
        $admin = User::create(['name' => 'Synthetic', 'email' => 'clone-source@example.invalid', 'password' => 'synthetic-password-42', 'administrator' => true]);
        app(Profiles::class)->installDefaults($admin);
        $versions = DB::table('profile_versions')->pluck('id');
        Livewire::actingAs($admin)->test(ProfileEditor::class)
            ->set('version', $versions[0])->call('loadVersion')
            ->set('version', $versions[1])->set('name', 'Stale source clone')
            ->call('cloneProfile')->assertHasErrors('version');
        $this->assertSame(0, DB::table('profiles')->where('name', 'Stale source clone')->count());
    }

    public function test_profile_migration_resumes_without_rewriting_versions(): void
    {
        $admin = User::query()->create(['name' => 'Synthetic', 'email' => 'profile-recovery@example.invalid', 'password' => 'synthetic-password-42', 'administrator' => true]);
        app(Profiles::class)->installDefaults($admin);
        $version = DB::table('profile_versions')->first();
        $migration = require database_path('migrations/2026_10_08_020000_create_profiles.php');
        $migration->up();
        $this->assertSame($version->configuration, DB::table('profile_versions')->where('id', $version->id)->value('configuration'));
        $this->assertSame(3, DB::table('profiles')->count());
    }

    public function test_selection_records_previous_version_actor_and_time(): void
    {
        $admin = User::query()->create(['name' => 'Synthetic', 'email' => 'selection-audit@example.invalid', 'password' => 'synthetic-password-42', 'administrator' => true]);
        $service = app(Profiles::class);
        $service->installDefaults($admin);
        $versions = DB::table('profile_versions')->get();
        $site = (string) Str::ulid();
        DB::table('sites')->insert(['id' => $site, 'name' => 'Synthetic', 'timezone' => 'UTC']);
        $service->select($admin, $site, $versions[0]->id);
        $service->select($admin, $site, $versions[1]->id);
        $this->assertSame(2, DB::table('profile_selection_events')->count());
        $event = DB::table('profile_selection_events')->where('from_version_id', $versions[0]->id)->first();
        $this->assertSame($site, $event->site_id);
        $this->assertSame($versions[1]->id, $event->to_version_id);
        $this->assertSame($admin->getKey(), $event->actor_user_id);
        $this->assertNotNull($event->created_at);
        $this->assertNotNull(DB::table('sites')->where('id', $site)->value('updated_at'));
        Livewire::actingAs($admin)->test(ProfileEditor::class)->call('selectProfile')->assertHasErrors(['site', 'version']);
    }

    public function test_blank_version_selection_has_visible_validation_feedback(): void
    {
        $admin = User::query()->create(['name' => 'Synthetic', 'email' => 'blank-profile@example.invalid', 'password' => 'synthetic-password-42', 'administrator' => true]);
        Livewire::actingAs($admin)->test(ProfileEditor::class)->call('loadVersion')->assertHasErrors('version');
    }

    public function test_livewire_profile_view_and_default_installation(): void
    {
        $admin = User::query()->create(['name' => 'Synthetic', 'email' => 'ui-profile@example.invalid', 'password' => 'synthetic-password-42', 'administrator' => true]);
        Livewire::actingAs($admin)->test(ProfileEditor::class)
            ->call('installDefaults')->assertSee('MegaMiner')->assertSee('Random Development')->assertSee('Generic/custom');
        $this->assertSame(3, DB::table('profile_versions')->count());
    }

    public function test_sensor_requirement_cannot_exceed_the_supported_parser_fields(): void
    {
        $data = config('profiles.defaults');
        foreach ([1, 2, 3, 16] as $count) {
            $data['test_policy']['thresholds']['min_sensors_per_board'] = $count;
            try {
                Profiles::validate($data);
                $this->assertLessThanOrEqual(2, $count);
            } catch (ValidationException $failure) {
                $this->assertGreaterThan(2, $count);
                $this->assertArrayHasKey('policy.thresholds.min_sensors_per_board', $failure->errors());
            }
        }
    }

    public function test_evaluation_row_budget_reserves_the_entire_startup_deadline(): void
    {
        $data = config('profiles.defaults');
        $data['test_policy']['sample_seconds'] = 5;
        $data['test_policy']['startup_timeout_seconds'] = 450;
        $data['test_policy']['duration_seconds'] = 2105;
        Profiles::validate($data);
        $data['test_policy']['duration_seconds'] = 2110;
        try {
            Profiles::validate($data);
            $this->fail('The evaluation row budget must reserve startup captures.');
        } catch (ValidationException $failure) {
            $this->assertArrayHasKey('test_policy', $failure->errors());
        }
        $data['test_policy']['duration_seconds'] = 2400;
        $data['test_policy']['stabilization_seconds'] = 600;
        $data['test_policy']['startup_timeout_seconds'] = 900;
        $this->expectException(ValidationException::class);
        Profiles::validate($data);
    }

    public function test_profile_rejects_duration_and_cadence_exceeding_supported_interval(): void
    {
        $admin = User::query()->create(['name' => 'Synthetic', 'email' => 'large-window@example.invalid', 'password' => 'synthetic-password-42', 'administrator' => true]);
        $policy = TestTiming::defaults();
        $policy['duration_seconds'] = 3600;
        $policy['sample_seconds'] = 5;
        $this->expectException(ValidationException::class);
        $data = config('profiles.defaults');
        $data['test_policy'] = $policy;
        app(Profiles::class)->create($admin, 'Unsupported evidence window', $data);
    }
}
