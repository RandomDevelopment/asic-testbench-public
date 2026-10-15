<?php

namespace Tests\Unit;

use App\Domain\CanonicalJson;
use App\Domain\TargetManifest;
use App\Domain\WorkflowFailure;
use App\Infrastructure\Firmware\VerifiedTransition;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\FirmwareProof;

class VerifiedFirmwareTest extends TestCase
{
    private function target(array $proof): array
    {
        $document = json_decode($proof['manifest']->document, true);
        $run = (object) ['id' => $document['workflow_id'], 'version' => 2, 'miner_id' => $document['miner_id'], 'chassis_id' => $document['chassis_id'], 'slot_id' => $document['slot_id'], 'target_snapshot' => json_encode(['controller_id' => $document['controller_id'], 'site_id' => $document['site_id']])];

        return [$run, $document['expected']];
    }

    public function test_verified_retained_proof_changes_only_current_firmware_and_preserves_source_history(): void
    {
        $proof = FirmwareProof::bundle();
        [$run, $canonical] = $this->target($proof);
        $before = serialize($proof);
        $expected = VerifiedTransition::expected($run, $canonical, $proof, FirmwareProof::KEY);
        $this->assertSame(array_replace($canonical, ['firmware_family' => 'vnish', 'firmware_version' => 'synthetic-2.0']), $expected);
        $this->assertSame($before, serialize($proof));
        $this->assertSame('synthetic-1.0', $canonical['firmware_version']);
        $this->expectException(WorkflowFailure::class);
        TargetManifest::assertMatches($canonical, $expected);
    }

    public function test_legacy_attempt_seconds_can_bind_retained_millisecond_sources_without_new_write_authority(): void
    {
        $proof = FirmwareProof::bundle();
        [$run, $canonical] = $this->target($proof);
        $proof['attempt']->started_at = '1970-01-01 00:00:00.000';
        $proof['attempt']->finished_at = '1970-01-01 00:00:00.000';
        $expected = VerifiedTransition::expected($run, $canonical, $proof, FirmwareProof::KEY);
        $this->assertSame('synthetic-2.0', $expected['firmware_version']);
        $this->assertSame($canonical['ip_address'], $expected['ip_address']);
    }

    public static function damagedProofs(): array
    {
        return array_map(fn (string $mode) => [$mode], ['unknown', 'signature', 'plan', 'receipt-version', 'result-version', 'stages', 'mutation-hash', 'verification-hash', 'raw-hash', 'raw-owner', 'agent-owner', 'agent-hash', 'foreign-run', 'foreign-controller', 'canonical-ip', 'canonical-mac', 'wrong-destination', 'stale-read', 'future-read']);
    }

    #[DataProvider('damagedProofs')]
    public function test_nonverified_tampered_stale_or_foreign_proof_cannot_authorize_a_new_expectation(string $mode): void
    {
        $proof = FirmwareProof::bundle();
        [$run, $canonical] = $this->target($proof);
        if ($mode === 'unknown') {
            $proof['attempt']->state = 'unknown';
        }
        if ($mode === 'signature') {
            $proof['manifest']->signature = str_repeat('0', 64);
        }
        if ($mode === 'plan') {
            $proof['plan']['request']['configuration']['settings']['ignore_broken_sensors'] = true;
        }
        if (in_array($mode, ['receipt-version', 'result-version', 'stages'], true)) {
            $receipt = json_decode($proof['effect']->receipt, true);
            if ($mode === 'receipt-version') {
                $receipt['adapter_version'] = 'other';
            }
            if ($mode === 'result-version') {
                $receipt['firmware_result']['driver_version'] = 'other';
            }
            if ($mode === 'stages') {
                array_pop($receipt['firmware_result']['stages']);
            }
            $proof['effect']->receipt = CanonicalJson::encode($receipt);
            $proof['mutation']->document = $proof['effect']->receipt;
            $proof['mutation']->content_hash = hash('sha256', $proof['mutation']->document);
        }
        if ($mode === 'mutation-hash') {
            $proof['mutation']->content_hash = str_repeat('0', 64);
        }
        if ($mode === 'verification-hash') {
            $proof['verification']->content_hash = str_repeat('0', 64);
        }
        if ($mode === 'raw-hash') {
            $proof['read']->content_hash = str_repeat('0', 64);
        }
        if ($mode === 'raw-owner') {
            $proof['read']->workflow_id = '01ARZ3NDEKTSV4RRFFQ69G5FAY';
        }
        if ($mode === 'agent-owner') {
            $proof['agent_read']->workflow_id = '01ARZ3NDEKTSV4RRFFQ69G5FAY';
        }
        if ($mode === 'agent-hash') {
            $proof['agent_read']->document = '{}';
        }
        if ($mode === 'foreign-run') {
            $run->id = '01ARZ3NDEKTSV4RRFFQ69G5FAY';
        }
        if ($mode === 'foreign-controller') {
            $run->target_snapshot = json_encode(['controller_id' => '01ARZ3NDEKTSV4RRFFQ69G5FAY', 'site_id' => $run->id]);
        }
        if ($mode === 'canonical-ip') {
            $canonical['ip_address'] = '192.0.2.2';
        }
        if ($mode === 'canonical-mac') {
            $canonical['mac_address'] = '020000000002';
        }
        if ($mode === 'wrong-destination') {
            $read = json_decode($proof['read']->document, true);
            $read['firmware']['version'] = 'wrong';
            $proof['read']->document = CanonicalJson::encode($read);
            $proof['read']->content_hash = hash('sha256', $proof['read']->document);
            $verification = json_decode($proof['verification']->document, true);
            $verification['evidence']['sha256'] = $proof['read']->content_hash;
            $proof['verification']->document = CanonicalJson::encode($verification);
            $proof['verification']->content_hash = hash('sha256', $proof['verification']->document);
        }
        if ($mode === 'stale-read') {
            $proof['read']->recorded_at = '1969-12-31 23:59:59.001';
        }
        if ($mode === 'future-read') {
            $proof['read']->recorded_at = '1970-01-01 00:00:01.100';
        }
        $this->expectException(WorkflowFailure::class);
        VerifiedTransition::expected($run, $canonical, $proof, FirmwareProof::KEY);
    }
}
