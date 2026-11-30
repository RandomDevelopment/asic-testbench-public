<?php

namespace Tests\Database;

use App\Application\ApplianceBenchConfig;
use App\Application\DevelopmentUpdatePreferences;
use App\Application\OperatorSetup;
use App\Application\Profiles;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\ReusesDatabaseSchema;
use Tests\TestCase;

class OperatorSetupTest extends TestCase
{
    use ReusesDatabaseSchema;

    public function test_wizard_stages_settings_until_review_and_acknowledges_only_the_displayed_revision(): void
    {
        $preferences = tempnam(sys_get_temp_dir(), 'tb-update-pref-');
        $status = tempnam(sys_get_temp_dir(), 'tb-update-status-');
        try {
            file_put_contents($preferences, '{}');
            config(['development.appliance_mode' => true, 'appliance.update_preferences' => $preferences, 'appliance.update_status' => $status]);
            Http::preventStrayRequests();
            $this->get('/bench')->assertRedirect('/onboarding');

            $this->step('access', ['access' => 'open', 'password' => 'discarded-input']);
            $this->post('/onboarding/site', ['revision' => 'new', 'site_name' => 'Stale operator', 'timezone' => 'UTC'])->assertConflict();
            $this->step('site', ['site_name' => 'Garage', 'timezone' => 'America/Chicago']);
            $this->from('/onboarding')->post('/onboarding/network', ['revision' => $this->revision(), 'miner_scope' => '192.0.2.0/28'])
                ->assertSessionHasErrors('network_reviewed');
            $this->step('network', ['miner_scope' => '192.0.2.0/28', 'network_reviewed' => '1']);
            $this->step('slots', ['slot_names' => "Position 1\nPosition 2"]);
            $this->step('profile', ['profile_version' => 'preset:MegaMiner', 'target_firmware' => 'stock']);
            $this->step('printer', ['printer_name' => 'Bench printer', 'uri' => 'ipp://192.0.2.10:631/ipp/print', 'printer_reviewed' => '1']);
            $this->from('/onboarding')->post('/onboarding/updates', ['revision' => $this->revision(), 'automatic' => '1'])
                ->assertSessionHasErrors('update_reviewed');
            $this->postJson('/onboarding/updates', ['revision' => $this->revision(), 'automatic' => true])
                ->assertUnprocessable()->assertJsonValidationErrors('update_reviewed');
            $this->step('updates', ['automatic' => '1', 'update_reviewed' => '1']);
            $this->from('/onboarding')->post('/onboarding/review', ['revision' => $this->revision()])->assertSessionHasErrors('reviewed');

            $setup = app(OperatorSetup::class);
            $updates = app(DevelopmentUpdatePreferences::class);
            self::assertNull($setup->control()->value('miner_scope'));
            self::assertFalse($updates->automatic());
            self::assertSame(0, DB::table('sites')->count());
            self::assertSame(0, DB::table('printers')->count());
            self::assertStringNotContainsString('discarded-input', $setup->control()->value('setup_draft'));
            $this->get('/bench')->assertRedirect('/onboarding');
            $this->step('review', ['reviewed' => '1'], '/bench');

            self::assertNotNull($setup->control()->value('setup_completed_at'));
            self::assertNull($setup->control()->value('setup_draft'));
            self::assertSame('stock', $setup->control()->value('target_firmware'));
            self::assertSame('192.0.2.0/28', $setup->control()->value('miner_scope'));
            self::assertSame(DB::table('printers')->sole()->id, $setup->control()->value('bench_printer_id'));
            self::assertSame(DB::table('profiles')->join('profile_versions', 'profile_versions.profile_id', '=', 'profiles.id')->where('profiles.name', 'MegaMiner')->value('profile_versions.id'), DB::table('sites')->sole()->profile_version_id);
            self::assertSame(2, DB::table('bench_slots')->count());
            self::assertSame(0, DB::table('discovery_runs')->count());
            self::assertSame(0, DB::table('print_jobs')->count());
            self::assertTrue($updates->automatic());
            Http::assertNothingSent();
            $this->post('/onboarding/reset', ['revision' => 'new'])->assertNotFound();
            $this->get('/onboarding')->assertNotFound();
            $this->get('/onboarding/update')->assertNotFound();

            $first = str_repeat('a', 40);
            $second = str_repeat('b', 40);
            file_put_contents($status, json_encode(['post_update_pending' => $first]));
            $this->get('/bench')->assertRedirect('/onboarding/update');
            $this->get('/onboarding/update')->assertOk()->assertSee($first);
            file_put_contents($status, json_encode(['post_update_pending' => $second]));
            $this->post('/onboarding/update', ['revision' => $first, 'reviewed' => '1'])->assertRedirect('/bench');
            $this->get('/bench')->assertRedirect('/onboarding/update');
            $this->get('/onboarding/update')->assertSee($second);
            $this->post('/onboarding/update', ['revision' => $second, 'reviewed' => '1'])->assertRedirect('/bench');
            self::assertNull($updates->postUpdateRevision());
            $this->get('/onboarding/update')->assertNotFound();
            $this->get('/bench')->assertOk()->assertDontSee('Open access gives anyone');
        } finally {
            unlink($preferences);
            unlink($status);
        }
    }

