<?php

namespace Tests\Unit;

use App\Infrastructure\Firmware\FakeDriver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class FirmwareMutationReadinessTest extends TestCase
{
    public static function readinessChanges(): array
    {
        $cases = [];
        foreach ([['braiins', 'verify_stock', 1], ['stock', 'verify_destination', 1], ['stock', 'pool_replace', 2]] as [$source, $stage, $writes]) {
            foreach (['unknown boot' => ['boot_complete' => null], 'false boot' => ['boot_complete' => false], 'untyped boot' => ['boot_complete' => 1], 'unknown capabilities' => ['capabilities' => null], 'missing capability' => ['capabilities' => ['pools' => true]], 'false capability' => ['capabilities' => ['pools' => true, 'settings' => false]], 'untyped capability' => ['capabilities' => ['pools' => true, 'settings' => 1]], 'unknown extra flag' => ['capabilities' => ['pools' => true, 'settings' => true, 'other' => null]]] as $name => $flags) {
                $cases[$stage.' '.$name] = [$source, $stage, $writes, $flags];
            }
        }

        return $cases;
    }

    #[DataProvider('readinessChanges')]
    public function test_each_mutation_rejects_new_unknown_readiness_after_verified_rediscovery(string $source, string $stage, int $writes, array $flags): void
    {
        $driver = new FakeDriver(fn () => 100);
        $plan = $driver->plan(FirmwareDriverTest::request($source));
        $session = new MemoryFirmwareSession(FirmwareDriverTest::manifest($plan));
        $session->afterRecord = function (array $event) use ($session, $stage, $flags): void {
            if ($event['stage'] === $stage) {
                $session->observation = array_replace($session->observation, $flags);
            }
        };
        $result = $driver->execute(FirmwareDriverTest::manifest($plan), $plan, $session, fn () => false, 1000);
        $this->assertSame($writes, $session->writes, 'The next mutation must not run with explicit unknown readiness.');
        $this->assertSame('unknown', $result['state']);
        $this->assertSame('readback_mismatch', $result['code']);
        $this->assertFalse($result['no_effect']);
    }
}
