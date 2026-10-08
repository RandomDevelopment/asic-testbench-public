<?php

namespace Tests\Database;

use App\Application\Accounts;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate:fresh', ['--force' => true]);
        config(['session.driver' => 'database']);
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

    public function test_login_throttling_and_expired_database_session(): void
    {
        for ($attempt = 0; $attempt < 6; $attempt++) {
            $response = $this->post('/login', ['email' => 'absent@example.invalid', 'password' => 'wrong']);
        }
        $response->assertSessionHasErrors(['email' => 'Too many attempts. Try again later.']);
        $handler = app('session')->driver('database')->getHandler();
        $handler->write('expired-probe', 'synthetic-session');
        DB::table('sessions')->where('id', 'expired-probe')->update(['last_activity' => time() - 7260]);
        $this->assertSame('', $handler->read('expired-probe'));
    }

    public function test_bootstrap_and_recovery_audit_and_revoke_sessions(): void
    {
        $user = app(Accounts::class)->bootstrap('recovery@example.invalid', 'Synthetic administrator', 'synthetic-long-password-42');
        DB::table('sessions')->insert(['id' => 'synthetic', 'user_id' => $user->id, 'payload' => '', 'last_activity' => time()]);
        $this->artisan('app:recover-account', ['email' => 'recovery@example.invalid'])
            ->expectsQuestion('New password, at least 16 characters', 'synthetic-recovered-password-42')
            ->expectsQuestion('Confirm password', 'synthetic-recovered-password-42')
            ->assertSuccessful();
        $this->assertSame(0, DB::table('sessions')->where('user_id', $user->id)->count());
        $this->assertSame(2, DB::table('account_events')->where('user_id', $user->id)->count());
        $this->assertTrue(Hash::check('synthetic-recovered-password-42', $user->fresh()->password));
    }
}
