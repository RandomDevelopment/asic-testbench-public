<?php

namespace Tests\Database;

use App\Application\WorkflowLeases;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\InventoryFixtures;
use Tests\TestCase;

class WorkflowLeaseTest extends TestCase
{
    use InventoryFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate:fresh', ['--force' => true]);
        Queue::fake();
    }

    public function test_both_leases_are_required_and_duplicate_dispatch_keeps_the_same_fences(): void
    {
        $actor = $this->operator();
        $miner = $this->identifiedMiner($actor)['miner_id'];
        $slot = $this->slot($miner);
        $service = app(WorkflowLeases::class);
        $workflow = (string) Str::ulid();
        $a = $service->acquire($actor, $miner, $slot, '020000000001', $workflow, 30);
        $b = $service->acquire($actor, $miner, $slot, '02:00:00:00:00:01', $workflow, 30);
        $this->assertSame($a['id'], $b['id']);
        $this->assertSame(1, $a['mac_fence']);
        $this->assertSame(1, $a['slot_fence']);
        $this->assertSame(2, DB::table('workflow_leases')->where('claim_id', $a['id'])->count());
        $this->assertSame('performed', $service->run($a['id'], 1, 1, fn () => 'performed'));
        $service->renew($a['id'], 1, 1, 30);
        $service->release($a['id'], 1, 1);
        $this->assertSame(0, DB::table('workflow_leases')->whereNotNull('claim_id')->count());
        $this->assertSame(['acquired', 'renewed', 'released'], DB::table('workflow_lease_events')->orderBy('id')->pluck('action')->all());
    }

    private function slot(string $miner): string
    {
        $site = (string) Str::ulid();
        $id = (string) Str::ulid();
        DB::table('sites')->insert(['id' => $site, 'name' => 'Synthetic lease site', 'timezone' => 'UTC']);
        DB::table('bench_slots')->insert(['id' => $id, 'site_id' => $site, 'name' => 'Synthetic slot', 'active_miner_id' => $miner]);

        return $id;
    }
}
