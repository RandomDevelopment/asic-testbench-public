<?php

namespace Tests\Database;

use App\Application\MinerHistory;
use App\Application\MinerIdentity;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\InventoryFixtures;
use Tests\TestCase;

class MinerHistoryTest extends TestCase
{
    use InventoryFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate:fresh', ['--force' => true]);
        Queue::fake();
    }

    public function test_ip_and_firmware_changes_preserve_traceable_history(): void
    {
        $actor = $this->operator();
        $identity = app(MinerIdentity::class);
        $a = $identity->match($actor, $this->observation($actor, ['firmware_family' => 'VNish', 'firmware_version' => 'v1', 'board_identifiers' => ['board-0']]));
        $identity->match($actor, $this->observation($actor, ['firmware_family' => 'VNish', 'firmware_version' => 'v2', 'board_identifiers' => ['board-0']], '192.0.2.9'));
        $history = app(MinerHistory::class)->timeline($a['miner_id']);
        $this->assertSame(2, count($history));
        $this->assertSame('192.0.2.1', $history[0]->ip_address);
        $this->assertSame('v1', $history[0]->firmware_version);
        $this->assertSame('192.0.2.9', $history[1]->ip_address);
        $this->assertSame('v2', $history[1]->firmware_version);
        $this->assertSame('inventory-test-1.0', $history[1]->parser_version);
        $this->assertSame('synthetic', $history[1]->source);
        $this->assertSame(2, DB::table('miner_observations')->count());
    }
}
