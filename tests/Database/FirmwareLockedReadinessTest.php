<?php

namespace Tests\Database;

use App\Application\FirmwareTransitions;
use App\Application\Workflows;
use App\Domain\CanonicalJson;
use App\Domain\WorkflowFailure;
use App\Infrastructure\Firmware\ReplayFirmware;
use App\Infrastructure\Firmware\ReplaySession;
use App\Infrastructure\Firmware\VendorReplay;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\WorkflowFixtures;
use Tests\TestCase;
use Tests\Unit\FirmwareDriverTest;

class FirmwareLockedReadinessTest extends TestCase
{
    use WorkflowFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate:fresh', ['--force' => true]);
        Queue::fake();
    }

    private function transition(string $source): array
    {
        $target = $this->workflowTarget(['firmware_family' => $source]);
        $run = app(Workflows::class)->create($target['actor'], $target['miner'], $target['slot'], $target['profile'], (string) Str::uuid());
        $plan = app(ReplayFirmware::class)->driver()->plan(FirmwareDriverTest::request($source));
        $id = app(FirmwareTransitions::class)->plan($target['actor'], $run, FirmwareDriverTest::request($source), (string) Str::uuid());
        $manifest = DB::table('target_manifests')->where('id', $id)->first();

        return [$run, $id, $plan, new ReplaySession($manifest, $plan)];
    }

    public static function lockedChanges(): array
    {
        $cases = [];
        foreach ([['braiins', [], 'restore_stock'], ['braiins', ['restore_stock'], 'install_destination'], ['stock', ['install_destination'], 'pool_replace'], ['stock', ['install_destination', 'pool_replace'], 'settings_apply']] as [$source, $prior, $stage]) {
            foreach (['boot' => ['firmware_boot_complete' => null], 'capabilities' => ['firmware_capabilities' => null]] as $flag => $change) {
                $cases[$stage.' '.$flag] = [$source, $prior, $stage, $change];
            }
        }

        return $cases;
    }

    #[DataProvider('lockedChanges')]
    public function test_readiness_change_after_observation_blocks_the_fenced_effect(string $source, array $prior, string $stage, array $change): void
    {
        [$run, $id, $plan, $session] = $this->transition($source);
        $vendor = new VendorReplay;
        $this->app->instance(VendorReplay::class, $vendor);
        $deadline = now()->getTimestampMs() + 10000;
        foreach ($prior as $completed) {
            $session->apply($completed, $plan, $session->observe($deadline, fn () => false), $deadline, fn () => false);
        }
        $before = $session->observe($deadline, fn () => false);
        $this->assertTrue($before['boot_complete']);
        $this->assertSame(['pools' => true, 'settings' => true], $before['capabilities']);
        $state = json_decode(DB::table('replay_target_states')->where('workflow_id', $run)->value('state'), true);
        $changed = CanonicalJson::encode(array_replace($state, $change));
        DB::table('replay_target_states')->where('workflow_id', $run)->update(['state' => $changed]);
        $calls = $vendor->calls;
        $effects = DB::table('target_evidence')->where('manifest_id', $id)->where('phase', 'firmware_effect')->count();
        try {
            $session->apply($stage, $plan, $before, $deadline, fn () => false);
            $this->fail('A previously healthy observation cannot authorize an effect after readiness becomes unknown.');
        } catch (WorkflowFailure $failure) {
            $this->assertSame('readback_mismatch', $failure->getMessage());
            $this->assertTrue($failure->noEffect);
        }
        $this->assertSame($calls, $vendor->calls);
        $this->assertSame($effects, DB::table('target_evidence')->where('manifest_id', $id)->where('phase', 'firmware_effect')->count());
        $this->assertSame($changed, DB::table('replay_target_states')->where('workflow_id', $run)->value('state'));
    }

    public function test_shared_normalization_preserves_explicit_unknown_and_false_without_retaining_text(): void
    {
        [$run, $id, $plan, $session] = $this->transition('stock');
        $original = json_decode(DB::table('replay_target_states')->where('workflow_id', $run)->value('state'), true);
        foreach ([
            [[], true, ['pools' => true, 'settings' => true]],
            [['firmware_boot_complete' => null, 'firmware_capabilities' => null], null, ['pools' => null, 'settings' => null]],
            [['firmware_boot_complete' => false, 'firmware_capabilities' => ['pools' => false, 'settings' => true]], false, ['pools' => false, 'settings' => true]],
            [['firmware_boot_complete' => 'do-not-retain-text', 'firmware_capabilities' => ['pools' => 'do-not-retain-text', 'extra' => 'do-not-retain-text']], null, ['pools' => null, 'settings' => null]],
        ] as [$change, $boot, $capabilities]) {
            DB::table('replay_target_states')->where('workflow_id', $run)->update(['state' => CanonicalJson::encode(array_replace($original, $change))]);
            $read = $session->observe(now()->getTimestampMs() + 1000, fn () => false);
            $this->assertSame($boot, $read['boot_complete']);
            $this->assertSame($capabilities, $read['capabilities']);
            $raw = DB::table('target_read_artifacts')->where('id', basename($read['evidence']['ref']))->value('document');
            $this->assertStringNotContainsString('do-not-retain-text', $raw);
        }
    }
}
