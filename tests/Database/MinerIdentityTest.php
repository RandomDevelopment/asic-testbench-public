<?php

namespace Tests\Database;

use App\Application\Discovery;
use App\Application\MinerIdentity;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class MinerIdentityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate:fresh', ['--force' => true]);
        Queue::fake();
    }

    public function test_matching_repeated_observations_keeps_one_miner_and_separate_evidence(): void
    {
        $actor = User::create(['name' => 'Synthetic', 'email' => 'identity@example.invalid', 'password' => 'synthetic-password-42']);
        $discovery = app(Discovery::class);
        $run = $discovery->start($actor, '192.0.2.0/30', 30000);
        for ($index = 0; $index < 4; $index++) {
            $discovery->advance($run);
        }
        $service = app(MinerIdentity::class);
        $candidates = DB::table('discovery_candidates')->orderBy('address')->get();
        $a = $service->match($actor, $candidates[0]->id);
        $b = $service->match($actor, $candidates[1]->id);
        $this->assertSame('new', $a['outcome']);
        $this->assertSame('matched', $b['outcome']);
        $this->assertSame($a['miner_id'], $b['miner_id']);
        $this->assertSame($b, $service->match($actor, $candidates[1]->id));
        $this->assertSame(1, DB::table('miners')->count());
        $this->assertSame(1, DB::table('chassis')->count());
        $this->assertSame(1, DB::table('controllers')->count());
        $this->assertSame(2, DB::table('identity_decisions')->count());
    }
}
