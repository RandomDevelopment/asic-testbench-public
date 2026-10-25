<?php

namespace App\Infrastructure\Firmware;

use App\Domain\CanonicalJson;
use App\Domain\FirmwarePlan;
use App\Domain\TargetManifest;
use App\Domain\WorkflowFailure;
use Closure;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

class ReplayFirmware
{
    public const VERSION = 'replay-firmware-1.0';

    /** @param array<string, mixed> $canonical
     * @return array<string, mixed>
     */
    public function currentExpected(\stdClass $run, array $canonical): array
    {
        $manifest = DB::table('target_manifests')->join('target_attempts', 'target_attempts.manifest_id', '=', 'target_manifests.id')
            ->where('target_manifests.workflow_id', $run->id)->where('target_manifests.document->action', 'firmware')->where('target_attempts.state', 'verified')
            ->orderByDesc('target_attempts.finished_at')->orderByDesc('target_manifests.id')->first(['target_manifests.*']);
        if ($manifest === null) {
            return $canonical;
        }
        try {
            $verification = DB::table('target_evidence')->where('manifest_id', $manifest->id)->where('phase', 'firmware_verification')->orderByDesc('sequence')->first();
            $reference = json_decode($verification->document ?? '{}', true, flags: JSON_THROW_ON_ERROR)['evidence'] ?? [];
            $read = DB::table('target_read_artifacts')->where('id', basename($reference['ref'] ?? ''))->first();
            $body = json_decode($read->document ?? '{}', true, flags: JSON_THROW_ON_ERROR);
            $proof = ['manifest' => $manifest, 'plan' => json_decode(Crypt::decryptString($manifest->encrypted_payload), true, flags: JSON_THROW_ON_ERROR),
                'attempt' => DB::table('target_attempts')->where('manifest_id', $manifest->id)->first(),
                'effect' => DB::table('replay_mutation_effects')->where('manifest_id', $manifest->id)->first(),
                'mutation' => DB::table('target_evidence')->where('manifest_id', $manifest->id)->where('phase', 'mutation')->orderByDesc('sequence')->first(),
                'verification' => $verification, 'read' => $read,
                'agent_read' => DB::table('target_read_artifacts')->where('id', basename($body['agent_evidence']['ref'] ?? ''))->first()];

            return VerifiedTransition::expected($run, $canonical, $proof, (string) config('app.key'));
        } catch (\Throwable $failure) {
            throw new WorkflowFailure('invalid_manifest', previous: $failure);
        }
    }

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
        $session->record(['schema_version' => TransitionEvidence::VERSION, 'policy' => TransitionEvidence::policy(), 'actor_id' => json_decode($manifest->document, true, flags: JSON_THROW_ON_ERROR)['authorization']['actor_id'], 'plan' => $plan, 'target' => json_decode($manifest->document, true, flags: JSON_THROW_ON_ERROR), 'driver_version' => FirmwarePlan::DRIVER, 'started_at_ms' => now()->getTimestampMs()], 'firmware_audit');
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
        $document = json_decode($manifest->document, true, flags: JSON_THROW_ON_ERROR);
        $fresh = (new TransitionReadback(fn () => now()->getTimestampMs()))->observe($session, $document['expected'], $plan['request']['destination'], $cancelled, $deadlineMs, fn (array $event) => $session->recordAudit($event, 'firmware_readback'), function (array $read) use ($observed, $document, $plan): void {
            TargetManifest::assertMatches($observed, $read['identity']);
            $this->driver()->verify($document, $plan, $read);
        });
        $session->record(['schema_version' => FirmwarePlan::VERSION, 'state' => 'verified', 'evidence' => $fresh['evidence']], 'firmware_verification');
    }
}
