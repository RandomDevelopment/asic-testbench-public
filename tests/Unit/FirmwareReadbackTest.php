<?php

namespace Tests\Unit;

use App\Domain\FirmwarePlan;
use App\Domain\WorkflowFailure;
use App\Infrastructure\Firmware\FakeDriver;
use App\Infrastructure\Firmware\TransitionReadback;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class FirmwareReadbackTest extends TestCase
{
    public function test_delayed_rediscovery_retries_reads_without_repeating_installation(): void
    {
        $clock = 100;
        $driver = new FakeDriver(fn () => $clock);
        $plan = $driver->plan(FirmwareDriverTest::request());
        $manifest = FirmwareDriverTest::manifest($plan);
        $session = new class($manifest) extends MemoryFirmwareSession
        {
            public int $pending = 2;

            public function observe(int $deadlineMs, \Closure $cancelled): array
            {
                if ($this->writes === 1 && $this->pending-- > 0) {
                    throw new WorkflowFailure('unreachable');
                }

                return parent::observe($deadlineMs, $cancelled);
            }
        };
        $result = $driver->execute($manifest, $plan, $session, fn () => false, 1000);
        $this->assertSame('verified', $result['state']);
        $this->assertSame(3, $session->writes);
        $this->assertSame($plan['stages'], array_column($result['stages'], 'stage'));
    }

    public static function readbackCases(): array
    {
        return [
            'IP change' => ['ip', 'verified_success', null],
            'swapped miner' => ['identity', 'target_mismatch', 'target_mismatch'],
            'wrong firmware' => ['firmware', 'firmware_mismatch', 'readback_mismatch'],
            'wrong branding' => ['branding', 'firmware_mismatch', 'readback_mismatch'],
            'incomplete boot' => ['partial', 'partial_transition', 'readback_mismatch'],
            'unreachable' => ['unreachable', 'unreachable_unknown', 'unreachable'],
            'cancelled' => ['cancelled', 'manual_recovery_required', 'cancelled'],
            'expired' => ['timeout', 'unreachable_unknown', 'timeout'],
            'stale observation' => ['stale', 'unreachable_unknown', 'stale_data'],
            'unknown boot' => ['unknown-boot', 'partial_transition', 'readback_mismatch'],
            'unknown capability' => ['unknown-capability', 'partial_transition', 'readback_mismatch'],
            'missing timestamp' => ['unknown-time', 'unreachable_unknown', 'stale_data'],
            'missing capability' => ['capability', 'partial_transition', 'readback_mismatch'],
        ];
    }

    #[DataProvider('readbackCases')]
    public function test_fresh_readback_classifies_ambiguity_and_never_mutates(string $mode, string $classification, ?string $code): void
    {
        $plan = FirmwarePlan::build(FirmwareDriverTest::request());
        $manifest = FirmwareDriverTest::manifest($plan);
        $clock = 100;
        $session = new class($manifest) extends MemoryFirmwareSession
        {
            public ?\Closure $time = null;

            public string $readMode = '';

            public function observe(int $deadlineMs, \Closure $cancelled): array
            {
                if ($this->readMode === 'unreachable') {
                    throw new WorkflowFailure('unreachable');
                }

                return array_replace($this->observation, ['observed_at_ms' => in_array($this->readMode, ['stale', 'unknown-time'], true) ? $this->observation['observed_at_ms'] : ($this->time)()]);
            }
        };
        $session->time = function () use (&$clock) {
            return $clock;
        };
        $session->readMode = $mode;
        $session->observation['identity']['firmware_family'] = $plan['request']['destination']['family'];
        $session->observation['identity']['firmware_version'] = $plan['request']['destination']['version'];
        $session->observation['firmware'] = array_intersect_key($plan['request']['destination'], array_flip(['family', 'version', 'distributor', 'control_board', 'sha256']));
        $session->observation += ['observed_at_ms' => 100, 'boot_complete' => true, 'capabilities' => ['pools' => true, 'settings' => true]];
        if ($mode === 'ip') {
            $session->observation['identity']['ip_address'] = '192.0.2.25';
        } elseif ($mode === 'identity') {
            $session->observation['identity']['mac_address'] = '020000000002';
        } elseif ($mode === 'firmware') {
            $session->observation['firmware']['version'] = 'wrong-version';
        } elseif ($mode === 'branding') {
            $session->observation['firmware']['distributor'] = 'wrong-brand';
        } elseif ($mode === 'partial') {
            $session->observation['boot_complete'] = false;
        } elseif ($mode === 'stale') {
            $session->observation['observed_at_ms'] = 99;
        } elseif ($mode === 'unknown-boot') {
            $session->observation['boot_complete'] = null;
        } elseif ($mode === 'unknown-capability') {
            $session->observation['capabilities'] = null;
        } elseif ($mode === 'unknown-time') {
            $session->observation['observed_at_ms'] = null;
        } elseif ($mode === 'capability') {
            $session->observation['capabilities']['settings'] = null;
        }
        $clock = 100;
        $events = [];
        $readback = new TransitionReadback(function () use (&$clock) {
            return $clock;
        }, function (int $ms) use (&$clock) {
            $clock += $ms;
        });
        try {
            $read = $readback->observe($session, $manifest['expected'], $plan['request']['destination'], fn () => $mode === 'cancelled', $mode === 'timeout' ? 100 : 1000, function (array $event) use (&$events) {
                $events[] = $event;
            });
            $this->assertNull($code);
            $this->assertSame('192.0.2.25', $read['identity']['ip_address']);
        } catch (WorkflowFailure $failure) {
            $this->assertSame($code, $failure->getMessage());
        }
        $this->assertSame($classification, $events[array_key_last($events)]['classification']);
        $this->assertSame(0, $session->writes);
        $this->assertLessThanOrEqual(1000, $clock);
    }

    public static function callbackInterruptions(): array
    {
        return [['read', 'cancelled'], ['read', 'timeout'], ['failed-record', 'cancelled'], ['failed-record', 'timeout'], ['success-record', 'cancelled'], ['success-record', 'timeout'], ['client-cancelled', 'cancelled']];
    }

    #[DataProvider('callbackInterruptions')]
    public function test_failed_reads_and_record_callbacks_keep_current_stop_reason(string $when, string $code): void
    {
        $plan = FirmwarePlan::build(FirmwareDriverTest::request());
        $manifest = FirmwareDriverTest::manifest($plan);
        $clock = 100;
        $cancelled = false;
        $interrupt = function () use (&$clock, &$cancelled, $code): void {
            if ($code === 'cancelled') {
                $cancelled = true;
            } else {
                $clock = 1000;
            }
        };
        $session = new class($manifest) extends MemoryFirmwareSession
        {
            public ?\Closure $read = null;

            public int $reads = 0;

            public function observe(int $deadlineMs, \Closure $cancelled): array
            {
                $this->reads++;
                ($this->read)();

                return $this->observation;
            }
        };
        $session->observation['identity']['firmware_family'] = $plan['request']['destination']['family'];
        $session->observation['identity']['firmware_version'] = $plan['request']['destination']['version'];
        $session->observation['firmware'] = array_intersect_key($plan['request']['destination'], array_flip(['family', 'version', 'distributor', 'control_board', 'sha256']));
        $session->read = function () use ($when, $interrupt, &$clock): void {
            if ($when === 'read') {
                $interrupt();
            }
            if ($when === 'client-cancelled') {
                $clock = 1000;
                throw new WorkflowFailure('cancelled');
            }
            if ($when !== 'success-record') {
                throw new WorkflowFailure('unreachable');
            }
        };
        $events = [];
        $readback = new TransitionReadback(function () use (&$clock) {
            return $clock;
        }, function (int $ms) use (&$clock) {
            $clock += $ms;
        });
        try {
            $readback->observe($session, $manifest['expected'], $plan['request']['destination'], function () use (&$cancelled) {
                return $cancelled;
            }, 1000, function (array $event) use (&$events, $when, $interrupt): void {
                $events[] = $event;
                if (in_array($when, ['failed-record', 'success-record'], true)) {
                    $interrupt();
                }
            });
            $this->fail('A stopped readback must not succeed.');
        } catch (WorkflowFailure $failure) {
            $this->assertSame($code, $failure->getMessage());
        }
        $this->assertSame($code, $events[array_key_last($events)]['code']);
        $this->assertSame($code === 'cancelled' ? 'manual_recovery_required' : 'unreachable_unknown', $events[array_key_last($events)]['classification']);
        $this->assertSame(1, $session->reads);
        $this->assertSame(0, $session->writes);
        $this->assertLessThanOrEqual(3, count($events));
    }
}
