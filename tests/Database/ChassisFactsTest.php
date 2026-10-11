<?php

namespace Tests\Database;

use App\Application\ChassisFacts;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\InventoryFixtures;
use Tests\TestCase;

class ChassisFactsTest extends TestCase
{
    use InventoryFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate:fresh', ['--force' => true]);
        Queue::fake();
    }

    public function test_attributed_corrections_append_new_chassis_facts(): void
    {
        $actor = $this->operator();
        $miner = $this->identifiedMiner($actor);
        $chassis = DB::table('miner_identity_links')->where('miner_id', $miner['miner_id'])->value('chassis_id');
        $facts = app(ChassisFacts::class);
        $unknown = ['sticker_model' => null, 'sticker_hashrate_ths' => null, 'owner' => null, 'visual_condition' => null];
        $a = $facts->record($actor, $chassis, $unknown, 'Label unreadable on intake.', null);
        $b = $facts->record($actor, $chassis, array_replace($unknown, ['sticker_hashrate_ths' => 188, 'owner' => 'Synthetic owner']), 'Operator inspected the chassis label.', $a);
        $this->assertSame(2, DB::table('chassis_facts')->count());
        $this->assertSame($a, DB::table('chassis_facts')->where('id', $b)->value('supersedes_id'));
        $this->assertSame($actor->getKey(), DB::table('chassis_facts')->where('id', $b)->value('actor_id'));
        $this->assertNull(json_decode(DB::table('chassis_facts')->where('id', $a)->value('facts'), true)['sticker_hashrate_ths']);
        $this->assertSame(188, json_decode($facts->current($chassis)->facts, true)['sticker_hashrate_ths']);
    }
}
