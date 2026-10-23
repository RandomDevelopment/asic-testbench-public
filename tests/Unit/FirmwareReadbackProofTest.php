<?php

namespace Tests\Unit;

use App\Domain\CanonicalJson;
use App\Domain\WorkflowFailure;
use App\Infrastructure\Firmware\VerifiedTransition;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\FirmwareProof;

class FirmwareReadbackProofTest extends TestCase
{
    public static function freshnessCases(): array
    {
        return [['fresh'], ['stale'], ['future'], ['unknown-boot'], ['unknown-capabilities'], ['partial-metadata']];
    }

    #[DataProvider('freshnessCases')]
    public function test_new_readback_proof_requires_complete_fresh_evidence(string $mode): void
    {
        $proof = FirmwareProof::bundle();
        $manifest = json_decode($proof['manifest']->document, true);
        $run = (object) ['id' => $manifest['workflow_id'], 'version' => 2, 'miner_id' => $manifest['miner_id'], 'chassis_id' => $manifest['chassis_id'], 'slot_id' => $manifest['slot_id'], 'target_snapshot' => json_encode(['controller_id' => $manifest['controller_id'], 'site_id' => $manifest['site_id']])];
        $body = json_decode($proof['read']->document, true) + ['observed_at_ms' => 100, 'not_before_ms' => 100, 'deadline_ms' => 1000, 'boot_complete' => true, 'capabilities' => ['pools' => true, 'settings' => true]];
        if ($mode === 'stale') {
            $body['observed_at_ms'] = 99;
        } elseif ($mode === 'future') {
            $body['observed_at_ms'] = 1001;
        } elseif ($mode === 'unknown-boot') {
            $body['boot_complete'] = null;
        } elseif ($mode === 'unknown-capabilities') {
            $body['capabilities']['pools'] = null;
        } elseif ($mode === 'partial-metadata') {
            unset($body['deadline_ms']);
        }
        $proof['read']->document = CanonicalJson::encode($body);
        $proof['read']->content_hash = hash('sha256', $proof['read']->document);
        $verification = json_decode($proof['verification']->document, true);
        $verification['evidence']['sha256'] = $proof['read']->content_hash;
        $proof['verification']->document = CanonicalJson::encode($verification);
        $proof['verification']->content_hash = hash('sha256', $proof['verification']->document);
        if ($mode !== 'fresh') {
            $this->expectException(WorkflowFailure::class);
            $this->expectExceptionMessage('invalid_manifest');
        }
        $expected = VerifiedTransition::expected($run, $manifest['expected'], $proof, FirmwareProof::KEY);
        $this->assertSame('synthetic-2.0', $expected['firmware_version']);
    }

    public static function retainedTimeCases(): array
    {
        return [['outside-attempt'], ['after-attempt-deadline'], ['upstream-future'], ['upstream-stale'], ['read-before-observation'], ['read-after-attempt'], ['verification-before-read'], ['before-attempt'], ['legacy-seconds']];
    }

