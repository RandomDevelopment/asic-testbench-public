<?php

namespace Tests\Unit;

use App\Domain\FirmwarePlan;
use App\Domain\LeaseFailure;
use App\Domain\TargetManifest;
use App\Domain\WorkflowFailure;
use App\Infrastructure\Firmware\Driver;
use App\Infrastructure\Firmware\FakeDriver;
use App\Infrastructure\Firmware\Session;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class FirmwareDriverTest extends TestCase
{
    public static function request(string $source = 'stock'): array
    {
        $artifact = fn (string $family, string $version) => [
            'schema_version' => FirmwarePlan::VERSION, 'ref' => 'synthetic/'.$version,
            'sha256' => hash('sha256', $version), 'family' => $family, 'distributor' => 'synthetic',
            'version' => $version, 'source_class' => 'synthetic', 'model' => 'S21', 'control_board' => 'synthetic-board',
            'provenance' => ['origin_ref' => 'synthetic/origin', 'notices_ref' => 'synthetic/notices', 'reviewed_by' => 1, 'policy' => 'synthetic-only-1.0', 'approved' => true],
        ];

        return ['schema_version' => FirmwarePlan::VERSION, 'model' => 'S21', 'control_board' => 'synthetic-board',
            'source' => ['family' => $source, 'version' => 'synthetic-1.0', 'confidence' => 'confirmed', 'evidence' => ['ref' => 'synthetic/detection', 'sha256' => hash('sha256', 'source'), 'source_class' => 'synthetic', 'parser_version' => 'synthetic-detection-1.0']],
            'destination' => $artifact('vnish', 'synthetic-2.0'),
            'intermediate' => $source === 'braiins' ? $artifact('stock', 'synthetic-stock-1.0') : null,
            'configuration' => ['pools' => [], 'settings' => ['ignore_broken_sensors' => false]]];
    }

    public static function manifest(array $plan): array
    {
        $id = '01ARZ3NDEKTSV4RRFFQ69G5FAV';

        return ['id' => $id, 'schema_version' => TargetManifest::VERSION, 'workflow_id' => $id, 'workflow_version' => 1, 'miner_id' => $id, 'chassis_id' => $id, 'controller_id' => $id, 'site_id' => $id, 'slot_id' => $id,
            'expected' => ['model' => 'S21', 'mac_address' => '020000000001', 'serial_number' => 'synthetic-serial', 'controller_id' => 'synthetic-controller', 'ip_address' => '192.0.2.1', 'firmware_family' => $plan['request']['source']['family'], 'firmware_version' => 'synthetic-1.0'],
            'action' => 'firmware', 'payload_hash' => TargetManifest::payloadHash($plan, str_repeat('k', 32)), 'destination' => FirmwarePlan::destination($plan['request']['destination']),
            'authorization' => ['actor_id' => 1, 'capability' => 'replay-mutation', 'mode' => 'replay'], 'lease' => ['id' => $id, 'mac_fence' => 1, 'slot_fence' => 1], 'created_at_ms' => 0, 'expires_at_ms' => 30000, 'idempotency_key' => '123e4567-e89b-42d3-a456-426614174000'];
    }

    public function test_contract_success_and_stock_intermediate_require_rediscovery_and_config_readback(): void
    {
        foreach (['stock', 'braiins'] as $source) {
            $driver = new FakeDriver(fn () => 100);
            $plan = $driver->plan(self::request($source));
            $manifest = self::manifest($plan);
            $session = new MemoryFirmwareSession($manifest);
            $result = $driver->execute($manifest, $plan, $session, fn () => false, 1000);
            $this->assertSame('verified', $result['state']);
            $this->assertSame($plan['stages'], array_column($session->events, 'stage'));
            $this->assertSame($source === 'braiins' ? 4 : 3, $session->writes);
            $this->assertFalse($session->settings['ignore_broken_sensors']);
            $this->assertSame('verified', $driver->reconcile($manifest, $plan, $session, fn () => false, 1000)['state']);
            $this->assertSame('verified', $driver->reconcile($manifest, $plan, $session, fn () => false, 1000)['state']);
            $this->assertSame($source === 'braiins' ? 4 : 3, $session->writes);
        }
    }

    public static function invalidRequests(): array
    {
        return ['unsupported transition' => [['source', 'family'], 'luxos'], 'unknown detection' => [['source', 'confidence'], 'unknown'],
            'mutable identity' => [['destination', 'sha256'], 'latest'], 'missing provenance' => [['destination', 'provenance'], []],
            'unapproved destination' => [['destination', 'provenance', 'approved'], false], 'wrong board' => [['destination', 'control_board'], 'another-board'],
            'arbitrary command' => [['command'], 'prohibited'], 'broad target' => [['targets'], ['192.0.2.0/24']], 'injected argument' => [['destination', 'ref'], 'synthetic/$(prohibited)'],
            'unsupported contract' => [['schema_version'], 'firmware-driver-99.0']];
    }

    #[DataProvider('invalidRequests')]
    public function test_unsafe_or_unsupported_input_is_rejected_before_dispatch(array $path, mixed $value): void
    {
        $request = self::request();
        $cursor = &$request;
        foreach ($path as $field) {
            $cursor = &$cursor[$field];
        }
        $cursor = $value;
        $this->expectException(WorkflowFailure::class);
        (new FakeDriver)->plan($request);
    }

    public static function outcomes(): array
    {
        return ['identity mismatch' => ['identity', 'blocked', 'target_mismatch', 0], 'stale authorization' => ['authorization', 'blocked', 'unauthorized', 0], 'stale fence' => ['fence', 'blocked', 'stale_lease', 0],
            'failure before write' => ['failure', 'blocked', 'unreachable', 0], 'interruption' => ['interruption', 'unknown', 'interrupted', 1],
            'unknown outcome' => ['unknown', 'unknown', 'unknown', 1], 'destination mismatch' => ['destination', 'unknown', 'readback_mismatch', 1],
            'cancelled after write' => ['cancel', 'unknown', 'cancelled', 1], 'timeout after write' => ['timeout', 'unknown', 'timeout', 1],
            'stock mismatch' => ['stock', 'unknown', 'readback_mismatch', 1]];
    }

    #[DataProvider('outcomes')]
    public function test_failure_classification_preserves_effect_uncertainty(string $mode, string $state, string $code, int $writes): void
    {
        $clock = 100;
        $driver = new FakeDriver(function () use (&$clock) {
            return $clock;
        });
        $plan = $driver->plan(self::request($mode === 'stock' ? 'braiins' : 'stock'));
        $manifest = self::manifest($plan);
        $session = new MemoryFirmwareSession($manifest);
        $session->mode = $mode;
        $session->afterWrite = function () use (&$clock, $mode) {
            if ($mode === 'timeout') {
                $clock = 1001;
            }
        };
        $result = $driver->execute($manifest, $plan, $session, fn () => $mode === 'cancel' && $session->writes > 0, 1000);
        $this->assertSame($state, $result['state']);
        $this->assertSame($code, $result['code']);
        $this->assertSame($writes, $session->writes);
        $this->assertSame($writes === 0, $result['no_effect']);
        $this->assertSame($writes === 0 ? 'replan' : 'reconcile', $result['recovery']['action']);
        FirmwarePlan::result($result);
    }

    public static function finalRecordInterruptions(): array
    {
        return ['deadline' => ['timeout'], 'cancellation' => ['cancelled']];
    }

    #[DataProvider('finalRecordInterruptions')]
    public function test_interruption_during_final_stage_record_retains_effects_and_stages(string $code): void
    {
        $clock = 100;
        $cancelled = false;
        $driver = new FakeDriver(function () use (&$clock) {
            return $clock;
        });
        $plan = $driver->plan(self::request());
        $manifest = self::manifest($plan);
        $session = new MemoryFirmwareSession($manifest);
        $session->afterRecord = function (array $event) use ($code, &$clock, &$cancelled): void {
            if ($event['stage'] === 'verify_configuration') {
                if ($code === 'timeout') {
                    $clock = 1001;
                } else {
                    $cancelled = true;
                }
            }
        };
        $result = $driver->execute($manifest, $plan, $session, function () use (&$cancelled) {
            return $cancelled;
        }, 1000);
        $this->assertSame(3, $session->writes);
        $this->assertFalse($result['no_effect']);
        $this->assertSame($plan['stages'], array_column($result['stages'], 'stage'));
        $this->assertSame($session->events, $result['stages']);
        $this->assertCount(count($plan['stages']), $result['evidence']);
        $this->assertSame('unknown', $result['state']);
        $this->assertSame($code, $result['code']);
        $this->assertSame('reconcile', $result['recovery']['action']);
        FirmwarePlan::result($result);
    }

    public function test_dry_run_validates_without_reading_or_mutating_and_does_not_claim_verification(): void
    {
        $driver = new FakeDriver;
        $plan = $driver->plan(self::request('braiins'));
        $result = $driver->dryRun($plan);
        $this->assertSame('planned', $result['state']);
        $this->assertTrue($result['no_effect']);
        $this->assertSame('dry-run', $result['mode']);
        FirmwarePlan::result($result);
    }

    public function test_partial_or_wrong_configuration_reconciliation_requires_manual_recovery_without_writing(): void
    {
        $driver = new FakeDriver(fn () => 100);
        $plan = $driver->plan(self::request('braiins'));
        $manifest = self::manifest($plan);
        $session = new MemoryFirmwareSession($manifest);
        $this->assertSame('unknown', $driver->reconcile($manifest, $plan, $session, fn () => false, 1000)['state']);
        $this->assertSame(0, $session->writes);
        $this->assertSame('verified', $driver->execute($manifest, $plan, $session, fn () => false, 1000)['state']);
        $session->observation['settings_hash'] = str_repeat('0', 64);
        $result = $driver->reconcile($manifest, $plan, $session, fn () => false, 1000);
        $this->assertSame('unknown', $result['state']);
        $this->assertSame('readback_mismatch', $result['code']);
        $this->assertSame('manual_recovery', $result['recovery']['action']);
        $this->assertSame(4, $session->writes);
    }

    public function test_capabilities_pin_versions_and_plan_cannot_skip_required_stages(): void
    {
        $driver = new FakeDriver;
        $this->assertInstanceOf(Driver::class, $driver);
        $this->assertSame(FirmwarePlan::VERSION, $driver->capabilities()['schema_version']);
        $this->assertFalse($driver->capabilities()['hardware_validated']);
        $this->assertNull($driver->capabilities()['tool_version']);
        $plan = $driver->plan(self::request());
        array_pop($plan['stages']);
        $this->expectException(WorkflowFailure::class);
        $this->expectExceptionMessage('changed_plan');
        FirmwarePlan::validate($plan);
    }

    public function test_bounded_deadline_and_cancellation_before_dispatch_have_no_effect(): void
    {
        foreach ([[fn () => false, 100], [fn () => true, 1000]] as [$cancelled, $deadline]) {
            $driver = new FakeDriver(fn () => 100);
            $plan = $driver->plan(self::request());
            $manifest = self::manifest($plan);
            $session = new MemoryFirmwareSession($manifest);
            $result = $driver->execute($manifest, $plan, $session, $cancelled, $deadline);
            $this->assertSame('blocked', $result['state']);
            $this->assertTrue($result['no_effect']);
            $this->assertSame(0, $session->writes);
        }
    }

    public function test_plan_tampering_and_wrong_destination_are_rejected(): void
    {
        $driver = new FakeDriver;
        $plan = $driver->plan(self::request());
        $manifest = self::manifest($plan);
        $manifest['destination']['sha256'] = str_repeat('0', 64);
        $this->expectException(WorkflowFailure::class);
        $driver->validate($manifest, $plan);
    }
}

