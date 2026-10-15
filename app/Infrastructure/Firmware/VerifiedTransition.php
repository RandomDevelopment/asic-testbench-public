<?php

namespace App\Infrastructure\Firmware;

use App\Domain\CanonicalJson;
use App\Domain\FirmwarePlan;
use App\Domain\TargetManifest;
use App\Domain\WorkflowFailure;
use App\Infrastructure\MinerAgent\Contract;
use Illuminate\Support\Carbon;
use Throwable;

final class VerifiedTransition
{
    /** @param array<string, mixed> $canonical
     * @param  array<string, mixed>  $proof
     * @return array<string, mixed>
     */
    public static function expected(\stdClass $run, array $canonical, array $proof, string $key): array
    {
        try {
            $manifest = $proof['manifest'];
            $document = json_decode($manifest->document, true, flags: JSON_THROW_ON_ERROR);
            TargetManifest::validate($document);
            $snapshot = json_decode($run->target_snapshot, true, flags: JSON_THROW_ON_ERROR);
            if ($manifest->id !== $document['id'] || $manifest->workflow_id !== $run->id || $document['workflow_id'] !== $run->id || $manifest->idempotency_key !== $document['idempotency_key'] || ! hash_equals(TargetManifest::sign($document, $key), $manifest->signature) || $document['workflow_version'] > $run->version) {
                throw new WorkflowFailure('invalid_manifest');
            }
            foreach (['miner_id' => $run->miner_id, 'chassis_id' => $run->chassis_id, 'slot_id' => $run->slot_id, 'controller_id' => $snapshot['controller_id'], 'site_id' => $snapshot['site_id']] as $field => $value) {
                if ($document[$field] !== $value) {
                    throw new WorkflowFailure('target_mismatch');
                }
            }
            TargetManifest::assertMatches($document['expected'], array_replace($canonical, ['firmware_family' => $document['expected']['firmware_family'], 'firmware_version' => $document['expected']['firmware_version']]));
            $attempt = $proof['attempt'];
            if ($attempt->manifest_id !== $manifest->id || $attempt->state !== 'verified' || $attempt->code !== null || $attempt->finished_at === null || $proof['effect']->manifest_id !== $manifest->id) {
                throw new WorkflowFailure('invalid_manifest');
            }
            $plan = $proof['plan'];
            (new FakeDriver)->validate($document, $plan);
            if (! hash_equals(TargetManifest::payloadHash($plan, $key), $document['payload_hash'])) {
                throw new WorkflowFailure('invalid_manifest');
            }
            $receipt = json_decode($proof['effect']->receipt, true, flags: JSON_THROW_ON_ERROR);
            $result = $receipt['firmware_result'];
            FirmwarePlan::result($result);
            $required = ['acknowledged' => true, 'manifest_id' => $manifest->id, 'action' => 'firmware', 'adapter_version' => ReplayFirmware::VERSION, 'firmware_result' => $result];
            if (CanonicalJson::encode($receipt) !== CanonicalJson::encode($required) || $result['state'] !== 'verified' || $result['mode'] !== 'synthetic' || $result['no_effect'] !== false || $result['recovery']['action'] !== 'none' || array_column($result['stages'], 'stage') !== $plan['stages']) {
                throw new WorkflowFailure('invalid_manifest');
            }
            if (CanonicalJson::encode(self::event($proof['mutation'], $manifest->id, 'mutation')) !== CanonicalJson::encode($receipt)) {
                throw new WorkflowFailure('invalid_manifest');
            }
            $verification = self::event($proof['verification'], $manifest->id, 'firmware_verification');
            if (array_diff(array_keys($verification), ['schema_version', 'state', 'evidence']) || ($verification['schema_version'] ?? null) !== FirmwarePlan::VERSION || ($verification['state'] ?? null) !== 'verified') {
                throw new WorkflowFailure('invalid_manifest');
            }
            $observed = self::artifact($proof['read'], $verification['evidence'], $run->id, 'firmware_observation', ReplayFirmware::VERSION);
            $keys = ['identity', 'firmware', 'pools_hash', 'settings_hash', 'agent_evidence'];
            if (array_diff(array_keys($observed), $keys) || array_diff($keys, array_keys($observed))) {
                throw new WorkflowFailure('invalid_manifest');
            }
            $agent = self::artifact($proof['agent_read'], $observed['agent_evidence'], $run->id, 'observation', 'replay-target-read-1.0');
            Contract::data('observation', $agent, true);
            TargetManifest::assertMatches($observed['identity'], $agent);
            if ($agent['pools_hash'] !== $observed['pools_hash'] || $agent['settings_hash'] !== $observed['settings_hash']) {
                throw new WorkflowFailure('invalid_manifest');
            }
            $begin = Carbon::parse($attempt->started_at)->getTimestampMs();
            $end = Carbon::parse($attempt->finished_at)->getTimestampMs();
            if ($end < $begin) {
                throw new WorkflowFailure('invalid_manifest');
            }
            // Legacy SQL bindings can discard milliseconds from attempt or source rows.
            $earliest = intdiv($begin, 1000) * 1000;
            $latest = intdiv($end, 1000) * 1000 + 999;
            foreach (['mutation', 'verification', 'read', 'agent_read'] as $record) {
                $recorded = Carbon::parse($proof[$record]->recorded_at)->getTimestampMs();
                if ($recorded < $earliest || $recorded > $latest) {
                    throw new WorkflowFailure('invalid_manifest');
                }
            }
            (new FakeDriver(configurationHash: fn (array $configuration) => TargetManifest::payloadHash($configuration, $key)))->verify($document, $plan, $observed + ['evidence' => $verification['evidence']]);
            $expected = array_replace($canonical, ['firmware_family' => $plan['request']['destination']['family'], 'firmware_version' => $plan['request']['destination']['version']]);
            TargetManifest::assertMatches($expected, $observed['identity']);

            return $expected;
        } catch (Throwable $failure) {
            throw new WorkflowFailure('invalid_manifest', previous: $failure);
        }
    }

    /** @return array<string, mixed> */
    private static function event(\stdClass $row, string $manifestId, string $phase): array
    {
        if ($row->manifest_id !== $manifestId || $row->phase !== $phase || ! hash_equals(hash('sha256', $row->document), $row->content_hash)) {
            throw new WorkflowFailure('invalid_manifest');
        }

        return json_decode($row->document, true, flags: JSON_THROW_ON_ERROR);
    }

    /** @param array<string, mixed> $reference
     * @return array<string, mixed>
     */
    private static function artifact(\stdClass $row, array $reference, string $workflowId, string $operation, string $parser): array
    {
        FirmwarePlan::evidence($reference);
        if ($reference['ref'] !== 'target-read-artifacts/'.$row->id || $reference['parser_version'] !== $parser || $row->workflow_id !== $workflowId || $row->operation !== $operation || ! hash_equals(hash('sha256', $row->document), $row->content_hash) || ! hash_equals($row->content_hash, $reference['sha256'])) {
            throw new WorkflowFailure('invalid_manifest');
        }

        return json_decode($row->document, true, flags: JSON_THROW_ON_ERROR);
    }
}
