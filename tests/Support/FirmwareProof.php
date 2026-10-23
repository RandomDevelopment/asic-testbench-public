<?php

namespace Tests\Support;

use App\Domain\CanonicalJson;
use App\Domain\FirmwarePlan;
use App\Domain\TargetManifest;
use App\Infrastructure\Firmware\FakeDriver;
use App\Infrastructure\Firmware\ReplayFirmware;
use Tests\Unit\FirmwareDriverTest;
use Tests\Unit\MemoryFirmwareSession;

class FirmwareProof
{
    public const KEY = '0123456789abcdef0123456789abcdef';

    public static function bundle(): array
    {
        $plan = FirmwarePlan::build(FirmwareDriverTest::request());
        $document = FirmwareDriverTest::manifest($plan);
        $document['payload_hash'] = TargetManifest::payloadHash($plan, self::KEY);
        $session = new MemoryFirmwareSession($document);
        $result = (new FakeDriver(fn () => 100))->execute($document, $plan, $session, fn () => false, 1000);
        $receipt = ['acknowledged' => true, 'manifest_id' => $document['id'], 'action' => 'firmware', 'adapter_version' => ReplayFirmware::VERSION, 'firmware_result' => $result];
        $identity = $session->observation['identity'];
        $poolsHash = TargetManifest::payloadHash($plan['request']['configuration']['pools'], self::KEY);
        $settingsHash = TargetManifest::payloadHash($plan['request']['configuration']['settings'], self::KEY);
        $agent = $identity + ['pools_hash' => $poolsHash, 'settings_hash' => $settingsHash];
        $agentRow = self::artifact('01ARZ3NDEKTSV4RRFFQ69G5FAW', $document['workflow_id'], 'observation', $agent);
        $agentReference = ['ref' => 'target-read-artifacts/'.$agentRow->id, 'sha256' => $agentRow->content_hash, 'source_class' => 'synthetic', 'parser_version' => 'replay-target-read-1.0'];
        $read = ['identity' => $identity, 'firmware' => $session->observation['firmware'], 'pools_hash' => $poolsHash, 'settings_hash' => $settingsHash, 'agent_evidence' => $agentReference];
        $readRow = self::artifact('01ARZ3NDEKTSV4RRFFQ69G5FAX', $document['workflow_id'], 'firmware_observation', $read);
        $reference = ['ref' => 'target-read-artifacts/'.$readRow->id, 'sha256' => $readRow->content_hash, 'source_class' => 'synthetic', 'parser_version' => ReplayFirmware::VERSION];
        $record = fn (array $data, string $phase) => (object) ['manifest_id' => $document['id'], 'phase' => $phase, 'document' => CanonicalJson::encode($data), 'content_hash' => hash('sha256', CanonicalJson::encode($data)), 'recorded_at' => '1970-01-01 00:00:00.100'];

        return [
            'manifest' => (object) ['id' => $document['id'], 'workflow_id' => $document['workflow_id'], 'idempotency_key' => $document['idempotency_key'], 'document' => CanonicalJson::encode($document), 'signature' => TargetManifest::sign($document, self::KEY)],
            'plan' => $plan,
            'attempt' => (object) ['manifest_id' => $document['id'], 'state' => 'verified', 'code' => null, 'started_at' => '1970-01-01 00:00:00.099', 'finished_at' => '1970-01-01 00:00:00.101', 'deadline_at' => '1970-01-01 00:00:01.000'],
            'effect' => (object) ['manifest_id' => $document['id'], 'receipt' => CanonicalJson::encode($receipt)],
            'mutation' => $record($receipt, 'mutation'),
            'verification' => $record(['schema_version' => FirmwarePlan::VERSION, 'state' => 'verified', 'evidence' => $reference], 'firmware_verification'),
            'read' => $readRow,
            'agent_read' => $agentRow,
        ];
    }

    public static function target(array $proof): array
    {
        $document = json_decode($proof['manifest']->document, true);
        $run = (object) ['id' => $document['workflow_id'], 'version' => 2, 'miner_id' => $document['miner_id'], 'chassis_id' => $document['chassis_id'], 'slot_id' => $document['slot_id'], 'target_snapshot' => json_encode(['controller_id' => $document['controller_id'], 'site_id' => $document['site_id']])];

        return [$run, $document['expected']];
    }

    public static function replaceReadback(array $proof, array $body): void
    {
        $proof['read']->document = CanonicalJson::encode($body);
        $proof['read']->content_hash = hash('sha256', $proof['read']->document);
        $verification = json_decode($proof['verification']->document, true);
        $verification['evidence']['sha256'] = $proof['read']->content_hash;
        $proof['verification']->document = CanonicalJson::encode($verification);
        $proof['verification']->content_hash = hash('sha256', $proof['verification']->document);
    }

    private static function artifact(string $id, string $workflowId, string $operation, array $body): \stdClass
    {
        $json = CanonicalJson::encode($body);

        return (object) ['id' => $id, 'workflow_id' => $workflowId, 'operation' => $operation, 'document' => $json, 'content_hash' => hash('sha256', $json), 'recorded_at' => '1970-01-01 00:00:00.100'];
    }
}
