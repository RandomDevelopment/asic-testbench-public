<?php

namespace Tests\Database;

use App\Application\ExactTargets;
use App\Application\FirmwareTransitions;
use App\Application\MinerIdentity;
use App\Application\Workflows;
use App\Domain\CanonicalJson;
use App\Domain\WorkflowFailure;
use App\Infrastructure\Firmware\ReplayFirmware;
use App\Infrastructure\Firmware\ReplaySession;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\WorkflowFixtures;
use Tests\TestCase;
use Tests\Unit\FirmwareDriverTest;

class FirmwareEvidenceReviewRegressionTest extends TestCase
{
    use WorkflowFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate:fresh', ['--force' => true]);
        Queue::fake();
    }

    private function transition(string $source = 'stock'): array
    {
        $target = $this->workflowTarget(['firmware_family' => $source]);
        $target['run'] = app(Workflows::class)->create($target['actor'], $target['miner'], $target['slot'], $target['profile'], (string) Str::uuid());
        $target['plan'] = app(ReplayFirmware::class)->driver()->plan(FirmwareDriverTest::request($source));
        $target['manifest'] = app(FirmwareTransitions::class)->plan($target['actor'], $target['run'], FirmwareDriverTest::request($source), (string) Str::uuid());

        return $target;
    }

    public static function mutationPreflights(): array
    {
        return [['braiins', 'verify_stock', ['restore_stock']], ['stock', 'verify_destination', ['install_destination']], ['stock', 'pool_replace', ['install_destination', 'pool_replace']]];
    }

    #[DataProvider('mutationPreflights')]
    public function test_current_unknown_readiness_blocks_the_next_guarded_mutation(string $source, string $after, array $effects): void
    {
        $target = $this->transition($source);
        $changed = false;
        $result = app(ExactTargets::class)->execute($target['manifest'], function () use ($target, $after, &$changed): bool {
            if (! $changed && DB::table('target_evidence')->where('manifest_id', $target['manifest'])->where('phase', 'firmware_stage')->where('document->stage', $after)->exists()) {
                $state = json_decode(DB::table('replay_target_states')->where('workflow_id', $target['run'])->value('state'), true);
                $state['firmware_boot_complete'] = null;
                $state['firmware_capabilities'] = ['pools' => null, 'settings' => null];
                DB::table('replay_target_states')->where('workflow_id', $target['run'])->update(['state' => CanonicalJson::encode($state)]);
                $changed = true;
            }

            return false;
        });
        $actual = DB::table('target_evidence')->where('manifest_id', $target['manifest'])->where('phase', 'firmware_effect')->orderBy('sequence')->get()->map(fn ($row) => json_decode($row->document, true)['stage'])->all();
        $this->assertTrue($changed);
        $this->assertSame($effects, $actual);
        $this->assertSame('unknown', $result['state']);
        $this->assertSame('readback_mismatch', $result['code']);
        $this->assertSame($result, app(ExactTargets::class)->execute($target['manifest']));
    }

    public function test_changed_ip_requires_review_then_allows_a_fresh_pause_without_changing_source_history(): void
    {
        $target = $this->transition();
        $historical = DB::table('target_manifests')->where('id', $target['manifest'])->value('document');
        $snapshot = DB::table('workflow_runs')->where('id', $target['run'])->value('target_snapshot');
        $changed = false;
        $result = app(ExactTargets::class)->execute($target['manifest'], function () use ($target, &$changed): bool {
            if (! $changed && DB::table('target_evidence')->where('manifest_id', $target['manifest'])->where('phase', 'firmware_stage')->where('document->stage', 'verify_destination')->exists()) {
                $state = json_decode(DB::table('replay_target_states')->where('workflow_id', $target['run'])->value('state'), true);
                $state['identity']['ip_address'] = '192.0.2.25';
                DB::table('replay_target_states')->where('workflow_id', $target['run'])->update(['state' => CanonicalJson::encode($state)]);
                $changed = true;
            }

            return false;
        });
        $this->assertSame('verified', $result['state']);
        try {
            app(ExactTargets::class)->plan($target['actor'], $target['run'], 'pause', [], (string) Str::uuid());
            $this->fail('An unreviewed new location must not authorize another mutation.');
        } catch (WorkflowFailure $failure) {
            $this->assertSame('invalid_manifest', $failure->getMessage());
        }
        $reviewed = app(MinerIdentity::class)->match($target['actor'], $this->observation($target['actor'], ['firmware_family' => 'vnish', 'firmware_version' => 'synthetic-2.0'], '192.0.2.25'));
        $this->assertSame($target['miner'], $reviewed['miner_id']);
        $pause = app(ExactTargets::class)->plan($target['actor'], $target['run'], 'pause', [], (string) Str::uuid());
        $this->assertSame('192.0.2.25', json_decode(DB::table('target_manifests')->where('id', $pause)->value('document'), true)['expected']['ip_address']);
        $this->assertSame('verified', app(ExactTargets::class)->execute($pause)['state']);
        $this->assertSame($historical, DB::table('target_manifests')->where('id', $target['manifest'])->value('document'));
        $this->assertSame($snapshot, DB::table('workflow_runs')->where('id', $target['run'])->value('target_snapshot'));
    }

    public function test_correctly_hashed_future_proof_cannot_authorize_a_later_action(): void
    {
        $target = $this->transition();
        $this->assertSame('verified', app(ExactTargets::class)->execute($target['manifest'])['state']);
        $manifest = DB::table('target_manifests')->where('id', $target['manifest'])->first();
        $document = json_decode($manifest->document, true);
        $verification = json_decode(DB::table('target_evidence')->where('manifest_id', $target['manifest'])->where('phase', 'firmware_verification')->orderByDesc('sequence')->value('document'), true);
        $raw = DB::table('target_read_artifacts')->where('id', basename($verification['evidence']['ref']))->first();
        $body = json_decode($raw->document, true);
        $body['not_before_ms'] = $body['observed_at_ms'] = $document['expires_at_ms'] - 5000;
        $body['deadline_ms'] = $document['expires_at_ms'];
        $this->assertGreaterThan(now()->getTimestampMs(), $body['observed_at_ms']);
        $id = (string) Str::ulid();
        $json = CanonicalJson::encode($body);
        $hash = hash('sha256', $json);
        DB::table('target_read_artifacts')->insert(['id' => $id, 'workflow_id' => $target['run'], 'correlation_id' => (string) Str::uuid(), 'operation' => 'firmware_observation', 'document' => $json, 'content_hash' => $hash, 'recorded_at' => now()->format('Y-m-d H:i:s.v')]);
        $verification['evidence']['ref'] = 'target-read-artifacts/'.$id;
        $verification['evidence']['sha256'] = $hash;
        (new ReplaySession($manifest, $target['plan']))->record($verification, 'firmware_verification');
        $this->expectException(WorkflowFailure::class);
        $this->expectExceptionMessage('invalid_manifest');
        app(ExactTargets::class)->plan($target['actor'], $target['run'], 'pause', [], (string) Str::uuid());
    }
}
