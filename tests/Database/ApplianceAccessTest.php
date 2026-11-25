<?php

namespace Tests\Database;

use App\Application\Accounts;
use App\Application\Observations;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Tests\Support\ReusesDatabaseSchema;
use Tests\TestCase;

class ApplianceAccessTest extends TestCase
{
    use ReusesDatabaseSchema;

    public function test_fresh_appliance_opens_the_application_without_setup_or_credentials(): void
    {
        config(['development.appliance_mode' => true]);
        $this->get('/observe')->assertOk()->assertSee('Appliance access is open')->assertSee('First-run setup');
        $this->from('/observe')->post('/setup/target-firmware', ['target_firmware' => 'stock'])->assertRedirect('/observe');
        $this->get('/observe')->assertDontSee('First-run setup')->assertSee('Use saved preference (Stock Bitmain)');
        $this->post('/setup/target-firmware', ['target_firmware' => 'braiins'])->assertConflict();
        self::assertSame('stock', DB::table('appliance_control')->value('target_firmware'));
        $user = User::query()->sole();
        $this->assertAuthenticatedAs($user);
        self::assertTrue($user->administrator);
        self::assertTrue($user->appliance_local);
        self::assertSame('appliance-local-bootstrap', DB::table('account_events')->sole()->action);
        $this->get('/setup')->assertRedirect('/observe');
        $this->get('/login')->assertRedirect('/observe');
        $this->get('/administration')->assertOk()->assertSee('Enable password protection');
    }

    public function test_a_new_session_reuses_the_persisted_actor_and_saved_results(): void
    {
        config(['development.appliance_mode' => true]);
        $this->get('/observe')->assertOk();
        $user = User::query()->sole();
        $run = app(Observations::class)->start($user, 'replay', '', 1, true);
        app(Observations::class)->stop($user, $run);
        $report = DB::table('observation_runs')->where('id', $run)->value('report');
        Auth::logout();
        session()->invalidate();
        Auth::forgetGuards();
        $this->get('/observe')->assertOk();
        $this->assertAuthenticatedAs($user);
        self::assertSame(1, User::query()->count());
        self::assertSame($report, DB::table('observation_runs')->where('id', $run)->value('report'));
        self::assertSame(1, DB::table('account_events')->where('action', 'appliance-local-bootstrap')->count());
    }

    public function test_hosted_mode_and_existing_protected_accounts_never_auto_login(): void
    {
        $this->get('/observe')->assertRedirect('/login');
        self::assertSame(0, User::query()->count());
        $user = app(Accounts::class)->bootstrap('protected@example.invalid', 'Existing administrator', 'unique-protected-password-123');
        $original = $user->fresh()->getAttributes();
        config(['development.appliance_mode' => true]);
        $this->get('/observe')->assertRedirect('/login');
        self::assertSame($original, $user->fresh()->getAttributes());
        $this->post('/login', ['email' => $user->email, 'password' => 'unique-protected-password-123'])->assertRedirect('/observe');
        $this->get('/administration')->assertOk()->assertSee('Password protection is enabled')->assertDontSee('Enable password protection');
    }

    public function test_optional_protection_preserves_actor_history_and_revokes_open_sessions(): void
    {
        config(['development.appliance_mode' => true]);
        $this->get('/observe')->assertOk();
        $user = User::query()->sole();
        $run = app(Observations::class)->start($user, 'replay', '', 1, true);
        app(Observations::class)->stop($user, $run);
        $before = DB::table('observation_runs')->where('id', $run)->first();
        $oldHash = Auth::guard()->hashPasswordForCookie($user->password);
        $loginKey = Auth::guard()->getName();
        $this->post('/appliance/access', $this->credentials())->assertRedirect('/login');
        $this->assertGuest();
        self::assertFalse($user->fresh()->appliance_local);
        self::assertTrue(Hash::check($this->credentials()['password'], $user->fresh()->password));
        self::assertEquals($before, DB::table('observation_runs')->where('id', $run)->first());
        self::assertSame(1, User::query()->count());
        self::assertSame($user->id, DB::table('account_events')->where('action', 'appliance-protection-enabled')->sole()->actor_user_id);
        $this->withSession([$loginKey => $user->id, 'appliance_local_user' => $user->id, 'password_hash_web' => $oldHash]);
        Auth::forgetGuards();
        $this->get('/appliance/debug-logs')->assertRedirect('/login');
        $this->assertGuest();
        $this->post('/login', $this->credentials())->assertRedirect('/appliance/debug-logs');
        $this->get('/observe/'.$run.'/report')->assertOk();
        $this->post('/logout')->assertRedirect('/login');
        $this->get('/observe')->assertRedirect('/login');
    }