    public function test_reset_invalidates_an_access_form_from_before_setup_started(): void
    {
        config(['development.appliance_mode' => true]);
        $this->get('/onboarding')->assertOk();
        $previousRevision = $this->revision();
        $this->step('access', ['access' => 'open']);
        $this->post('/onboarding/reset', ['revision' => $this->revision()])->assertRedirect('/onboarding');
        $this->post('/onboarding/access', ['revision' => $previousRevision, 'access' => 'open'])->assertConflict();
        $this->step('access', ['access' => 'open']);
    }

    public function test_settings_reject_a_profile_form_after_the_selected_site_changes(): void
    {
        config(['development.appliance_mode' => true]);
        $this->get('/onboarding');
        DB::table('appliance_control')->where('id', 1)->update(['setup_completed_at' => now()]);
        $this->post('/settings/site', ['settings_revision' => '0', 'site_name' => 'First site', 'timezone' => 'UTC'])
            ->assertRedirect('/settings/site');
        $first = DB::table('appliance_control')->value('bench_site_id');
        $this->get('/settings/profile')->assertOk()->assertSee('name="expected_site" value="'.$first.'"', false);
        $this->post('/settings/site', ['settings_revision' => '1', 'expected_site' => $first, 'site_name' => 'Second site', 'timezone' => 'UTC'])
            ->assertRedirect('/settings/site');
        $this->post('/settings/profile', ['settings_revision' => '1', 'expected_site' => $first, 'profile_version' => 'preset:MegaMiner', 'target_firmware' => 'stock'])
            ->assertConflict();
        self::assertNull(DB::table('appliance_control')->value('target_firmware'));
        self::assertSame(0, DB::table('sites')->whereNotNull('profile_version_id')->count());

        $this->from('/settings/slots')->post('/settings/slots', [
            'settings_revision' => '', 'expected_site' => $first, 'slot_names' => 'First-site slot',
        ])->assertRedirect('/settings/slots')->assertSessionHasErrors('settings_revision');
        $this->get('/settings/slots')->assertConflict();
        $this->get('/settings/slots')->assertOk()->assertDontSee('First-site slot');
    }

    public function test_profile_and_firmware_writers_invalidate_open_settings_forms(): void
    {
        config(['development.appliance_mode' => true]);
        $this->get('/onboarding');
        $setup = app(OperatorSetup::class);
        $setup->control()->update(['setup_completed_at' => now()]);
        $this->post('/settings/site', ['settings_revision' => '0', 'site_name' => 'Garage', 'timezone' => 'UTC'])
            ->assertRedirect('/settings/site');
        $site = $setup->control()->value('bench_site_id');
        $form = ['settings_revision' => '1', 'expected_site' => $site, 'target_firmware' => 'stock'];
        $profiles = app(Profiles::class);
        $profiles->installDefaults(auth()->user());
        $version = DB::table('profile_versions')->orderBy('id')->value('id');
        $profiles->select(auth()->user(), strtolower($site), $version);
        $this->post('/settings/profile', $form)->assertConflict();

        $form['settings_revision'] = (string) $setup->control()->value('settings_revision');
        $this->from('/administration')->post('/administration/target-firmware', ['target_firmware' => 'luxos'])->assertRedirect('/administration');
        $this->post('/settings/profile', $form)->assertConflict();
        self::assertSame($version, DB::table('sites')->where('id', $site)->value('profile_version_id'));
        self::assertSame('luxos', $setup->control()->value('target_firmware'));
    }

