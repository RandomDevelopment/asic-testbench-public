<?php

namespace Tests\Database;

use App\Application\Discovery;
use App\Jobs\DiscoverAddress;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class DiscoveryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate:fresh', ['--force' => true]);
        Queue::fake();
    }

    public function test_discovery_persists_scope_progress_candidates_and_safe_evidence(): void
    {
        $actor = User::create(['name' => 'Synthetic', 'email' => 'discovery@example.invalid', 'password' => 'synthetic-password-42']);
        $discovery = app(Discovery::class);
        $id = $discovery->start($actor, '192.0.2.0/30', 10000);
        Queue::assertPushed(DiscoverAddress::class);
        $this->assertSame('pending', DB::table('discovery_runs')->where('id', $id)->value('state'));
        for ($index = 0; $index < 4; $index++) {
            $discovery->advance($id);
        }
        $run = DB::table('discovery_runs')->where('id', $id)->first();
        $this->assertSame('completed', $run->state);
        $this->assertSame(4, $run->processed);
        $this->assertSame($actor->getKey(), $run->requested_by);
        $this->assertSame(2, DB::table('discovery_candidates')->where('run_id', $id)->count());
        $candidate = DB::table('discovery_candidates')->where('run_id', $id)->first();
        $this->assertSame('synthetic-mac-000', json_decode($candidate->observation, true)['mac_address']);
        $this->assertSame('synthetic', json_decode($candidate->artifact, true)['source_class']);
        $discovery->advance($id);
        $this->assertSame(2, DB::table('discovery_candidates')->where('run_id', $id)->count());
        $this->assertSame(0, DB::table('miners')->count());
    }
}
