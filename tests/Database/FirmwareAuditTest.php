<?php

namespace Tests\Database;

use App\Application\ExactTargets;
use App\Application\FirmwareTransitions;
use App\Application\Workflows;
use App\Domain\CanonicalJson;
use App\Domain\WorkflowFailure;
use App\Infrastructure\Firmware\ReplayFirmware;
use App\Infrastructure\Firmware\ReplaySession;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\WorkflowFixtures;
use Tests\TestCase;
use Tests\Unit\FirmwareDriverTest;

class FirmwareAuditTest extends TestCase
{
    use WorkflowFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate:fresh', ['--force' => true]);
        Queue::fake();
    }

    private function transition(): array
    {
        $target = $this->workflowTarget(['firmware_family' => 'stock']);
        $target['run'] = app(Workflows::class)->create($target['actor'], $target['miner'], $target['slot'], $target['profile'], (string) Str::uuid());
        $target['plan'] = app(ReplayFirmware::class)->driver()->plan(FirmwareDriverTest::request());
        $target['manifest'] = app(FirmwareTransitions::class)->plan($target['actor'], $target['run'], FirmwareDriverTest::request(), (string) Str::uuid());

        return $target;
    }

    public function test_safe_bundle_retains_hashed_plan_attempt_and_raw_evidence_without_secrets(): void
    {
        $target = $this->transition();
        $manifest = DB::table('target_manifests')->where('id', $target['manifest'])->first();
        $session = new ReplaySession($manifest, $target['plan']);
        $session->record(['stage' => 'install_destination', 'password' => 'do-not-retain-password', 'stdout' => 'do-not-retain-output', 'url' => 'https://private.invalid/secret', 'environment' => ['TOKEN' => 'do-not-retain-token']], 'firmware_diagnostic');
        $this->assertFalse(DB::table('target_evidence')->where('document', 'like', '%do-not-retain%')->exists(), 'The audit writer must redact before immutable storage.');
        $this->assertSame('verified', app(ExactTargets::class)->execute($target['manifest'])['state']);
        $count = DB::table('target_evidence')->count();
        app(ExactTargets::class)->execute($target['manifest']);
        $this->assertSame($count, DB::table('target_evidence')->count());
        $bundle = app(FirmwareTransitions::class)->diagnosticBundle($target['actor'], $target['run']);
        $json = CanonicalJson::encode($bundle);
        foreach (['do-not-retain', 'private.invalid', 'encrypted_payload'] as $secret) {
            $this->assertStringNotContainsString($secret, $json);
            $this->assertFalse(DB::table('target_evidence')->where('document', 'like', '%'.$secret.'%')->exists());
        }
        $hash = $bundle['bundle_sha256'];
        unset($bundle['bundle_sha256']);
        $this->assertSame(hash('sha256', CanonicalJson::encode($bundle)), $hash);
        $this->assertNotEmpty($bundle['artifacts']);
        $this->assertSame('verified', $bundle['attempts'][0]['state']);
        $this->assertSame('retain-with-workflow', $bundle['policy']['retention']);
        $this->assertNotEmpty($bundle['attempts'][0]['plan']);
        foreach (DB::table('target_evidence')->get() as $event) {
            $this->assertSame(hash('sha256', $event->document), $event->content_hash);
        }
    }

    public function test_repeated_reconciliation_retains_attempt_and_manual_recovery_classification(): void
    {
        $target = $this->transition();
        $result = app(ExactTargets::class)->execute($target['manifest'], fn () => DB::table('target_evidence')->where('phase', 'firmware_effect')->exists());
        $this->assertSame('unknown', $result['state']);
        $attempt = DB::table('target_attempts')->where('manifest_id', $target['manifest'])->first();
        foreach ([1, 2] as $_) {
            $this->assertSame('unknown', app(FirmwareTransitions::class)->reconcile($target['actor'], $target['manifest'])['state']);
        }
        $this->assertEquals($attempt, DB::table('target_attempts')->where('manifest_id', $target['manifest'])->first());
        $timeline = app(FirmwareTransitions::class)->timeline($target['actor'], $target['run']);
        $events = $timeline['attempts'][0]['events'];
        $this->assertCount(2, array_filter($events, fn ($event) => $event['phase'] === 'firmware_reconciliation'));
        $this->assertContains('firmware_readback', array_column($events, 'phase'));
        $this->assertSame(1, DB::table('target_evidence')->where('phase', 'firmware_effect')->count());
    }

    public function test_bundle_fails_closed_for_a_missing_referenced_artifact(): void
    {
        $target = $this->transition();
        $manifest = DB::table('target_manifests')->where('id', $target['manifest'])->first();
        (new ReplaySession($manifest, $target['plan']))->record(['evidence' => ['ref' => 'target-read-artifacts/01ARZ3NDEKTSV4RRFFQ69G5FAV', 'sha256' => str_repeat('0', 64), 'source_class' => 'synthetic', 'parser_version' => 'synthetic-1.0']]);
        $this->expectException(WorkflowFailure::class);
        $this->expectExceptionMessage('invalid_manifest');
        app(FirmwareTransitions::class)->diagnosticBundle($target['actor'], $target['run']);
    }

    public function test_tool_output_has_immutable_references_and_redacts_unknown_content(): void
    {
        $target = $this->transition();
        $manifest = DB::table('target_manifests')->where('id', $target['manifest'])->first();
        $artifacts = [];
        foreach (['stdout' => 'synthetic: success', 'stderr' => 'private-token-do-not-retain'] as $stream => $content) {
            $artifacts[] = ['stream' => $stream, 'content' => $content, 'sha256' => hash('sha256', $content), 'source_class' => 'synthetic', 'parser_version' => 'synthetic-hashcore-adapter-1.0'];
        }
        (new ReplaySession($manifest, $target['plan']))->record(['artifacts' => $artifacts, 'state' => 'verified', 'exit_code' => 0], 'firmware_vendor');
        $bundle = app(FirmwareTransitions::class)->diagnosticBundle($target['actor'], $target['run']);
        $this->assertCount(2, $bundle['artifacts']);
        $json = CanonicalJson::encode($bundle);
        $this->assertStringContainsString('synthetic: success', $json);
        $this->assertStringNotContainsString('private-token', $json);
        $event = DB::table('target_evidence')->where('phase', 'firmware_vendor')->first();
        foreach (['UPDATE', 'DELETE'] as $operation) {
            try {
                if ($operation === 'UPDATE') {
                    DB::table('target_evidence')->where('id', $event->id)->update(['document' => '{}']);
                } else {
                    DB::table('target_evidence')->where('id', $event->id)->delete();
                }
                $this->fail('Retained evidence must be immutable.');
            } catch (QueryException $failure) {
                $this->assertStringContainsString('immutable', $failure->getMessage());
            }
        }
        $this->assertSame($event->content_hash, DB::table('target_evidence')->where('id', $event->id)->value('content_hash'));
    }

    public function test_timeline_requires_authorization(): void
    {
        $target = $this->transition();
        Gate::define('workflow-approval', fn () => false);
        $this->expectException(AuthorizationException::class);
        app(FirmwareTransitions::class)->timeline($target['actor'], $target['run']);
    }
}