class MemoryFirmwareSession implements Session
{
    public array $observation;

    public array $events = [];

    public array $settings = [];

    public int $writes = 0;

    public string $mode = '';

    public ?\Closure $afterWrite = null;

    public ?\Closure $afterRecord = null;

    public function __construct(array $manifest)
    {
        $this->observation = ['identity' => $manifest['expected'], 'firmware' => ['family' => $manifest['expected']['firmware_family'], 'version' => 'synthetic-1.0', 'distributor' => 'synthetic', 'control_board' => 'synthetic-board', 'sha256' => null], 'pools_hash' => null, 'settings_hash' => null, 'evidence' => ['ref' => 'synthetic/read', 'sha256' => hash('sha256', 'read'), 'source_class' => 'synthetic', 'parser_version' => 'synthetic-read-1.0']];
    }

    public function guard(): void
    {
        if ($this->mode === 'fence') {
            throw new LeaseFailure('stale');
        }
        if ($this->mode === 'authorization') {
            throw new WorkflowFailure('unauthorized', noEffect: true);
        }
    }

    public function observe(int $deadlineMs, \Closure $cancelled): array
    {
        $read = $this->observation;
        if ($this->mode === 'identity') {
            $read['identity']['mac_address'] = '020000000002';
        }

        return $read;
    }

