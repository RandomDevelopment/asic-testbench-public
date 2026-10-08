<?php

namespace Tests\Database;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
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
        app(\App\Application\Accounts::class)->bootstrap('admin@example.invalid', 'Synthetic administrator', 'synthetic-long-password-42');
        $this->assertSame(1, DB::table('users')->count());
        $this->post('/login', ['email' => 'admin@example.invalid', 'password' => 'synthetic-long-password-42'])->assertRedirect('/bench');
        $this->get('/bench')->assertOk();
        $this->get('/administration')->assertOk();
        $this->post('/logout')->assertRedirect('/login');
        $this->get('/bench')->assertRedirect('/login');
        $this->expectException(\RuntimeException::class);
        app(\App\Application\Accounts::class)->bootstrap('second@example.invalid', 'Second', 'synthetic-long-password-42');
    }
}
