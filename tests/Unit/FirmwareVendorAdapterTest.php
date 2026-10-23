<?php

namespace Tests\Unit;

use App\Domain\FirmwarePlan;
use App\Domain\LeaseFailure;
use App\Domain\WorkflowFailure;
use App\Infrastructure\Firmware\BraiinsAdapter;
use App\Infrastructure\Firmware\HashcoreAdapter;
use App\Infrastructure\Firmware\VendorAdapter;
use App\Infrastructure\Firmware\VendorReplay;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class FirmwareVendorAdapterTest extends TestCase
{
    public static function adapters(): array
    {
        return ['hashcore' => [HashcoreAdapter::class, 'stock'], 'braiins' => [BraiinsAdapter::class, 'braiins']];
    }

    private static function bundle(string $source): array
    {
        $plan = FirmwarePlan::build(FirmwareDriverTest::request($source));
        $manifest = FirmwareDriverTest::manifest($plan);
        $before = (new MemoryFirmwareSession($manifest))->observation;

        return [$manifest, $plan, $before];
    }

    #[DataProvider('adapters')]
    public function test_success_requires_typed_single_target_and_verified_reboot_readback(string $class, string $source): void
    {
        [$manifest, $plan, $before] = self::bundle($source);
        $adapter = new $class(fn () => 100);
        $guards = 0;
        $transport = new VendorReplay;
        $invocation = $adapter->plan($manifest, $plan, $before);
        $this->assertInstanceOf(VendorAdapter::class, $adapter);
        $this->assertSame($manifest['expected'], $invocation['target']);
        $this->assertSame('synthetic', $invocation['source_class']);
        $this->assertFalse($adapter->capabilities()['live_enabled']);
        $this->assertFalse($adapter->capabilities()['hardware_validated']);
        $this->assertArrayNotHasKey('command', $invocation);
        $this->assertArrayNotHasKey('argv', $invocation);
        $result = $adapter->execute($manifest, $plan, $before, $transport, function () use (&$guards): void {
            $guards++;
        }, fn () => false, 1000);
        $artifact = $plan['request'][$source === 'braiins' ? 'intermediate' : 'destination'];
        $this->assertSame('verified', $result['state']);
        $this->assertNull($result['code']);
        $this->assertFalse($result['no_effect']);
        $this->assertSame('none', $result['recovery']['action']);
        $this->assertSame($artifact['sha256'], $result['readback']['firmware']['sha256']);
        $this->assertSame($artifact['family'], $result['readback']['identity']['firmware_family']);
        $this->assertSame(1, $transport->calls);
        $this->assertGreaterThanOrEqual(2, $guards);
        $this->assertSame([$invocation['operation'], 'reboot', 'rediscover', 'verify'], array_column($result['stages'], 'stage'));
        foreach ($result['artifacts'] as $artifact) {
            $this->assertSame(hash('sha256', $artifact['content']), $artifact['sha256']);
            $this->assertSame('synthetic', $artifact['source_class']);
        }
    }

    public static function unsafeInputs(): array
    {
        return [
            'shell command' => [['plan', 'request', 'command'], 'echo unsafe; false'],
            'arbitrary arguments' => [['plan', 'request', 'arguments'], ['--all']],
            'batch' => [['plan', 'request', 'targets'], ['192.0.2.1', '192.0.2.2']],
            'subnet' => [['manifest', 'expected', 'ip_address'], '192.0.2.0/24'],
            'wildcard' => [['manifest', 'expected', 'ip_address'], '*'],
            'target injection' => [['manifest', 'expected', 'ip_address'], '192.0.2.1;false'],
            'artifact injection' => [['plan', 'request', 'destination', 'ref'], 'synthetic/$(false)'],
            'model' => [['plan', 'request', 'model'], 'S19'],
            'board' => [['plan', 'request', 'control_board'], 'unknown-board'],
            'source' => [['plan', 'request', 'source', 'family'], 'luxos'],
            'source version' => [['plan', 'request', 'source', 'version'], 'unreviewed-2.0'],
            'unverified artifact' => [['plan', 'request', 'destination', 'provenance', 'approved'], false],
            'frozen hash changed' => [['plan', 'request', 'destination', 'sha256'], str_repeat('0', 64)],
            'identity mismatch' => [['before', 'identity', 'mac_address'], '020000000002'],
            'stale source' => [['before', 'firmware', 'version'], 'stale'],
            'stale IP' => [['before', 'identity', 'ip_address'], '192.0.2.2'],
            'post-restoration hash' => [['before', 'firmware', 'sha256'], str_repeat('0', 64)],
        ];
    }

    #[DataProvider('unsafeInputs')]
    public function test_untrusted_input_never_reaches_exchange(array $path, mixed $value): void
    {
        foreach (self::adapters() as [$class, $source]) {
            [$manifest, $plan, $before] = self::bundle($source);
            $data = compact('manifest', 'plan', 'before');
            $cursor = &$data;
            foreach ($path as $key) {
                $cursor = &$cursor[$key];
            }
            $cursor = $value;
            unset($cursor);
            $transport = new VendorReplay;
            $result = (new $class(fn () => 100))->execute($data['manifest'], $data['plan'], $data['before'], $transport, fn () => null, fn () => false, 1000);
            $this->assertSame('blocked', $result['state']);
            $this->assertTrue($result['no_effect']);
            $this->assertSame(0, $transport->calls);
        }
    }

    public static function invalidTools(): array
    {
        return [
            'unreviewed' => ['approved', false], 'hash' => ['sha256', str_repeat('0', 64)],
            'version' => ['version', 'latest'], 'source' => ['origin_ref', 'https://invalid.example/tool'],
            'notices' => ['notices_ref', null], 'redistribution' => ['redistribution', 'unknown'],
            'batch arguments' => ['argv', ['--subnet']], 'real tool' => ['source_class', 'sanitized-capture'],
        ];
    }

    #[DataProvider('invalidTools')]
    public function test_unverified_or_changed_tool_metadata_is_rejected(string $field, mixed $value): void
    {
        foreach (self::adapters() as [$class, $source]) {
            [$manifest, $plan, $before] = self::bundle($source);
            $adapter = new $class(fn () => 100);
            $tool = $adapter->tool();
            $tool[$field] = $value;
            $transport = new VendorReplay;
            $result = $adapter->execute($manifest, $plan, $before, $transport, fn () => null, fn () => false, 1000, $tool);
            $this->assertSame('blocked', $result['state']);
            $this->assertTrue($result['no_effect']);
            $this->assertSame(0, $transport->calls);
        }
    }

    public static function guardFailures(): array
    {
        return ['authorization' => ['unauthorized'], 'fence' => ['stale_lease'], 'duplicate' => ['changed_plan']];
    }

    #[DataProvider('guardFailures')]
    public function test_session_guard_rejects_revocation_stale_fences_and_duplicate_delivery(string $code): void
    {
        foreach (self::adapters() as [$class, $source]) {
            [$manifest, $plan, $before] = self::bundle($source);
            $transport = new VendorReplay;
            $result = (new $class(fn () => 100))->execute($manifest, $plan, $before, $transport, function () use ($code): void {
                if ($code === 'stale_lease') {
                    throw new LeaseFailure('stale');
                }
                throw new WorkflowFailure($code, noEffect: true);
            }, fn () => false, 1000);
            $this->assertSame($code, $result['code']);
            $this->assertTrue($result['no_effect']);
            $this->assertSame(0, $transport->calls);
        }
    }

    #[DataProvider('adapters')]
    public function test_expired_authorization_and_cancelled_or_expired_deadline_block_dispatch(string $class, string $source): void
    {
        foreach (['manifest', 'future', 'deadline', 'cancelled'] as $mode) {
            [$manifest, $plan, $before] = self::bundle($source);
            if ($mode === 'manifest') {
                $manifest['expires_at_ms'] = 99;
            }
            if ($mode === 'future') {
                $manifest['created_at_ms'] = 101;
            }
            $transport = new VendorReplay;
            $result = (new $class(fn () => 100))->execute($manifest, $plan, $before, $transport, fn () => null, fn () => $mode === 'cancelled', $mode === 'deadline' ? 100 : 1000);
            $this->assertSame('blocked', $result['state']);
            $this->assertTrue($result['no_effect']);
            $this->assertSame(0, $transport->calls);
        }
    }

    public static function replayOutcomes(): array
    {
        return ['failed tool' => ['failure', 'transport_error', 'manual_recovery'],
            'interruption' => ['interrupted', 'interrupted', 'reconcile'],
            'timeout' => ['timeout', 'timeout', 'reconcile'],
            'ambiguous exit' => ['ambiguous', 'unknown', 'reconcile'],
            'wrong firmware' => ['firmware_mismatch', 'readback_mismatch', 'manual_recovery'],
            'wrong identity' => ['identity_mismatch', 'target_mismatch', 'manual_recovery'],
            'missing reboot' => ['no_reboot', 'readback_mismatch', 'manual_recovery'],
            'missing rediscovery' => ['no_rediscovery', 'readback_mismatch', 'manual_recovery']];
    }

    #[DataProvider('replayOutcomes')]
    public function test_post_dispatch_failures_never_claim_no_effect_or_retry(string $scenario, string $code, string $recovery): void
    {
        foreach (self::adapters() as [$class, $source]) {
            [$manifest, $plan, $before] = self::bundle($source);
            $transport = new VendorReplay(fn (array $invocation) => VendorReplay::fixture($invocation, $scenario));
            $result = (new $class(fn () => 100))->execute($manifest, $plan, $before, $transport, fn () => null, fn () => false, 1000);
            $this->assertSame('unknown', $result['state']);
            $this->assertSame($code, $result['code']);
            $this->assertFalse($result['no_effect']);
            $this->assertSame($recovery, $result['recovery']['action']);
            $this->assertFalse($result['recovery']['retryable']);
            $this->assertNull($result['readback']);
            $this->assertSame(1, $transport->calls);
        }
    }

    #[DataProvider('adapters')]
    public function test_parser_binds_callback_to_request_and_rejects_unexpected_output(string $class, string $source): void
    {
        foreach (['execution_key', 'invocation_sha256', 'schema_version', 'exit_code', 'elapsed_ms', 'unknown_field'] as $field) {
            [$manifest, $plan, $before] = self::bundle($source);
            $transport = new VendorReplay(function (array $invocation) use ($field): array {
                $reply = VendorReplay::fixture($invocation);
                $reply[$field] = $field === 'exit_code' ? 1 : ($field === 'elapsed_ms' ? -1 : 'wrong');

                return $reply;
            });
            $result = (new $class(fn () => 100))->execute($manifest, $plan, $before, $transport, fn () => null, fn () => false, 1000);
            $this->assertSame('unknown', $result['state']);
            $this->assertSame('malformed_result', $result['code']);
            $this->assertFalse($result['no_effect']);
        }
    }

    #[DataProvider('adapters')]
    public function test_untrusted_streams_are_redacted_and_exception_messages_never_escape(string $class, string $source): void
    {
        [$manifest, $plan, $before] = self::bundle($source);
        $private = 'untrusted-private-tool-output';
        $transport = new VendorReplay(function (array $invocation) use ($private): array {
            $reply = VendorReplay::fixture($invocation);
            $reply['stdout'] = $private;
            $reply['stderr'] = $private;

            return $reply;
        });
        $adapter = new $class(fn () => 100);
        $result = $adapter->execute($manifest, $plan, $before, $transport, fn () => null, fn () => false, 1000);
        $this->assertSame('verified', $result['state']);
        $this->assertStringNotContainsString($private, json_encode($result));
        $this->assertSame(['[redacted]', '[redacted]'], array_column($result['artifacts'], 'content'));
        $transport = new VendorReplay(function () use ($private): never {
            throw new \RuntimeException($private);
        });
        $result = $adapter->execute($manifest, $plan, $before, $transport, fn () => null, fn () => false, 1000);
        $this->assertSame('unknown', $result['state']);
        $this->assertFalse($result['no_effect']);
        $this->assertStringNotContainsString($private, json_encode($result));
    }

    #[DataProvider('adapters')]
    public function test_fresh_guard_and_deadline_after_callback_preserve_possible_effect(string $class, string $source): void
    {
        foreach (['timeout', 'cancelled', 'authorization'] as $mode) {
            [$manifest, $plan, $before] = self::bundle($source);
            $time = 100;
            $cancelled = false;
            $returned = false;
            $transport = new VendorReplay(function (array $invocation) use ($mode, &$time, &$cancelled, &$returned): array {
                $returned = true;
                $time = $mode === 'timeout' ? 1001 : 100;
                $cancelled = $mode === 'cancelled';

                return VendorReplay::fixture($invocation);
            });
            $clock = function () use (&$time): int {
                return $time;
            };
            $guard = function () use (&$returned, $mode): void {
                if ($returned && $mode === 'authorization') {
                    throw new WorkflowFailure('unauthorized');
                }
            };
            $check = function () use (&$cancelled): bool {
                return $cancelled;
            };
            $result = (new $class($clock))->execute($manifest, $plan, $before, $transport, $guard, $check, 1000);
            $this->assertSame('unknown', $result['state']);
            $this->assertFalse($result['no_effect']);
            $this->assertSame($mode === 'authorization' ? 'unauthorized' : $mode, $result['code']);
        }
    }

    #[DataProvider('adapters')]
    public function test_duplicate_delivery_uses_session_marker_without_dispatching_again(string $class, string $source): void
    {
        [$manifest, $plan, $before] = self::bundle($source);
        $completed = false;
        $guard = function () use (&$completed): void {
            if ($completed) {
                throw new WorkflowFailure('changed_plan', noEffect: true);
            }
        };
        $adapter = new $class(fn () => 100);
        $transport = new VendorReplay;
        $this->assertSame('verified', $adapter->execute($manifest, $plan, $before, $transport, $guard, fn () => false, 1000)['state']);
        $completed = true;
        $result = $adapter->execute($manifest, $plan, $before, $transport, $guard, fn () => false, 1000);
        $this->assertSame('blocked', $result['state']);
        $this->assertSame('changed_plan', $result['code']);
        $this->assertTrue($result['no_effect']);
        $this->assertSame(1, $transport->calls);
    }

    #[DataProvider('adapters')]
    public function test_rediscovery_accepts_new_single_ip_only_with_retained_identity_and_exact_artifact(string $class, string $source): void
    {
        foreach (['ip', 'serial', 'controller', 'hash', 'board', 'distributor'] as $field) {
            [$manifest, $plan, $before] = self::bundle($source);
            $transport = new VendorReplay(function (array $invocation) use ($field): array {
                $reply = VendorReplay::fixture($invocation);
                $reply['readback']['identity']['ip_address'] = '192.0.2.9';
                if ($field === 'serial') {
                    $reply['readback']['identity']['serial_number'] = 'swapped';
                }
                if ($field === 'controller') {
                    $reply['readback']['identity']['controller_id'] = 'swapped';
                }
                if ($field === 'hash') {
                    $reply['readback']['firmware']['sha256'] = str_repeat('0', 64);
                }
                if ($field === 'board') {
                    $reply['readback']['firmware']['control_board'] = 'swapped';
                }
                if ($field === 'distributor') {
                    $reply['readback']['firmware']['distributor'] = 'swapped';
                }

                return $reply;
            });
            $result = (new $class(fn () => 100))->execute($manifest, $plan, $before, $transport, fn () => null, fn () => false, 1000);
            $this->assertSame($field === 'ip' ? 'verified' : 'unknown', $result['state']);
            if ($field === 'ip') {
                $this->assertSame('192.0.2.9', $result['readback']['identity']['ip_address']);
            }
            $this->assertFalse($result['no_effect']);
        }
    }

    public function test_hashcore_accepts_only_verified_stock_intermediate_and_braiins_requires_braiins_source(): void
    {
        [$manifest, $plan, $before] = self::bundle('braiins');
        $hashcore = new HashcoreAdapter(fn () => 100);
        $transport = new VendorReplay;
        $result = $hashcore->execute($manifest, $plan, $before, $transport, fn () => null, fn () => false, 1000);
        $this->assertSame('blocked', $result['state']);
        $this->assertSame(0, $transport->calls);
        $restored = (new BraiinsAdapter(fn () => 100))->execute($manifest, $plan, $before, new VendorReplay, fn () => null, fn () => false, 1000);
        $before = array_replace($before, $restored['readback']);
        $installed = $hashcore->execute($manifest, $plan, $before, new VendorReplay, fn () => null, fn () => false, 1000);
        $this->assertSame('verified', $installed['state']);
        [$manifest, $plan, $before] = self::bundle('vnish');
        $this->assertSame('verified', $hashcore->execute($manifest, $plan, $before, new VendorReplay, fn () => null, fn () => false, 1000)['state']);
        $result = (new BraiinsAdapter(fn () => 100))->execute($manifest, $plan, $before, new VendorReplay, fn () => null, fn () => false, 1000);
        $this->assertSame('blocked', $result['state']);
    }

    public function test_verified_stock_rediscovery_updates_the_next_exact_install_location(): void
    {
        [$manifest, $plan, $before] = self::bundle('braiins');
        $restore = new BraiinsAdapter(fn () => 100);
        $install = new HashcoreAdapter(fn () => 100);
        $transport = new VendorReplay(function (array $invocation): array {
            $reply = VendorReplay::fixture($invocation);
            $reply['readback']['identity']['ip_address'] = '192.0.2.9';

            return $reply;
        });
        $restored = $restore->execute($manifest, $plan, $before, $transport, fn () => null, fn () => false, 1000);
        $this->assertSame('verified', $restored['state']);
        $before = array_replace($before, $restored['readback']);
        $invocation = $install->plan($manifest, $plan, $before);
        $this->assertSame('192.0.2.9', $invocation['target']['ip_address']);
        $installed = $install->execute($manifest, $plan, $before, $transport, fn () => null, fn () => false, 1000);
        $this->assertSame('verified', $installed['state']);
        $this->assertSame(2, $transport->calls);
    }

    public function test_malformed_firmware_readback_requires_manual_recovery(): void
    {
        foreach ([['stock', HashcoreAdapter::class], ['braiins', BraiinsAdapter::class]] as [$source, $class]) {
            [$manifest, $plan, $before] = self::bundle($source);
            foreach (['scalar', 'missing-hash'] as $shape) {
                $transport = new VendorReplay(function (array $invocation) use ($shape): array {
                    $reply = VendorReplay::fixture($invocation);
                    if ($shape === 'scalar') {
                        $reply['readback']['firmware'] = false;
                    } else {
                        unset($reply['readback']['firmware']['sha256']);
                    }

                    return $reply;
                });
                $result = (new $class(fn () => 100))->execute($manifest, $plan, $before, $transport, fn () => null, fn () => false, 1000);
                $this->assertSame('unknown', $result['state']);
                $this->assertSame('malformed_result', $result['code']);
                $this->assertSame('manual_recovery', $result['recovery']['action']);
                $this->assertFalse($result['no_effect']);
            }
        }
    }

    public static function malformedIdentityReadbacks(): array
    {
        return ['MAC array' => ['mac_address', []], 'serial array' => ['serial_number', []],
            'controller boolean' => ['controller_id', false], 'invalid identifier' => ['serial_number', 'invalid serial']];
    }

    #[DataProvider('malformedIdentityReadbacks')]
    public function test_malformed_identity_readback_requires_manual_recovery_without_repeat_dispatch(string $field, mixed $value): void
    {
        foreach (self::adapters() as [$class, $source]) {
            [$manifest, $plan, $before] = self::bundle($source);
            $completed = false;
            $guard = function () use (&$completed): void {
                if ($completed) {
                    throw new WorkflowFailure('changed_plan', noEffect: true);
                }
            };
            $transport = new VendorReplay(function (array $invocation) use ($field, $value): array {
                $reply = VendorReplay::fixture($invocation);
                $reply['readback']['identity'][$field] = $value;

                return $reply;
            });
            $adapter = new $class(fn () => 100);
            $result = $adapter->execute($manifest, $plan, $before, $transport, $guard, fn () => false, 1000);
            $this->assertSame('unknown', $result['state']);
            $this->assertSame('malformed_result', $result['code']);
            $this->assertSame('manual_recovery', $result['recovery']['action']);
            $this->assertFalse($result['recovery']['retryable']);
            $this->assertFalse($result['no_effect']);
            $this->assertNull($result['readback']);
            $this->assertSame(1, $transport->calls);
            $completed = true;
            $duplicate = $adapter->execute($manifest, $plan, $before, $transport, $guard, fn () => false, 1000);
            $this->assertSame('blocked', $duplicate['state']);
            $this->assertSame('changed_plan', $duplicate['code']);
            $this->assertTrue($duplicate['no_effect']);
            $this->assertSame(1, $transport->calls);
        }
    }

    #[DataProvider('adapters')]
    public function test_valid_and_nullable_identity_readbacks_remain_supported(string $class, string $source): void
    {
        foreach ([false, true] as $nullable) {
            [$manifest, $plan, $before] = self::bundle($source);
            if ($nullable) {
                foreach (['serial_number', 'controller_id'] as $field) {
                    $manifest['expected'][$field] = $before['identity'][$field] = null;
                }
            }
            $transport = new VendorReplay(function (array $invocation): array {
                $reply = VendorReplay::fixture($invocation);
                $reply['readback']['identity']['mac_address'] = '02:00:00:00:00:01';

                return $reply;
            });
            $result = (new $class(fn () => 100))->execute($manifest, $plan, $before, $transport, fn () => null, fn () => false, 1000);
            $this->assertSame('verified', $result['state']);
            $this->assertNull($result['code']);
            $this->assertSame('none', $result['recovery']['action']);
            $this->assertFalse($result['no_effect']);
            $this->assertSame($manifest['expected']['serial_number'], $result['readback']['identity']['serial_number']);
            $this->assertSame($manifest['expected']['controller_id'], $result['readback']['identity']['controller_id']);
            $this->assertSame(1, $transport->calls);
        }
    }

    #[DataProvider('adapters')]
    public function test_unrelated_invalid_argument_is_not_classified_as_malformed_readback(string $class, string $source): void
    {
        [$manifest, $plan, $before] = self::bundle($source);
        $transport = new VendorReplay(function (): never {
            throw new \InvalidArgumentException('Synthetic callback failure.');
        });
        $result = (new $class(fn () => 100))->execute($manifest, $plan, $before, $transport, fn () => null, fn () => false, 1000);
        $this->assertSame('unknown', $result['state']);
        $this->assertSame('internal_error', $result['code']);
        $this->assertSame('reconcile', $result['recovery']['action']);
        $this->assertFalse($result['no_effect']);
        $this->assertSame(1, $transport->calls);
    }
}
