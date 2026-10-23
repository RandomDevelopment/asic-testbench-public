<?php

namespace Tests\Database;

use App\Application\ExactTargets;
use App\Application\FirmwareTransitions;
use App\Application\Workflows;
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

class FirmwareVendorIntegrationTest extends TestCase
{
    use WorkflowFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate:fresh', ['--force' => true]);
        Queue::fake();
    }

    public static function failures(): array
    {
        return ['failed invocation' => ['failure', 'transport_error'], 'interrupted' => ['interrupted', 'interrupted'], 'ambiguous' => ['ambiguous', 'unknown']];
    }

    public function test_cancellation_after_vendor_result_retains_dispatch_evidence(): void
    {
        $target = $this->workflowTarget(['firmware_family' => 'stock']);
        $run = app(Workflows::class)->create($target['actor'], $target['miner'], $target['slot'], $target['profile'], (string) Str::uuid());
        $manifest = app(FirmwareTransitions::class)->plan($target['actor'], $run, FirmwareDriverTest::request(), (string) Str::uuid());
        $cancelled = fn () => DB::table('target_evidence')->where('manifest_id', $manifest)->where('phase', 'firmware_vendor')->exists();
        $result = app(ExactTargets::class)->execute($manifest, $cancelled);
        $this->assertSame('unknown', $result['state']);
        $this->assertSame('cancelled', $result['code']);
        $this->assertSame(1, DB::table('target_evidence')->where('manifest_id', $manifest)->where('phase', 'firmware_vendor')->count());
        $event = json_decode(DB::table('target_evidence')->where('manifest_id', $manifest)->where('phase', 'firmware_vendor')->value('document'), true);
        $this->assertFalse($event['no_effect']);
        $this->assertCount(2, $event['artifacts']);
        $this->assertSame(0, DB::table('target_evidence')->where('phase', 'firmware_effect')->count());
        $this->assertSame($result, app(ExactTargets::class)->execute($manifest));
    }

    public function test_unknown_replay_readiness_is_normalized_before_raw_artifact_storage(): void
    {
        $target = $this->workflowTarget(['firmware_family' => 'stock']);
        $run = app(Workflows::class)->create($target['actor'], $target['miner'], $target['slot'], $target['profile'], (string) Str::uuid());
        $request = FirmwareDriverTest::request();
        $id = app(FirmwareTransitions::class)->plan($target['actor'], $run, $request, (string) Str::uuid());
        $state = json_decode(DB::table('replay_target_states')->where('workflow_id', $run)->value('state'), true);
        $state['firmware_boot_complete'] = 'untrusted-readiness-text';
        $state['firmware_capabilities'] = ['pools' => ['untrusted-readiness-text'], 'settings' => null, 'extra' => 'untrusted-readiness-text'];
        DB::table('replay_target_states')->where('workflow_id', $run)->update(['state' => json_encode($state)]);
        $manifest = DB::table('target_manifests')->where('id', $id)->first();
        $session = new ReplaySession($manifest, app(ReplayFirmware::class)->driver()->plan($request));
        $read = $session->observe(now()->getTimestampMs() + 1000, fn () => false);
        $this->assertNull($read['boot_complete']);
        $this->assertSame(['pools' => null, 'settings' => null], $read['capabilities']);
        $raw = DB::table('target_read_artifacts')->where('id', basename($read['evidence']['ref']))->value('document');
        $this->assertStringNotContainsString('untrusted-readiness-text', $raw);
        $this->assertStringNotContainsString('extra', $raw);
    }

    #[DataProvider('failures')]
    public function test_failed_vendor_dispatch_keeps_uncertainty_and_diagnostics_without_retry(string $scenario, string $code): void
    {
        $target = $this->workflowTarget(['firmware_family' => 'stock']);
        $run = app(Workflows::class)->create($target['actor'], $target['miner'], $target['slot'], $target['profile'], (string) Str::uuid());
        $manifest = app(FirmwareTransitions::class)->plan($target['actor'], $run, FirmwareDriverTest::request(), (string) Str::uuid());
        $exchange = new VendorReplay(fn (array $invocation) => VendorReplay::fixture($invocation, $scenario));
        app()->instance(VendorReplay::class, $exchange);
        $result = app(ExactTargets::class)->execute($manifest);
        $this->assertSame('unknown', $result['state']);
        $this->assertSame($code, $result['code']);
        $this->assertSame($result, app(ExactTargets::class)->execute($manifest));
        $this->assertSame(1, $exchange->calls);
        $event = json_decode(DB::table('target_evidence')->where('manifest_id', $manifest)->where('phase', 'firmware_vendor')->value('document'), true);
        $this->assertFalse($event['no_effect']);
        $this->assertSame('unknown', $event['state']);
        $this->assertCount(2, $event['artifacts']);
        $bundle = app(FirmwareTransitions::class)->diagnosticBundle($target['actor'], $run);
        $this->assertNotEmpty($bundle['artifacts']);
        $this->assertSame(0, DB::table('replay_mutation_effects')->count());
        $this->assertSame(0, DB::table('target_evidence')->where('phase', 'firmware_effect')->count());
    }
}