    public function apply(string $stage, array $plan, array $before, int $deadlineMs, \Closure $cancelled): void
    {
        if ($this->mode === 'failure') {
            throw new WorkflowFailure('unreachable', noEffect: true);
        }
        $this->writes++;
        if ($this->mode === 'interruption') {
            throw new WorkflowFailure('interrupted');
        }
        if ($this->mode === 'unknown') {
            throw new WorkflowFailure('unknown');
        }
        if (in_array($stage, ['restore_stock', 'install_destination'], true)) {
            $artifact = $plan['request'][$stage === 'restore_stock' ? 'intermediate' : 'destination'];
            $this->observation['firmware'] = array_intersect_key($artifact, array_flip(['family', 'version', 'distributor', 'control_board', 'sha256']));
            $this->observation['identity']['firmware_family'] = $artifact['family'];
            $this->observation['identity']['firmware_version'] = $artifact['version'];
            if (in_array($this->mode, ['destination', 'stock'], true)) {
                $this->observation['firmware']['version'] = 'wrong';
            }
        } elseif ($stage === 'pool_replace') {
            $this->observation['pools_hash'] = FirmwarePlan::configHash($plan['request']['configuration']['pools']);
        } else {
            $this->settings = $plan['request']['configuration']['settings'];
            $this->observation['settings_hash'] = FirmwarePlan::configHash($this->settings);
        }
        if ($this->afterWrite !== null) {
            ($this->afterWrite)();
        }
    }

    public function record(array $event): void
    {
        $this->events[] = $event;
        if ($this->afterRecord !== null) {
            ($this->afterRecord)($event);
        }
    }
}
