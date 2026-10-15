<?php

namespace App\Infrastructure\Firmware;

use App\Domain\CanonicalJson;
use App\Domain\FirmwarePlan;
use App\Domain\TargetManifest;
use App\Domain\WorkflowFailure;
use Closure;
use Illuminate\Support\Facades\DB;

class ReplayFirmware
{
    public const VERSION = 'replay-firmware-1.0';

    public function driver(): FakeDriver
    {
        return new FakeDriver(fn () => now()->getTimestampMs(), fn (array $configuration) => TargetManifest::payloadHash($configuration, (string) config('app.key')));
    }

    /** @param array<string, mixed> $plan */
    public function initialize(string $runId, array $plan): void
    {
        FirmwarePlan::validate($plan);
        $row = DB::table('replay_target_states')->where('workflow_id', $runId)->lockForUpdate()->first();
        if ($row === null) {
            throw new WorkflowFailure('unreachable');
        }
        $state = json_decode($row->state, true, flags: JSON_THROW_ON_ERROR);
        if (! isset($state['firmware'])) {
            // This is explicit synthetic source setup, never firmware detection or live evidence.
            $state['firmware'] = ['family' => $state['identity']['firmware_family'], 'version' => $state['identity']['firmware_version'], 'distributor' => 'synthetic', 'control_board' => 'synthetic-board', 'sha256' => null];
            DB::table('replay_target_states')->where('workflow_id', $runId)->update(['state' => CanonicalJson::encode($state)]);
        }
    }

    /** @param array<string, mixed> $plan
     * @return array<string, mixed>
     */
    public function mutate(\stdClass $manifest, array $plan, Closure $cancelled, int $deadlineMs): array
    {
        $session = new ReplaySession($manifest, $plan);
        $result = $this->driver()->execute(json_decode($manifest->document, true, flags: JSON_THROW_ON_ERROR), $plan, $session, $cancelled, $deadlineMs);
        $session->record($result, 'firmware_result');
        if ($result['state'] !== 'verified') {
            throw new WorkflowFailure($result['code'] ?? 'unknown', noEffect: $result['no_effect']);
        }
        $receipt = ['acknowledged' => true, 'manifest_id' => $manifest->id, 'action' => 'firmware', 'adapter_version' => self::VERSION, 'firmware_result' => $result];
        DB::table('replay_mutation_effects')->insert(['manifest_id' => $manifest->id, 'receipt' => CanonicalJson::encode($receipt), 'recorded_at' => now()]);

        return $receipt;
    }

    /** @param array<string, mixed> $plan
     * @param  array<string, mixed>  $observed
     */
    public function verify(\stdClass $manifest, array $plan, array $observed, Closure $cancelled, int $deadlineMs): void
    {
        $session = new ReplaySession($manifest, $plan);
        $fresh = $session->observe($deadlineMs, $cancelled);
        TargetManifest::assertMatches($observed, $fresh['identity']);
        $this->driver()->verify(json_decode($manifest->document, true, flags: JSON_THROW_ON_ERROR), $plan, $fresh);
        $session->record(['schema_version' => FirmwarePlan::VERSION, 'state' => 'verified', 'evidence' => $fresh['evidence']], 'firmware_verification');
    }
}
