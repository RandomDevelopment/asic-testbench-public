<?php

namespace Tests\Unit;

use App\Domain\FirmwarePlan;
use App\Domain\WorkflowFailure;
use App\Infrastructure\Firmware\FakeDriver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class FirmwareResultContractTest extends TestCase
{
    public static function alteredResults(): array
    {
        return ['duplicate stage' => ['duplicate'], 'out of order' => ['order'], 'missing final readback' => ['missing'], 'foreign evidence' => ['evidence'], 'missing reconciliation evidence' => ['reconciliation']];
    }

    #[DataProvider('alteredResults')]
    public function test_incomplete_or_altered_result_cannot_claim_verification(string $change): void
    {
        $plan = FirmwarePlan::build(FirmwareDriverTest::request());
        $manifest = FirmwareDriverTest::manifest($plan);
        $session = new MemoryFirmwareSession($manifest);
        $driver = new FakeDriver(fn () => 100);
        $result = $driver->execute($manifest, $plan, $session, fn () => false, 1000);
        $this->assertSame('verified', $result['state']);
        if ($change === 'duplicate') {
            $result['stages'][1] = $result['stages'][0];
        } elseif ($change === 'order') {
            [$result['stages'][0], $result['stages'][1]] = [$result['stages'][1], $result['stages'][0]];
        } elseif ($change === 'missing') {
            array_pop($result['stages']);
            array_pop($result['evidence']);
        } elseif ($change === 'evidence') {
            $result['evidence'][0]['sha256'] = str_repeat('0', 64);
        } else {
            $result = $driver->reconcile($manifest, $plan, $session, fn () => false, 1000);
            $result['evidence'] = [];
        }
        $this->expectException(WorkflowFailure::class);
        FirmwarePlan::result($result);
    }
}
