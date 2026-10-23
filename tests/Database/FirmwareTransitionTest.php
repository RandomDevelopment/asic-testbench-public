<?php

namespace Tests\Database;

use App\Application\ExactTargets;
use App\Application\FirmwareTransitions;
use App\Application\Workflows;
use App\Application\WorkflowScheduler;
use App\Domain\FirmwarePlan;
use App\Domain\TargetManifest;
use App\Domain\WorkflowFailure;
use App\Infrastructure\Firmware\ReplayFirmware;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\WorkflowFixtures;
use Tests\TestCase;
use Tests\Unit\FirmwareDriverTest;

class FirmwareTransitionTest extends TestCase
{
    use WorkflowFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate:fresh', ['--force' => true]);
        Queue::fake();
    }

    private int $targetNumber = 0;

    private function transition(string $source = 'stock'): array
    {
        $number = ++$this->targetNumber;
        $target = $this->workflowTarget(['firmware_family' => $source, 'mac_address' => sprintf('0200000000%02x', $number), 'serial_number' => 'synthetic-serial-'.$number, 'controller_id' => 'synthetic-controller-'.$number]);
        $target['run'] = app(Workflows::class)->create($target['actor'], $target['miner'], $target['slot'], $target['profile'], (string) Str::uuid());
        $target['request'] = FirmwareDriverTest::request($source);
        $target['manifest'] = app(FirmwareTransitions::class)->plan($target['actor'], $target['run'], $target['request'], (string) Str::uuid());

        return $target;
    }

    public function test_signed_plan_executes_once_and_keeps_source_destination_stage_and_hash_evidence(): void
    {
        $target = $this->transition('braiins');
        $before = DB::table('target_manifests')->where('id', $target['manifest'])->first();
        $result = app(ExactTargets::class)->execute($target['manifest']);
        $this->assertSame('verified', $result['state']);
        $this->assertSame($result, app(ExactTargets::class)->execute($target['manifest']));
        $this->assertSame($before->document, DB::table('target_manifests')->where('id', $target['manifest'])->value('document'));
        $this->assertSame(1, DB::table('replay_mutation_effects')->count());
        $this->assertSame(4, DB::table('target_evidence')->where('phase', 'firmware_effect')->count());
        $this->assertSame(11, DB::table('target_evidence')->where('phase', 'firmware_stage')->count());
        foreach (DB::table('target_evidence')->get() as $evidence) {
            $this->assertSame(hash('sha256', $evidence->document), $evidence->content_hash);
        }
        foreach (DB::table('target_read_artifacts')->get() as $artifact) {
            $this->assertSame(hash('sha256', $artifact->document), $artifact->content_hash);
        }
        $receipt = json_decode(DB::table('replay_mutation_effects')->value('receipt'), true);
        $this->assertSame(ReplayFirmware::VERSION, $receipt['adapter_version']);
        $this->assertSame(FirmwarePlan::DRIVER, $receipt['firmware_result']['driver_version']);
    }

    public function test_verified_firmware_allows_new_resume_and_pause_without_rewriting_source_history(): void
    {
        $target = $this->transition();
        $runBefore = DB::table('workflow_runs')->where('id', $target['run'])->first();
        $observations = DB::table('miner_observations')->orderBy('id')->get()->toJson();
        $this->assertSame('verified', app(ExactTargets::class)->execute($target['manifest'])['state']);
        $firmwareEffects = DB::table('target_evidence')->where('phase', 'firmware_effect')->count();
        foreach (['resume', 'pause'] as $operation) {
            $id = app(ExactTargets::class)->plan($target['actor'], $target['run'], $operation, [], (string) Str::uuid());
            $manifest = json_decode(DB::table('target_manifests')->where('id', $id)->value('document'), true);
            $this->assertSame('vnish', $manifest['expected']['firmware_family']);
            $this->assertSame('synthetic-2.0', $manifest['expected']['firmware_version']);
            $this->assertSame('verified', app(ExactTargets::class)->execute($id)['state']);
            foreach (['preflight', 'postflight'] as $phase) {
                $read = json_decode(DB::table('target_evidence')->where('manifest_id', $id)->where('phase', $phase)->value('document'), true);
                $this->assertSame('synthetic-2.0', $read['observation']['data']['firmware_version']);
            }
        }
        $this->assertSame($firmwareEffects, DB::table('target_evidence')->where('phase', 'firmware_effect')->count());
        $this->assertSame(3, DB::table('replay_mutation_effects')->count());
        $this->assertSame($runBefore->target_snapshot, DB::table('workflow_runs')->where('id', $target['run'])->value('target_snapshot'));
        $this->assertSame($observations, DB::table('miner_observations')->orderBy('id')->get()->toJson());
    }

    public function test_source_version_plans_are_stale_after_a_verified_transition_and_never_write(): void
    {
        $target = $this->transition();
        $old = [];
        foreach (['resume', 'pause'] as $operation) {
            $old[] = app(ExactTargets::class)->plan($target['actor'], $target['run'], $operation, [], (string) Str::uuid());
        }
        $this->assertSame('verified', app(ExactTargets::class)->execute($target['manifest'])['state']);
        foreach ($old as $id) {
            $this->assertSame(['state' => 'blocked', 'code' => 'target_mismatch', 'manifest_id' => $id], app(ExactTargets::class)->execute($id));
        }
        $this->assertSame(1, DB::table('replay_mutation_effects')->count());
    }

    public function test_verified_firmware_proof_never_retargets_a_swapped_miner_or_repairs_its_live_identity(): void
    {
        $target = $this->transition();
        $sourcePlan = app(ExactTargets::class)->plan($target['actor'], $target['run'], 'resume', [], (string) Str::uuid());
        $this->assertSame('verified', app(ExactTargets::class)->execute($target['manifest'])['state']);
        $state = json_decode(DB::table('replay_target_states')->where('workflow_id', $target['run'])->value('state'), true);
        $state['identity']['mac_address'] = '020000000099';
        DB::table('replay_target_states')->where('workflow_id', $target['run'])->update(['state' => json_encode($state)]);
        $newPlan = app(ExactTargets::class)->plan($target['actor'], $target['run'], 'pause', [], (string) Str::uuid());
        foreach ([$sourcePlan, $newPlan] as $id) {
            $result = app(ExactTargets::class)->execute($id);
            $this->assertSame('blocked', $result['state']);
            $this->assertSame('target_mismatch', $result['code']);
        }
        $this->assertSame(1, DB::table('replay_mutation_effects')->count());
        $after = json_decode(DB::table('replay_target_states')->where('workflow_id', $target['run'])->value('state'), true);
        $this->assertSame('020000000099', $after['identity']['mac_address']);
    }

    public function test_foreign_and_unexecuted_transitions_do_not_change_another_targets_expectation(): void
    {
        $foreign = $this->transition();
        $this->assertSame('verified', app(ExactTargets::class)->execute($foreign['manifest'])['state']);
        $target = $this->transition();
        $id = app(ExactTargets::class)->plan($target['actor'], $target['run'], 'resume', [], (string) Str::uuid());
        $manifest = json_decode(DB::table('target_manifests')->where('id', $id)->value('document'), true);
        $this->assertSame('stock', $manifest['expected']['firmware_family']);
        $this->assertSame('synthetic-1.0', $manifest['expected']['firmware_version']);
        $this->assertSame('verified', app(ExactTargets::class)->execute($id)['state']);
    }

    public function test_damaged_retained_verification_blocks_new_authority_without_falling_back_to_source(): void
    {
        $target = $this->transition();
        $this->assertSame('verified', app(ExactTargets::class)->execute($target['manifest'])['state']);
        $verification = DB::table('target_evidence')->where('manifest_id', $target['manifest'])->where('phase', 'firmware_verification')->first();
        DB::table('target_evidence')->insert(['id' => (string) Str::ulid(), 'manifest_id' => $target['manifest'], 'phase' => 'firmware_verification', 'document' => $verification->document, 'content_hash' => str_repeat('0', 64), 'recorded_at' => now()]);
        $this->expectException(WorkflowFailure::class);
        app(ExactTargets::class)->plan($target['actor'], $target['run'], 'pause', [], (string) Str::uuid());
    }

    public function test_verified_firmware_then_independent_safety_uses_fresh_destination_bound_sources_once(): void
    {
        if (! class_exists('App\Application\TerminalSafety')) {
            $this->markTestSkipped('TerminalSafety is a separately owned feature; this test must execute after integration.');
        }
        $target = $this->transition();
        $this->assertSame('verified', app(ExactTargets::class)->execute($target['manifest'])['state']);
        $firmwareEffects = DB::table('target_evidence')->where('phase', 'firmware_effect')->count();
        $effects = DB::table('replay_mutation_effects')->count();
        $version = DB::table('workflow_runs')->where('id', $target['run'])->value('version');
        app(Workflows::class)->abort($target['actor'], $target['run'], $version, (string) Str::uuid());
        $frozenResult = DB::table('workflow_runs')->where('id', $target['run'])->value('result_at');
        $safety = app('App\Application\TerminalSafety');
        $safety->run($target['run']);
        $run = DB::table('workflow_runs')->where('id', $target['run'])->first();
        $this->assertSame('complete', $run->state);
        $this->assertSame('verified_stopped', $run->safety_state);
        $this->assertSame('ABORTED', $run->outcome);
        $this->assertSame($frozenResult, $run->result_at);
        $this->assertSame('verified_stopped', DB::table('terminal_safety_requests')->where('workflow_id', $target['run'])->value('state'));
        $event = DB::table('terminal_safety_events')->where('workflow_id', $target['run'])->where('state', 'verified_stopped')->orderByDesc('sequence')->first();
        $document = $safety->document($event);
        $this->assertSame('terminal-safety-1.0', $document['schema_version']);
        $reading = $document['reading'];
        $this->assertSame('stopped-evidence-1.0', $reading['schema_version']);
        $this->assertSame('synthetic', $reading['source_class']);
        $this->assertSame('synthetic-2.0', $reading['identity']['firmware_version']);
        $this->assertGreaterThanOrEqual($document['not_before_ms'], $reading['observed_at_ms']);
        $this->assertLessThanOrEqual($document['deadline_ms'], $reading['observed_at_ms']);
        $this->assertCount(3, $reading['read_refs']);
        $operations = [];
        foreach ($reading['read_refs'] as $reference) {
            $row = DB::table('target_read_artifacts')->where('id', basename($reference['ref']))->first();
            $this->assertSame($target['run'], $row->workflow_id);
            $this->assertSame($reference['sha256'], $row->content_hash);
            $this->assertSame(hash('sha256', $row->document), $row->content_hash);
            $this->assertGreaterThanOrEqual($document['not_before_ms'], Carbon::parse($row->recorded_at)->getTimestampMs());
            $payload = json_decode($row->document, true, flags: JSON_THROW_ON_ERROR);
            if ($row->operation === 'observation') {
                TargetManifest::assertMatches($reading['identity'], $payload);
            } elseif ($row->operation === 'runtime_status') {
                $this->assertSame($reading['runtime'], $payload);
            } else {
                $this->assertStringContainsString('replay-stop-metrics-1.0', $row->document);
            }
            $operations[] = $row->operation;
        }
        $this->assertSame(['observation', 'runtime_status', 'stop_metrics'], $operations);
        $this->assertSame($firmwareEffects, DB::table('target_evidence')->where('phase', 'firmware_effect')->count());
        $this->assertSame($effects + 1, DB::table('replay_mutation_effects')->count());
        $safety->run($target['run']);
        $this->assertSame($effects + 1, DB::table('replay_mutation_effects')->count());
        $this->assertSame($firmwareEffects, DB::table('target_evidence')->where('phase', 'firmware_effect')->count());
    }

    public function test_existing_scheduler_dispatches_the_fake_driver_without_advancing_workflow_state(): void
    {
        $target = $this->transition();
        $scheduler = app(WorkflowScheduler::class);
        $action = $scheduler->schedule($target['run'], 'firmware', ['manifest_id' => $target['manifest']], (string) Str::uuid(), now());
        $scheduler->run($action);
        $scheduler->run($action);
        $this->assertSame('completed', DB::table('workflow_actions')->where('id', $action)->value('state'));
        $this->assertSame('draft', DB::table('workflow_runs')->where('id', $target['run'])->value('state'));
        $this->assertSame(3, DB::table('target_evidence')->where('phase', 'firmware_effect')->count());
        $this->assertSame(1, DB::table('replay_mutation_effects')->count());
    }

    public function test_legacy_empty_firmware_plan_is_still_unsupported_without_an_effect(): void
    {
        $target = $this->workflowTarget();
        $run = app(Workflows::class)->create($target['actor'], $target['miner'], $target['slot'], $target['profile'], (string) Str::uuid());
        $id = app(ExactTargets::class)->plan($target['actor'], $run, 'firmware', [], (string) Str::uuid(), FirmwarePlan::destination(FirmwareDriverTest::request()['destination']));
        $this->assertSame(['state' => 'blocked', 'code' => 'unsupported', 'manifest_id' => $id], app(ExactTargets::class)->execute($id));
        $this->assertSame(0, DB::table('target_evidence')->where('phase', 'firmware_effect')->count());
    }

    public static function beforeDispatch(): array
    {
        return ['authorization' => ['authorization', 'unauthorized'], 'lease' => ['lease', 'stale_lease'], 'fence' => ['fence', 'stale_lease'], 'identity' => ['identity', 'target_mismatch']];
    }

    #[DataProvider('beforeDispatch')]
    public function test_guards_are_rechecked_inside_the_adapter_before_any_effect(string $mode, string $code): void
    {
        $target = $this->transition();
        $this->app->instance(ReplayFirmware::class, new class($mode) extends ReplayFirmware
        {
            public function __construct(private string $mode) {}

            public function mutate(\stdClass $manifest, array $plan, \Closure $cancelled, int $deadlineMs): array
            {
                $document = json_decode($manifest->document, true);
                if ($this->mode === 'authorization') {
                    Gate::define('replay-mutation', fn () => false);
                } elseif ($this->mode === 'fence') {
                    DB::table('workflow_leases')->where('claim_id', $document['lease']['id'])->increment('fencing_token');
                } elseif ($this->mode === 'lease') {
                    DB::table('workflow_lease_claims')->where('id', $document['lease']['id'])->update(['expires_at' => now()->subSecond()]);
                } else {
                    $state = json_decode(DB::table('replay_target_states')->where('workflow_id', $manifest->workflow_id)->value('state'), true);
                    $state['identity']['mac_address'] = '020000000002';
                    DB::table('replay_target_states')->where('workflow_id', $manifest->workflow_id)->update(['state' => json_encode($state)]);
                }

                return parent::mutate($manifest, $plan, $cancelled, $deadlineMs);
            }
        });
        $this->assertSame(['state' => 'blocked', 'code' => $code, 'manifest_id' => $target['manifest']], app(ExactTargets::class)->execute($target['manifest']));
        $this->assertSame(0, DB::table('target_evidence')->where('phase', 'firmware_effect')->count());
    }

    public static function afterDispatch(): array
    {
        return ['wrong receipt version' => ['version', 'malformed_result'], 'missing receipt result' => ['receipt', 'malformed_result'], 'wrong destination' => ['destination', 'readback_mismatch'], 'timeout' => ['timeout', 'timeout'], 'interruption' => ['interrupted', 'interrupted'], 'unknown' => ['unknown', 'unknown']];
    }

    #[DataProvider('afterDispatch')]
    public function test_post_dispatch_failure_retains_effect_and_original_unknown_result(string $mode, string $code): void
    {
        $target = $this->transition();
        $this->app->instance(ReplayFirmware::class, new class($mode) extends ReplayFirmware
        {
            public function __construct(private string $mode) {}

            public function mutate(\stdClass $manifest, array $plan, \Closure $cancelled, int $deadlineMs): array
            {
                $receipt = parent::mutate($manifest, $plan, $cancelled, $deadlineMs);
                if ($this->mode === 'version') {
                    $receipt['adapter_version'] = 'wrong-version';
                } elseif ($this->mode === 'receipt') {
                    unset($receipt['firmware_result']);
                } elseif ($this->mode === 'destination') {
                    $state = json_decode(DB::table('replay_target_states')->where('workflow_id', $manifest->workflow_id)->value('state'), true);
                    $state['firmware']['sha256'] = str_repeat('0', 64);
                    DB::table('replay_target_states')->where('workflow_id', $manifest->workflow_id)->update(['state' => json_encode($state)]);
                } elseif ($this->mode === 'timeout') {
                    Carbon::setTestNow(now()->addSeconds(11));
                } else {
                    throw new WorkflowFailure($this->mode);
                }

                return $receipt;
            }
        });
        try {
            $result = app(ExactTargets::class)->execute($target['manifest']);
            $this->assertSame(['state' => 'unknown', 'code' => $code, 'manifest_id' => $target['manifest']], $result);
            $this->assertSame($result, app(ExactTargets::class)->execute($target['manifest']));
            $this->assertSame(1, DB::table('replay_mutation_effects')->count());
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_cancelled_before_write_and_expired_budget_have_no_effect(): void
    {
        $target = $this->transition();
        $result = app(ExactTargets::class)->execute($target['manifest'], fn () => true);
        $this->assertSame('blocked', $result['state']);
        $this->assertSame('cancelled', $result['code']);
        $target = $this->transition();
        $result = app(ExactTargets::class)->execute($target['manifest'], deadlineMs: now()->getTimestampMs() - 1);
        $this->assertSame('blocked', $result['state']);
        $this->assertSame('timeout', $result['code']);
        $this->assertSame(0, DB::table('target_evidence')->where('phase', 'firmware_effect')->count());
    }

    public function test_cancellation_after_stock_effect_retains_partial_state_and_requires_manual_recovery(): void
    {
        $target = $this->transition('braiins');
        $cancelled = fn () => DB::table('target_evidence')->where('manifest_id', $target['manifest'])->where('phase', 'firmware_effect')->exists();
        $result = app(ExactTargets::class)->execute($target['manifest'], $cancelled);
        $this->assertSame('unknown', $result['state']);
        $this->assertSame('cancelled', $result['code']);
        $this->assertSame($result, app(ExactTargets::class)->execute($target['manifest']));
        $this->assertSame(1, DB::table('target_evidence')->where('phase', 'firmware_effect')->count());
        $this->assertSame(0, DB::table('replay_mutation_effects')->count());
        $state = json_decode(DB::table('replay_target_states')->where('workflow_id', $target['run'])->value('state'), true);
        $this->assertSame('stock', $state['firmware']['family']);
        $reconciled = app(FirmwareTransitions::class)->reconcile($target['actor'], $target['manifest']);
        $this->assertSame('unknown', $reconciled['state']);
        $this->assertSame('manual_recovery', $reconciled['recovery']['action']);
        $this->assertSame(1, DB::table('target_evidence')->where('phase', 'firmware_effect')->count());
    }

    public function test_read_only_reconciliation_after_expiry_and_duplicate_callback_do_not_rewrite_attempt_or_allow_new_write(): void
    {
        $target = $this->transition();
        $cancelled = fn () => DB::table('replay_mutation_effects')->where('manifest_id', $target['manifest'])->exists();
        $result = app(ExactTargets::class)->execute($target['manifest'], $cancelled);
        $this->assertSame('unknown', $result['state']);
        $this->assertSame('cancelled', $result['code']);
        $attempt = DB::table('target_attempts')->where('manifest_id', $target['manifest'])->first();
        try {
            Carbon::setTestNow(now()->addSeconds(31));
            foreach ([1, 2] as $_) {
                $reconciled = app(FirmwareTransitions::class)->reconcile($target['actor'], $target['manifest']);
                $this->assertSame('verified', $reconciled['state']);
                $this->assertTrue($reconciled['no_effect']);
            }
            $this->assertEquals($attempt, DB::table('target_attempts')->where('manifest_id', $target['manifest'])->first());
            $this->assertSame(1, DB::table('replay_mutation_effects')->count());
            $this->assertSame(2, DB::table('target_evidence')->where('phase', 'firmware_reconciliation')->count());
            $this->expectException(WorkflowFailure::class);
            $this->expectExceptionMessage('unresolved_outcome');
            app(ExactTargets::class)->plan($target['actor'], $target['run'], 'pause', [], (string) Str::uuid());
        } finally {
            Carbon::setTestNow();
        }
    }
}