    #[DataProvider('retainedTimeCases')]
    public function test_new_metadata_is_bound_to_real_attempt_and_source_recording_times(string $mode): void
    {
        $proof = FirmwareProof::bundle();
        $manifest = json_decode($proof['manifest']->document, true);
        $body = json_decode($proof['read']->document, true) + ['observed_at_ms' => 100, 'not_before_ms' => 100, 'deadline_ms' => 1000, 'boot_complete' => true, 'capabilities' => ['pools' => true, 'settings' => true]];
        if ($mode === 'outside-attempt') {
            $body['observed_at_ms'] = $body['not_before_ms'] = 25000;
            $body['deadline_ms'] = 26000;
        } elseif ($mode === 'after-attempt-deadline') {
            $proof['attempt']->deadline_at = '1970-01-01 00:00:00.099';
        } elseif ($mode === 'upstream-future') {
            $proof['agent_read']->recorded_at = '1970-01-01 00:00:00.999';
        } elseif ($mode === 'upstream-stale') {
            $proof['agent_read']->recorded_at = '1970-01-01 00:00:00.099';
        } elseif ($mode === 'read-before-observation') {
            $proof['read']->recorded_at = '1970-01-01 00:00:00.099';
        } elseif ($mode === 'read-after-attempt') {
            $proof['read']->recorded_at = '1970-01-01 00:00:00.999';
        } elseif ($mode === 'verification-before-read') {
            $proof['verification']->recorded_at = '1970-01-01 00:00:00.099';
        } elseif ($mode === 'before-attempt') {
            $proof['attempt']->started_at = '1970-01-01 00:00:00.101';
        } elseif ($mode === 'legacy-seconds') {
            $proof['attempt']->started_at = $proof['attempt']->finished_at = '1970-01-01 00:00:00.000';
        }
        $this->read($proof, $body);
        if ($mode !== 'legacy-seconds') {
            $this->expectException(WorkflowFailure::class);
            $this->expectExceptionMessage('invalid_manifest');
        }
        $expected = VerifiedTransition::expected($this->workflowRun($manifest), $manifest['expected'], $proof, FirmwareProof::KEY);
        $this->assertSame('synthetic-2.0', $expected['firmware_version']);
    }

    public function test_reviewed_new_ip_can_use_retained_proof_without_rewriting_historical_source(): void
    {
        $proof = FirmwareProof::bundle();
        $manifest = json_decode($proof['manifest']->document, true);
        $original = $proof['manifest']->document;
        $agent = json_decode($proof['agent_read']->document, true);
        $agent['ip_address'] = '192.0.2.25';
        $proof['agent_read']->document = CanonicalJson::encode($agent);
        $proof['agent_read']->content_hash = hash('sha256', $proof['agent_read']->document);
        $body = json_decode($proof['read']->document, true);
        $body['identity']['ip_address'] = '192.0.2.25';
        $body['agent_evidence']['sha256'] = $proof['agent_read']->content_hash;
        $this->read($proof, $body);
        foreach (['192.0.2.1', '192.0.2.99'] as $unreviewed) {
            try {
                VerifiedTransition::expected($this->workflowRun($manifest), array_replace($manifest['expected'], ['ip_address' => $unreviewed]), $proof, FirmwareProof::KEY);
                $this->fail('The final location must equal the reviewed current location.');
            } catch (WorkflowFailure $failure) {
                $this->assertSame('invalid_manifest', $failure->getMessage());
            }
        }
        $canonical = array_replace($manifest['expected'], ['ip_address' => '192.0.2.25']);
        $expected = VerifiedTransition::expected($this->workflowRun($manifest), $canonical, $proof, FirmwareProof::KEY);
        $this->assertSame('192.0.2.25', $expected['ip_address']);
        $this->assertSame('synthetic-2.0', $expected['firmware_version']);
        $this->assertSame($original, $proof['manifest']->document);
    }

    private function read(array $proof, array $body): void
    {
        $proof['read']->document = CanonicalJson::encode($body);
        $proof['read']->content_hash = hash('sha256', $proof['read']->document);
        $verification = json_decode($proof['verification']->document, true);
        $verification['evidence']['sha256'] = $proof['read']->content_hash;
        $proof['verification']->document = CanonicalJson::encode($verification);
        $proof['verification']->content_hash = hash('sha256', $proof['verification']->document);
    }

    private function workflowRun(array $manifest): \stdClass
    {
        return (object) ['id' => $manifest['workflow_id'], 'version' => 2, 'miner_id' => $manifest['miner_id'], 'chassis_id' => $manifest['chassis_id'], 'slot_id' => $manifest['slot_id'], 'target_snapshot' => json_encode(['controller_id' => $manifest['controller_id'], 'site_id' => $manifest['site_id']])];
    }
}
