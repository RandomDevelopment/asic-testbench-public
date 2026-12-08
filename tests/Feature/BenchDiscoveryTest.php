<?php

namespace Tests\Feature;

use App\Application\BenchDiscovery;
use App\Application\OperatorSetup;
use App\Jobs\ScanBenchNetwork;
use App\Livewire\Observation;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Support\ReusesDatabaseSchema;
use Tests\TestCase;

class BenchDiscoveryTest extends TestCase
{
    use ReusesDatabaseSchema;

    public function test_discovery_reports_live_results_and_failures_without_authorizing_a_test(): void
    {
        $this->actingAs(User::create(['name' => 'Operator', 'email' => 'discovery@example.invalid', 'password' => 'synthetic-password-42']));
        DB::table('appliance_control')->where('id', 1)->update(['miner_scope' => '192.0.2.0/28']);
        config(['development.live_enabled' => false, 'development.observation_token' => str_repeat('a', 32)]);
        Queue::fake([ScanBenchNetwork::class]);
        Http::preventStrayRequests();
        $bench = Livewire::test(Observation::class)->assertSee('Discovery is disabled.')->assertSee('TESTBENCH_LIVE_ENABLED=true')->call('discover', true);
        Http::assertNothingSent();
        Queue::assertNothingPushed();

        config(['development.live_enabled' => true]);
        Http::fake(['http://observation-agent:8082/v1/discover' => Http::sequence()
            ->push(['mode' => 'live', 'truncated' => false, 'error' => null, 'miners' => [['address' => '192.0.2.8', 'reachable' => true, 'model' => 'Antminer S21', 'firmware' => 'MegaMiner VNish',
                'version' => '1.3.6', 'mac' => '02:00:00:00:ab:cd', 'hostname' => 'test-miner', 'serial' => 'unknown'],
                ['address' => '192.0.2.9', 'reachable' => true, 'model' => 'Antminer S19j Pro', 'firmware' => 'Bitmain Stock', 'firmware_family' => 'stock', 'serial' => '000000000000']]])
            ->push(['mode' => 'live', 'truncated' => false, 'error' => null, 'miners' => []])
            ->push(['error' => 'network_not_connected', 'miners' => []], 422)
            ->push(['mode' => 'live', 'truncated' => false, 'error' => null, 'miners' => [['address' => '192.0.2.16', 'reachable' => true, 'model' => 'Antminer S21', 'firmware' => 'Stock']]])
            ->push(['mode' => 'live', 'truncated' => true, 'error' => null, 'miners' => []])]);
        $finish = static function (): void {
            Queue::pushed(ScanBenchNetwork::class)->last()->handle(app(BenchDiscovery::class), app(OperatorSetup::class));
        };
        $bench->set('address', '192.0.2.5')->set('authorized', true)->call('discover')->assertSee('Scanning the reviewed miner network');
        $bench->call('discover', true);
        Queue::assertPushedOn('discovery', ScanBenchNetwork::class);
        Queue::assertPushed(ScanBenchNetwork::class, 1);
        Http::assertNothingSent();
        $finish();
        $scan = app(BenchDiscovery::class)->latest(app(OperatorSetup::class)->control()->first())['run'];
        $bench->call('$refresh')->assertSee('Last scanned')->assertSee('MegaMiner VNish 1.3.6')->assertSee('test-miner')->assertSee('02:00:00:00:AB:CD')->assertSeeText('Antminer S19j Pro · Stock')->assertSee('Reachable')
            ->assertSee('Identity unavailable. Enter the address manually.')
            ->call('selectDiscovered', '192.0.2.9', $scan)->assertHasErrors('address')->assertSet('address', '192.0.2.5')
            ->call('selectDiscovered', '192.0.2.8', $scan)->assertSet('address', '192.0.2.8')
            ->assertSet('discoveredSerial', null)->assertSet('authorized', false);
        Http::assertSent(fn (Request $request): bool => $request->data() === ['scope' => '192.0.2.0/28'] && $request->hasHeader('X-Testbench-Signature'));

        $bench->call('discover', true);
        $finish();
        $bench->call('$refresh')->assertSee('No miners found.')->assertSee('Unreachable at last scan')->assertSee('You can enter the IPv4 address manually.')
            ->call('selectDiscovered', '192.0.2.8', $scan)->assertHasErrors('address');
        $bench->call('discover', true);
        $finish();
        $bench->call('$refresh')->assertSee('Scan failed.')->assertSee('Check the bridged adapter or VLAN')->assertDontSee('test-miner');
        $bench->call('discover', true);
        $finish();
        $bench->call('$refresh')->assertSee('Scan failed.')->assertDontSee('Antminer S21 · Stock');
        $bench->call('discover', true);
        $finish();
        $bench->call('$refresh')->assertSee('Scan failed.')->assertSee('The scan timed out.');
        $bench->call('discover', true);
        $this->travel(61)->seconds();
        $finish();
        $bench->call('$refresh')->assertSee('The discovery worker did not finish in time.');
        self::assertSame(0, DB::table('observation_runs')->count());
        Http::assertSentCount(5);
    }
}
