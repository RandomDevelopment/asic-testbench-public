<?php

namespace Tests\Database;

use App\Application\Profiles;
use App\Livewire\ProfileEditor;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class ProfileTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate:fresh', ['--force' => true]);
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

    public function test_livewire_profile_view_and_default_installation(): void
    {
        $admin = User::query()->create(['name' => 'Synthetic', 'email' => 'ui-profile@example.invalid', 'password' => 'synthetic-password-42', 'administrator' => true]);
        Livewire::actingAs($admin)->test(ProfileEditor::class)
            ->call('installDefaults')->assertSee('MegaMiner')->assertSee('Random Development')->assertSee('Generic/custom');
        $this->assertSame(3, DB::table('profile_versions')->count());
    }
}
