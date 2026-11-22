<?php

namespace Tests\Database;

use App\Application\Accounts;
use App\Models\User;
use Illuminate\Auth\Events\Validated;
use Illuminate\Cache\DatabaseLock;
use Illuminate\Database\QueryException;
use Illuminate\Session\DatabaseSessionHandler;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate:fresh', ['--force' => true]);
        config(['session.driver' => 'database']);
    }

    public function test_account_migrations_resume_without_replacing_users(): void
    {
        $user = User::create(['name' => 'Synthetic', 'email' => 'migration@example.invalid', 'password' => 'synthetic-long-password-42']);
        Schema::drop('account_events');
        $accounts = require database_path('migrations/2026_10_08_000003_create_accounts.php');
        $accounts->up();
        $actor = require database_path('migrations/2026_10_08_000005_add_account_event_actor.php');
        $actor->up();
        $actor->up();
        $this->assertSame($user->email, User::findOrFail($user->getKey())->email);
        $this->assertTrue(Schema::hasColumn('account_events', 'actor_user_id'));
    }

    public function test_actor_constraint_is_restored_after_column_only_migration(): void
    {
        Schema::table('account_events', function ($table) {
            $table->dropForeign(['actor_user_id']);
        });
        $migration = require database_path('migrations/2026_10_08_000005_add_account_event_actor.php');
        $migration->up();
        $this->assertTrue(in_array(['actor_user_id'], array_column(Schema::getForeignKeys('account_events'), 'columns'), true));
    }

    public function test_account_target_constraint_is_restored_after_partial_migration(): void
    {
        Schema::table('account_events', function ($table) {
            $table->dropForeign(['user_id']);
        });
        $migration = require database_path('migrations/2026_10_08_000003_create_accounts.php');
        $migration->up();
        $this->assertTrue(in_array(['user_id'], array_column(Schema::getForeignKeys('account_events'), 'columns'), true));
    }

    public function test_bootstrap_records_console_caller_without_claiming_self_creation(): void
    {
        $user = app(Accounts::class)->bootstrap('console-bootstrap@example.invalid', 'Admin', 'synthetic-long-password-42');
        $event = DB::table('account_events')->sole();
        $this->assertSame('administrator-bootstrap', $event->action);
        $this->assertSame($user->id, $event->user_id);
        $this->assertNull($event->actor_user_id);
    }

    public function test_guests_cannot_access_bench_and_default_credentials_do_not_exist(): void
    {
        $this->get('/bench')->assertRedirect('/login');
        $this->assertSame(0, DB::table('users')->count());
        $this->post('/login', ['email' => 'nobody@example.invalid', 'password' => 'wrong'])->assertSessionHasErrors('email');
    }

    public function test_admin_bootstrap_is_single_use_and_login_logout_are_protected(): void
    {
        app(Accounts::class)->bootstrap('admin@example.invalid', 'Synthetic administrator', 'synthetic-long-password-42');
        $this->assertSame(1, DB::table('users')->count());
        $this->post('/login', ['email' => 'admin@example.invalid', 'password' => 'synthetic-long-password-42'])->assertRedirect('/bench');
        $this->get('/bench')->assertOk();
        $this->get('/administration')->assertOk();
        $this->post('/logout')->assertRedirect('/login');
        $this->get('/bench')->assertRedirect('/login');
        $this->expectException(\RuntimeException::class);
        app(Accounts::class)->bootstrap('second@example.invalid', 'Second', 'synthetic-long-password-42');
    }

    public function test_operator_permissions_and_safety_denial(): void
    {
        $user = User::create(['name' => 'Synthetic operator', 'email' => 'operator@example.invalid', 'password' => 'synthetic-long-password-42']);
        $this->actingAs($user)->get('/administration')->assertForbidden();
        $this->assertTrue(Gate::forUser($user)->allows('operator-facts'));
        $this->assertTrue(Gate::forUser($user)->allows('workflow-approval'));
        $this->assertTrue(Gate::forUser($user)->allows('report-correction'));
        $this->assertFalse(Gate::forUser($user)->allows('safety-mutation'));
        $this->assertNotSame('synthetic-long-password-42', $user->password);
        $this->assertArrayNotHasKey('password', $user->toArray());
    }

    public function test_unknown_login_performs_password_hash_work(): void
    {
        $hashes = 0;
        Hash::partialMock()->shouldReceive('make')->with('wrong-password')->andReturnUsing(function () use (&$hashes) {
            $hashes++;

            return 'synthetic-discarded-digest';
        });
        $this->post('/login', ['email' => 'unknown@example.invalid', 'password' => 'wrong-password'])->assertSessionHasErrors('email');
        $this->assertSame(1, $hashes);
    }

    public function test_throttled_account_performs_configured_hash_work(): void
    {
        $user = app(Accounts::class)->bootstrap('hash-throttle@example.invalid', 'Admin', 'synthetic-long-password-42');
        $key = 'login:'.hash('sha256', $user->getKey().'|127.0.0.1');
        for ($index = 0; $index < 5; $index++) {
            RateLimiter::hit($key, 60);
        }
        Hash::partialMock()->shouldReceive('make')->once()->with('wrong-password')->andReturn('synthetic-discarded-digest');
        $this->post('/login', ['email' => $user->email, 'password' => 'wrong-password'])
            ->assertSessionHasErrors(['email' => 'The supplied credentials could not be verified.']);
        $this->assertGuest();
    }

    public function test_null_byte_passwords_fail_validation_for_known_and_unknown_accounts(): void
    {
        $user = app(Accounts::class)->bootstrap('nul@example.invalid', 'Admin', 'synthetic-long-password-42');
        foreach ([$user->email, 'unknown-nul@example.invalid'] as $email) {
            $this->post('/login', ['email' => $email, 'password' => "invalid\0password"])
                ->assertSessionHasErrors('password');
        }
    }

    public function test_source_limit_bounds_hash_work_across_distinct_accounts(): void
    {
        $hashes = 0;
        Hash::partialMock()->shouldReceive('make')->with('wrong-password')->andReturnUsing(function () use (&$hashes) {
            $hashes++;

            return 'synthetic-discarded-digest';
        });
        for ($attempt = 0; $attempt < 31; $attempt++) {
            $this->post('/login', ['email' => 'absent'.$attempt.'@example.invalid', 'password' => 'wrong-password'])->assertSessionHasErrors('email');
        }
        $this->assertSame(30, $hashes);
    }

    public function test_recovery_clears_remember_token(): void
    {
        $user = app(Accounts::class)->bootstrap('remember@example.invalid', 'Admin', 'synthetic-long-password-42');
        $user->setRememberToken('synthetic-recaller');
        $user->save();
        $this->artisan('app:recover-account', ['email' => $user->email, '--actor' => $user->email])
            ->expectsQuestion('New password, at least 16 characters', 'synthetic-recovered-password-42')
            ->expectsQuestion('Confirm password', 'synthetic-recovered-password-42')->assertSuccessful();
        $this->assertNull(DB::table('users')->where('id', $user->id)->value('remember_token'));
    }

    public function test_per_account_attempts_are_reserved_before_hash_work(): void
    {
        $reserved = null;
        $key = 'login:'.hash('sha256', 'reservation@example.invalid|127.0.0.1');
        Hash::partialMock()->shouldReceive('make')->with('wrong-password')->andReturnUsing(function () use (&$reserved, $key) {
            $reserved = RateLimiter::attempts($key);

            return 'synthetic-discarded-digest';
        });
        $this->post('/login', ['email' => 'reservation@example.invalid', 'password' => 'wrong-password'])->assertSessionHasErrors('email');
        $this->assertSame(1, $reserved);
    }

    public function test_account_limit_bounds_credential_verification_for_parallel_admissions(): void
    {
        $user = app(Accounts::class)->bootstrap('burst@example.invalid', 'Admin', 'synthetic-long-password-42');
        $key = 'login:'.hash('sha256', $user->getKey().'|127.0.0.1');
        $hashes = 0;
        Hash::partialMock()->shouldReceive('check')->with('wrong-password', $user->password)->andReturnUsing(function () use ($key, &$hashes) {
            $hashes++;
            // Model five contenders already admitted while this password check is running.
            for ($index = 0; $index < 5; $index++) {
                RateLimiter::hit($key, 60);
            }

            return false;
        });
        Hash::partialMock()->shouldReceive('make')->once()->with('wrong-password')->andReturn('synthetic-discarded-digest');
        $this->post('/login', ['email' => 'burst@example.invalid', 'password' => 'wrong-password'])->assertSessionHasErrors('email');
        $this->post('/login', ['email' => 'burst@example.invalid', 'password' => 'wrong-password'])->assertSessionHasErrors('email');
        $this->assertSame(1, $hashes);
        $this->assertGreaterThanOrEqual(6, RateLimiter::attempts($key));
    }

    public function test_login_throttling_and_expired_database_session(): void
    {
        for ($attempt = 0; $attempt < 6; $attempt++) {
            $response = $this->post('/login', ['email' => 'absent@example.invalid', 'password' => 'wrong']);
        }
        $response->assertSessionHasErrors(['email' => 'The supplied credentials could not be verified.']);
        $handler = app('session')->driver('database')->getHandler();
        $handler->write('expired-probe', 'synthetic-session');
        DB::table('sessions')->where('id', 'expired-probe')->update(['last_activity' => time() - 7260]);
        $this->assertSame('', $handler->read('expired-probe'));
    }

    public function test_collation_equivalent_login_emails_share_the_limit(): void
    {
        app(Accounts::class)->bootstrap('admin@example.invalid', 'Admin', 'synthetic-long-password-42');
        foreach (['admin@example.invalid', 'ádmin@example.invalid', 'Admin@example.invalid', 'aDMIN@example.invalid', 'admiń@example.invalid'] as $email) {
            $this->post('/login', ['email' => $email, 'password' => 'wrong'])->assertSessionHasErrors('email');
        }
        $this->post('/login', ['email' => 'admin@example.invalid', 'password' => 'synthetic-long-password-42'])
            ->assertSessionHasErrors(['email' => 'The supplied credentials could not be verified.']);
    }

    public function test_bootstrap_prompts_for_name_before_password_when_option_is_omitted(): void
    {
        $this->artisan('app:bootstrap-admin', ['email' => 'prompt@example.invalid'])
            ->expectsQuestion('Administrator name', 'Synthetic administrator')
            ->expectsQuestion('New password, at least 16 characters', 'synthetic-long-password-42')
            ->expectsQuestion('Confirm password', 'synthetic-long-password-42')
            ->assertSuccessful();
        $this->assertSame('Synthetic administrator', User::query()->sole()->name);
    }

    public function test_throttled_login_does_not_reveal_account_existence(): void
    {
        app(Accounts::class)->bootstrap('admin@example.invalid', 'Admin', 'synthetic-long-password-42');
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->post('/login', ['email' => 'ádmin@example.invalid', 'password' => 'wrong']);
        }
        Sleep::fake();
        try {
            $this->post('/login', ['email' => 'admin@example.invalid', 'password' => 'wrong'])
                ->assertSessionHasErrors(['email' => 'The supplied credentials could not be verified.']);
            Sleep::assertSleptTimes(1);
            $this->post('/login', ['email' => 'absent@example.invalid', 'password' => 'wrong'])
                ->assertSessionHasErrors(['email' => 'The supplied credentials could not be verified.']);
            Sleep::assertSleptTimes(2);
        } finally {
            Sleep::fake(false);
        }
    }

    public function test_delayed_database_session_write_does_not_resurrect_logout(): void
    {
        app(Accounts::class)->bootstrap('logout-race@example.invalid', 'Admin', 'synthetic-long-password-42');
        $this->post('/login', ['email' => 'logout-race@example.invalid', 'password' => 'synthetic-long-password-42'])->assertRedirect('/bench');
        $id = session()->getId();
        $delayed = new DatabaseSessionHandler(DB::connection(), 'sessions', 120, $this->app);
        $payload = $delayed->read($id);
        $this->assertNotEmpty($payload);
        $this->withCookie(config('session.cookie'), $id)->post('/logout')->assertRedirect('/login');
        $this->assertFalse(DB::table('sessions')->where('id', $id)->exists(), 'Logout must first delete the loaded session.');
        $delayed->write($id, $payload);
        $this->assertFalse(DB::table('sessions')->where('id', $id)->exists());
        $this->assertGuest();
    }

    public function test_bootstrap_owns_the_database_lock_until_its_transaction_commits(): void
    {
        config(['database.connections.bootstrap_probe' => config('database.connections.'.config('database.default'))]);
        $connection = DB::connection('bootstrap_probe');
        $connection->statement('SET SESSION innodb_lock_wait_timeout = 1');
        User::creating(function () use ($connection) {
            Carbon::setTestNow(now()->addHour());
            $competitor = new DatabaseLock($connection, 'cache_locks', 'administrator-bootstrap', 30);
            $acquired = false;
            try {
                $acquired = $competitor->get();
                $this->fail('An expired lease allowed another bootstrap to enter the transaction.');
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
            app(Accounts::class)->bootstrap('serialized@example.invalid', 'Admin', 'synthetic-long-password-42');
            $this->assertSame(1, User::query()->count());
        } finally {
            User::flushEventListeners();
            DB::purge('bootstrap_probe');
        }
    }

    public function test_login_binds_session_to_the_hash_that_authenticated_it(): void
    {
        $user = app(Accounts::class)->bootstrap('bound@example.invalid', 'Admin', 'synthetic-long-password-42');
        $this->post('/login', ['email' => $user->email, 'password' => 'synthetic-long-password-42'])
            ->assertRedirect('/bench')->assertSessionHas('password_hash_web', Auth::guard('web')->hashPasswordForCookie($user->password));
    }

    public function test_login_rehash_holds_the_account_row_against_concurrent_recovery(): void
    {
        $user = app(Accounts::class)->bootstrap('rehash-race@example.invalid', 'Admin', 'synthetic-long-password-42');
        Hash::driver()->setRounds(5);
        config(['database.connections.recovery_probe' => config('database.connections.'.config('database.default'))]);
        $connection = DB::connection('recovery_probe');
        $connection->statement('SET SESSION innodb_lock_wait_timeout = 1');
        Event::listen(Validated::class, function () use ($user, $connection) {
            try {
                $connection->table('users')->where('id', $user->id)->update(['password' => Hash::make('synthetic-recovered-password-42')]);
                $this->fail('Recovery must wait for the validated login and rehash to finish.');
            } catch (QueryException $exception) {
                $this->assertSame(1205, $exception->errorInfo[1]);
            }
        });
        try {
            $this->post('/login', ['email' => $user->email, 'password' => 'synthetic-long-password-42'])->assertRedirect('/bench');
            $this->assertFalse(Hash::needsRehash($user->fresh()->password));
            $this->artisan('app:recover-account', ['email' => $user->email, '--actor' => $user->email])
                ->expectsQuestion('New password, at least 16 characters', 'synthetic-recovered-password-42')
                ->expectsQuestion('Confirm password', 'synthetic-recovered-password-42')->assertSuccessful();
            $this->assertTrue(Hash::check('synthetic-recovered-password-42', $user->fresh()->password));
            $this->assertFalse(Hash::check('synthetic-long-password-42', $user->fresh()->password));
            Auth::forgetGuards();
            $this->get('/bench')->assertRedirect('/login');
        } finally {
            Event::forget(Validated::class);
            DB::purge('recovery_probe');
        }
    }

    public function test_delayed_authenticated_session_with_revoked_hash_is_rejected(): void
    {
        $user = app(Accounts::class)->bootstrap('race@example.invalid', 'Synthetic administrator', 'synthetic-long-password-42');
        $oldHash = $user->password;
        $user->update(['password' => 'synthetic-recovered-password-42']);
        $this->actingAs($user->fresh())->withSession(['password_hash_web' => $oldHash])
            ->get('/bench')->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_password_limit_checks_bytes_and_preserves_existing_account(): void
    {
        $user = app(Accounts::class)->bootstrap('limit@example.invalid', 'Synthetic administrator', 'synthetic-long-password-42');
        $this->post('/login', ['email' => $user->email, 'password' => str_repeat('é', 37)])
            ->assertSessionHasErrors('password');
        $this->expectException(ValidationException::class);
        Accounts::validatePasswordLength(str_repeat('é', 37));
    }

    public function test_recovery_requires_an_explicit_administrator_actor(): void
    {
        $this->artisan('app:recover-account', ['email' => app(Accounts::class)->bootstrap('actor@example.invalid', 'Admin', 'synthetic-long-password-42')->email])
            ->expectsOutput('An administrator actor is required.')->assertFailed();
    }

    public function test_recovery_explains_password_confirmation_mismatch(): void
    {
        $user = app(Accounts::class)->bootstrap('confirmation@example.invalid', 'Admin', 'synthetic-long-password-42');
        $originalHash = $user->password;
        DB::table('sessions')->insert(['id' => 'synthetic', 'user_id' => $user->id, 'payload' => '', 'last_activity' => time()]);

        $this->artisan('app:recover-account', ['email' => $user->email, '--actor' => $user->email])
            ->expectsQuestion('New password, at least 16 characters', 'synthetic-recovered-password-42')
            ->expectsQuestion('Confirm password', 'synthetic-mistyped-password-42')
            ->expectsOutput('Passwords do not match.')
            ->assertFailed();

        $this->assertSame($originalHash, $user->fresh()->password);
        $this->assertSame(1, DB::table('sessions')->where('user_id', $user->id)->count());
        $this->assertSame(0, DB::table('account_events')->where('action', 'console-account-recovery')->count());
    }

    public function test_recovery_records_the_operator_separately_from_the_target(): void
    {
        $admin = app(Accounts::class)->bootstrap('audit-admin@example.invalid', 'Admin', 'synthetic-long-password-42');
        $target = User::query()->create(['name' => 'Operator', 'email' => 'audit-target@example.invalid', 'password' => 'synthetic-long-password-42']);
        $this->artisan('app:recover-account', ['email' => $target->email, '--actor' => $admin->email])
            ->expectsQuestion('New password, at least 16 characters', 'synthetic-recovered-password-42')
            ->expectsQuestion('Confirm password', 'synthetic-recovered-password-42')->assertSuccessful();
        $event = DB::table('account_events')->where('action', 'console-account-recovery')->first();
        $this->assertSame($target->getKey(), $event->user_id);
        $this->assertSame($admin->getKey(), $event->actor_user_id);
    }

    public function test_console_passwords_are_always_treated_as_plaintext(): void
    {
        $password = Hash::make('short');
        $user = app(Accounts::class)->bootstrap('hash-shaped@example.invalid', 'Admin', $password);
        $this->assertTrue(Hash::check($password, $user->password));
        $this->assertFalse(Hash::check('short', $user->password));
        $this->artisan('app:recover-account', ['email' => $user->email, '--actor' => $user->email])
            ->expectsQuestion('New password, at least 16 characters', $password)
            ->expectsQuestion('Confirm password', $password)->assertSuccessful();
        $this->assertTrue(Hash::check($password, $user->fresh()->password));
        $this->assertFalse(Hash::check('short', $user->fresh()->password));
    }

    public function test_bootstrap_and_recovery_audit_and_revoke_sessions(): void
    {
        $user = app(Accounts::class)->bootstrap('recovery@example.invalid', 'Synthetic administrator', 'synthetic-long-password-42');
        DB::table('sessions')->insert(['id' => 'synthetic', 'user_id' => $user->id, 'payload' => '', 'last_activity' => time()]);
        $this->artisan('app:recover-account', ['email' => 'recovery@example.invalid', '--actor' => 'recovery@example.invalid'])
            ->expectsQuestion('New password, at least 16 characters', 'synthetic-recovered-password-42')
            ->expectsQuestion('Confirm password', 'synthetic-recovered-password-42')
            ->assertSuccessful();
        $this->assertSame(0, DB::table('sessions')->where('user_id', $user->id)->count());
        $this->assertSame(2, DB::table('account_events')->where('user_id', $user->id)->count());
        $this->assertSame(1, DB::table('account_events')->where('actor_user_id', $user->id)->count());
        $this->assertTrue(Hash::check('synthetic-recovered-password-42', $user->fresh()->password));
    }
}