    public function test_debug_log_download_requires_an_administrator_when_access_is_protected(): void
    {
        $archive = tempnam(sys_get_temp_dir(), 'testbench-debug-');
        self::assertNotFalse($archive);
        try {
            file_put_contents($archive, 'redacted archive fixture');
            config(['appliance.debug_archive' => $archive, 'development.appliance_mode' => true]);
            $admin = app(Accounts::class)->bootstrap('protected@example.invalid', 'Administrator', 'unique-protected-password-123');
            $operator = User::query()->create(['name' => 'Operator', 'email' => 'operator@example.invalid', 'password' => Hash::make('unique-operator-password-123')]);

            $this->get('/appliance/debug-logs')->assertRedirect('/login');
            $this->post('/login', ['email' => $operator->email, 'password' => 'unique-operator-password-123'])->assertRedirect('/appliance/debug-logs');
            $this->get('/appliance/debug-logs')->assertForbidden();
            $this->post('/logout')->assertRedirect('/login');

            $this->post('/login', ['email' => $admin->email, 'password' => 'unique-protected-password-123'])->assertRedirect('/bench');
            $download = $this->get('/appliance/debug-logs');
            $download->assertOk()->assertDownload('testbench-debug-logs.tar.gz');
            $download->assertHeader('Cache-Control', 'no-store, private');
            file_put_contents($archive.'.new', 'refreshed archive fixture');
            rename($archive.'.new', $archive);
            self::assertSame('redacted archive fixture', $download->streamedContent());
            self::assertSame('refreshed archive fixture', $this->get('/appliance/debug-logs')->streamedContent());
            unlink($archive);
            $this->get('/appliance/debug-logs')->assertNotFound();
        } finally {
            foreach ([$archive, $archive.'.new'] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
    }

    public function test_protection_validation_does_not_accidentally_lock_the_appliance(): void
    {
        config(['development.appliance_mode' => true]);
        $this->get('/observe')->assertOk();
        $input = $this->credentials();
        $input['password_confirmation'] = 'different';
        $this->post('/appliance/access', $input)->assertSessionHasErrors('password');
        self::assertTrue(User::query()->sole()->appliance_local);
        $this->get('/observe')->assertOk();
    }

    public function test_open_access_does_not_authorize_hardware_or_live_telemetry(): void
    {
        config(['development.appliance_mode' => true, 'development.live_enabled' => true]);
        $this->get('/observe')->assertOk();
        $user = User::query()->sole();
        self::assertFalse(Gate::forUser($user)->allows('safety-mutation'));
        $this->expectException(ValidationException::class);
        app(Observations::class)->start($user, 'live', '192.0.2.21', 1, false);
    }

    public function test_disabling_appliance_mode_revokes_automatic_access(): void
    {
        config(['development.appliance_mode' => true]);
        $this->get('/observe')->assertOk();
        config(['development.appliance_mode' => false]);
        $this->get('/observe')->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_automatic_access_keeps_csrf_protection_on_account_changes(): void
    {
        config(['development.appliance_mode' => true]);
        $this->get('/observe')->assertOk();
        $this->app['env'] = 'production';
        try {
            $this->post('/appliance/access', $this->credentials())->assertStatus(419);
            self::assertTrue(User::query()->sole()->appliance_local);
        } finally {
            $this->app['env'] = 'testing';
        }
    }

    public function test_console_recovery_cannot_leave_automatic_access_enabled(): void
    {
        config(['development.appliance_mode' => true]);
        $this->get('/observe')->assertOk();
        $user = User::query()->sole();
        $this->artisan('app:recover-account', ['email' => $user->email, '--actor' => $user->email])
            ->expectsQuestion('New password, at least 16 characters', 'unique-recovered-password-123')
            ->expectsQuestion('Confirm password', 'unique-recovered-password-123')->assertSuccessful();
        $this->get('/observe')->assertRedirect('/login');
        self::assertFalse($user->fresh()->appliance_local);
    }

    /** @return array<string, string> */
    private function credentials(): array
    {
        return ['email' => 'chosen@example.invalid', 'password' => 'unique-chosen-password-123', 'password_confirmation' => 'unique-chosen-password-123'];
    }
}