    public function test_appliance_bench_credentials_write_only_ui_and_scope_sync(): void
    {
        $benchConfigFile = tempnam(sys_get_temp_dir(), 'tb-bench-cfg-');
        self::assertNotFalse($benchConfigFile);
        try {
            file_put_contents($benchConfigFile, "{}\n");
            config(['development.appliance_mode' => true, 'appliance.bench_config' => $benchConfigFile]);

            $operator = User::query()->create(['name' => 'Operator', 'email' => 'operator@example.invalid', 'password' => 'offline-test-password', 'administrator' => false]);
            $this->actingAs($operator)->post('/settings/network/bench-credentials', [
                'bench_network' => '192.0.2.0/28',
                'denied_networks' => '127.0.0.0/8',
            ])->assertForbidden();
            $this->post('/logout');

            $admin = User::query()->create(['name' => 'Admin', 'email' => 'admin@example.invalid', 'password' => 'offline-test-password', 'administrator' => true]);
            $this->actingAs($admin)->post('/settings/network/bench-credentials', [
                'bench_network' => '192.0.2.0/28',
                'denied_networks' => '127.0.0.0/8',
            ])->assertConflict();
            DB::table('appliance_control')->where('id', 1)->update(['setup_completed_at' => now()]);
            $this->actingAs($admin)->get('/settings/network')->assertOk()->assertSee('Live bench credentials and admission');

            $revision = (string) DB::table('appliance_control')->where('id', 1)->value('settings_revision');
            $this->actingAs($admin)->post('/settings/network', [
                'settings_revision' => $revision,
                'miner_scope' => '192.0.2.21',
                'network_reviewed' => '1',
            ])->assertRedirect('/settings/network');
            $stored = json_decode((string) file_get_contents($benchConfigFile), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('192.0.2.21/32', $stored['bench_network']);
            self::assertSame(ApplianceBenchConfig::DEFAULT_DENIED_NETWORKS, $stored['denied_networks']);

            $revision = (string) DB::table('appliance_control')->where('id', 1)->value('settings_revision');
            $this->actingAs($admin)->post('/settings/network', [
                'settings_revision' => $revision,
                'miner_scope' => '192.0.2.10-192.0.2.20',
                'network_reviewed' => '1',
            ])->assertRedirect('/settings/network');
            $stored = json_decode((string) file_get_contents($benchConfigFile), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('192.0.2.10/31, 192.0.2.12/30, 192.0.2.16/30, 192.0.2.20/32', $stored['bench_network']);

            $revision = (string) DB::table('appliance_control')->where('id', 1)->value('settings_revision');
            $this->actingAs($admin)->post('/settings/network', [
                'settings_revision' => $revision,
                'miner_scope' => '0.0.0.0/0',
                'network_reviewed' => '1',
            ])->assertRedirect('/settings/network')->assertSessionHasErrors('miner_scope');
            $unchanged = json_decode((string) file_get_contents($benchConfigFile), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('192.0.2.10/31, 192.0.2.12/30, 192.0.2.16/30, 192.0.2.20/32', $unchanged['bench_network']);

            $revision = (string) DB::table('appliance_control')->where('id', 1)->value('settings_revision');
            $this->actingAs($admin)->post('/settings/network', [
                'settings_revision' => $revision,
                'miner_scope' => '',
            ])->assertRedirect('/settings/network');
            $rawClearedScope = (string) file_get_contents($benchConfigFile);
            self::assertStringStartsWith('{', trim($rawClearedScope));
            $stored = json_decode($rawClearedScope, true, flags: JSON_THROW_ON_ERROR);
            self::assertArrayNotHasKey('bench_network', $stored);

            file_put_contents($benchConfigFile, "{}\n");
            $revision = (string) DB::table('appliance_control')->where('id', 1)->value('settings_revision');
            $this->actingAs($admin)->post('/settings/network', [
                'settings_revision' => $revision,
                'miner_scope' => '',
            ])->assertRedirect('/settings/network');
            self::assertSame('{}', trim((string) file_get_contents($benchConfigFile)));

            $this->actingAs($admin)->post('/settings/network/bench-credentials', [
                'bench_network' => '192.0.2.16/28',
                'denied_networks' => '127.0.0.0/8, 169.254.0.0/16, 172.30.88.0/24',
                'vnish_password' => ' synthetic-vnish-unlock-secret ',
                'pool_secret_ref' => 'pool:primary',
                'pool_secret_value' => ' synthetic-pool-worker-secret ',
            ])->assertRedirect('/settings/network');

            $stored = json_decode((string) file_get_contents($benchConfigFile), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(' synthetic-vnish-unlock-secret ', $stored['password']);
            self::assertSame(' synthetic-pool-worker-secret ', $stored['pool_secrets']['pool:primary']);

            $page = $this->actingAs($admin)->get('/settings/network')->assertOk();
            $page->assertSee('Configured (write-only)')
                ->assertSee('pool:primary')
                ->assertDontSee('synthetic-vnish-unlock-secret')
                ->assertDontSee('synthetic-pool-worker-secret');

            $runId = (string) Str::ulid();
            DB::table('observation_runs')->insert([
                'id' => $runId,
                'user_id' => $admin->getKey(),
                'mode' => 'live',
                'address' => '192.0.2.21',
                'duration_seconds' => 1800,
                'state' => 'active',
                'started_at' => now(),
            ]);
            foreach (['active', 'safety_attention'] as $runState) {
                DB::table('observation_runs')->where('id', $runId)->update(['state' => $runState]);
                $this->actingAs($admin)->post('/settings/network/bench-credentials', [
                    'bench_network' => '192.0.2.16/28',
                    'denied_networks' => '127.0.0.0/8',
                    'clear_vnish_password' => '1',
                ])->assertConflict();
                $revision = (string) DB::table('appliance_control')->where('id', 1)->value('settings_revision');
                $this->actingAs($admin)->post('/settings/network', [
                    'settings_revision' => $revision,
                    'miner_scope' => '',
                ])->assertConflict();
            }
            DB::table('observation_runs')->where('id', $runId)->update(['state' => 'complete', 'ended_at' => now()]);

            $this->actingAs($admin)->post('/settings/network/bench-credentials', [
                'bench_network' => '192.0.2.16/28',
                'denied_networks' => 'not-a-cidr',
                'vnish_password' => 'do-not-flash-vnish',
                'pool_secret_ref' => 'pool:secondary',
                'pool_secret_value' => 'do-not-flash-pool',
            ])->assertRedirect('/settings/network')->assertSessionHasErrors('denied_networks');
            self::assertNull(session()->getOldInput('vnish_password'));
            self::assertNull(session()->getOldInput('pool_secret_value'));
            $this->actingAs($admin)->get('/settings/network')->assertOk()
                ->assertDontSee('do-not-flash-vnish')
                ->assertDontSee('do-not-flash-pool');

            $this->actingAs($admin)->post('/settings/network/bench-credentials', [
                'bench_network' => '192.0.2.16/28',
                'denied_networks' => '127.0.0.0/8',
                'clear_vnish_password' => '1',
                'remove_pool_secret_ref' => 'pool:primary',
            ])->assertRedirect('/settings/network');
            $cleared = json_decode((string) file_get_contents($benchConfigFile), true, flags: JSON_THROW_ON_ERROR);
            self::assertArrayNotHasKey('password', $cleared);
            self::assertArrayNotHasKey('pool_secrets', $cleared);
        } finally {
            @unlink($benchConfigFile);
        }
    }

    /** @param array<string, string> $input */
    private function step(string $step, array $input, string $next = '/onboarding'): void
    {
        $this->from('/onboarding')->post('/onboarding/'.$step, $input + ['revision' => $this->revision()])
            ->assertSessionHasNoErrors()->assertRedirect($next);
    }

    private function revision(): string
    {
        $setup = app(OperatorSetup::class);

        return $setup->draft($setup->control()->first())['revision'];
    }
}
