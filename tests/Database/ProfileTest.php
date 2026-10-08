<?php

namespace Tests\Database;

use App\Application\Profiles;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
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
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        Profiles::validate(['pool_password' => 'synthetic', 'worker_template' => '$(unsafe)']);
    }
}
