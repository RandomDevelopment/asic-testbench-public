<?php

namespace Tests\Database;

use App\Application\ExactTargets;
use App\Application\MinerHistory;
use App\Application\MinerIdentity;
use App\Application\WorkflowExecutor;
use App\Application\WorkflowLeases;
use App\Application\Workflows;
use App\Application\WorkflowScheduler;
use App\Domain\WorkflowAction;
use App\Domain\WorkflowFailure;
use App\Infrastructure\MinerAgent\Client;
use App\Infrastructure\MinerAgent\ReplayMutations;
use App\Livewire\WorkflowIndex;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\Support\WorkflowFixtures;
use Tests\TestCase;

class ExactTargetTest extends TestCase
{
    use WorkflowFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate:fresh', ['--force' => true]);
        Queue::fake();
    }

    /** @return array<string, mixed> */
    private function workflow(): array
    {
        $target = $this->workflowTarget();
        $target['run'] = app(Workflows::class)->create($target['actor'], $target['miner'], $target['slot'], $target['profile'], (string) Str::uuid());

        return $target;
    }

    public function test_one_signed_target_permits_one_verified_replay_mutation_and_duplicate_execution_is_harmless(): void
    {
        $target = $this->workflow();
        $service = app(ExactTargets::class);
        $id = $service->plan($target['actor'], $target['run'], 'resume', [], (string) Str::uuid());
        $result = $service->execute($id);
        $this->assertSame('verified', $result['state']);
        $this->assertSame($result, $service->execute($id));
        $this->assertSame(1, DB::table('replay_mutation_effects')->count());
        $receipt = json_decode(DB::table('replay_mutation_effects')->where('manifest_id', $id)->value('receipt'), true);
        $this->assertSame(ReplayMutations::VERSION, $receipt['adapter_version']);
        $this->assertSame($receipt, json_decode(DB::table('target_evidence')->where('manifest_id', $id)->where('phase', 'mutation')->value('document'), true));
        $this->assertSame(['preflight', 'mutation', 'postflight'], DB::table('target_evidence')->orderBy('sequence')->pluck('phase')->all());
        $this->assertFalse(Gate::forUser($target['actor'])->allows('safety-mutation'));
    }

    /** @return array<string, array{string|null}> */
    public static function invalidMutationVersions(): array
    {
        return ['missing' => [null], 'conflicting' => ['other-replay-1.0']];
    }

    #[DataProvider('invalidMutationVersions')]
    public function test_missing_or_conflicting_mutation_adapter_version_prevents_verification(?string $version): void
    {
        $target = $this->workflow();
        $id = app(ExactTargets::class)->plan($target['actor'], $target['run'], 'resume', [], (string) Str::uuid());
        $this->app->instance(ReplayMutations::class, new class($version) extends ReplayMutations
        {
            public function __construct(private ?string $version) {}

            public function mutate(\stdClass $manifest, array $payload, \Closure $cancelled, int $deadlineMs): array
            {
                $receipt = parent::mutate($manifest, $payload, $cancelled, $deadlineMs);
                if ($this->version === null) {
                    unset($receipt['adapter_version']);
                } else {
                    $receipt['adapter_version'] = $this->version;
                }

                return $receipt;
            }
        });
        $result = app(ExactTargets::class)->execute($id);
        $this->assertSame('unknown', $result['state']);
        $this->assertSame('malformed_result', $result['code']);
        $this->assertSame(1, DB::table('replay_mutation_effects')->count());
    }

    public function test_swapped_identity_blocks_before_any_mutation(): void
    {
        $target = $this->workflow();
        $service = app(ExactTargets::class);
        $id = $service->plan($target['actor'], $target['run'], 'resume', [], (string) Str::uuid());
        $state = json_decode(DB::table('replay_target_states')->where('workflow_id', $target['run'])->value('state'), true);
        $state['identity']['mac_address'] = '020000000002';
        DB::table('replay_target_states')->where('workflow_id', $target['run'])->update(['state' => json_encode($state)]);
        $result = $service->execute($id);
        $this->assertSame('blocked', $result['state']);
        $this->assertSame('target_mismatch', $result['code']);
        $this->assertSame(0, DB::table('replay_mutation_effects')->count());
    }

    public function test_fresh_reviewed_ip_change_is_pinned_without_changing_miner_identity(): void
    {
        $target = $this->workflow();
        app(MinerIdentity::class)->match($target['actor'], $this->observation($target['actor'], ['firmware_family' => 'vnish', 'firmware_version' => 'synthetic-1.0'], '192.0.2.2'));
        $service = app(ExactTargets::class);
        $id = $service->plan($target['actor'], $target['run'], 'resume', [], (string) Str::uuid());
        $document = json_decode(DB::table('target_manifests')->where('id', $id)->value('document'), true);
        $this->assertSame('192.0.2.2', $document['expected']['ip_address']);
        $this->assertSame('verified', $service->execute($id)['state']);
    }

    public function test_expired_manifest_and_changed_workflow_block_without_effects(): void
    {
        $target = $this->workflow();
        $service = app(ExactTargets::class);
        $id = $service->plan($target['actor'], $target['run'], 'resume', [], (string) Str::uuid());
        Carbon::setTestNow(now()->addSeconds(31));
        try {
            $this->assertSame('expired', $service->execute($id)['code']);
            $this->assertSame(0, DB::table('replay_mutation_effects')->count());
        } finally {
            Carbon::setTestNow();
        }
        $changed = $service->plan($target['actor'], $target['run'], 'pause', [], (string) Str::uuid());
        app(Workflows::class)->abort($target['actor'], $target['run'], 1, (string) Str::uuid());
        $this->assertSame('changed_plan', $service->execute($changed)['code']);
    }

    public function test_acknowledgement_without_runtime_change_requires_attention_and_never_retries(): void
    {
        $target = $this->workflow();
        $service = app(ExactTargets::class);
        $id = $service->plan($target['actor'], $target['run'], 'resume', [], (string) Str::uuid());
        $this->app->instance(ReplayMutations::class, new class extends ReplayMutations
        {
            public function mutate(\stdClass $manifest, array $payload, \Closure $cancelled, int $deadlineMs): array
            {
                $document = json_decode($manifest->document, true);

                return ['acknowledged' => true, 'manifest_id' => $manifest->id, 'action' => $document['action'], 'adapter_version' => self::VERSION];
            }
        });
        $result = $service->execute($id);
        $this->assertSame('unknown', $result['state']);
        $this->assertSame('readback_mismatch', $result['code']);
        $this->assertSame($result, $service->execute($id));
    }

    public function test_complete_pool_replacement_and_false_settings_are_verified_without_worker_disclosure(): void
    {
        $target = $this->workflow();
        $service = app(ExactTargets::class);
        foreach ([['pool_replace', [['url' => 'stratum+tcp://synthetic-pool.invalid:3333', 'worker' => 'synthetic-sensitive-worker', 'secret_reference' => null]]], ['settings_apply', ['ignore_broken_sensors' => false]]] as [$action, $payload]) {
            $id = $service->plan($target['actor'], $target['run'], $action, $payload, (string) Str::uuid());
            $this->assertSame('verified', $service->execute($id)['state']);
        }
        $this->assertStringNotContainsString('synthetic-sensitive-worker', json_encode(DB::table('target_evidence')->get()));
        $this->assertStringNotContainsString('synthetic-sensitive-worker', json_encode(DB::table('target_manifests')->get()));
        $this->assertSame(2, DB::table('replay_mutation_effects')->count());
    }

    public function test_expired_ownership_and_revoked_authorization_block_before_mutation(): void
    {
        $target = $this->workflow();
        $service = app(ExactTargets::class);
        $id = $service->plan($target['actor'], $target['run'], 'resume', [], (string) Str::uuid());
        Gate::define('replay-mutation', fn () => false);
        $this->assertSame('unauthorized', $service->execute($id)['code']);
        Gate::define('replay-mutation', fn () => true);
        $id = $service->plan($target['actor'], $target['run'], 'resume', [], (string) Str::uuid());
        $run = DB::table('workflow_runs')->where('id', $target['run'])->first();
        app(WorkflowLeases::class)->release($run->lease_claim_id, $run->mac_fence, $run->slot_fence);
        $this->assertSame('stale_lease', $service->execute($id)['code']);
        $this->assertSame(0, DB::table('replay_mutation_effects')->count());
    }

    public function test_controller_replacement_invalidates_a_previous_signed_plan(): void
    {
        $target = $this->workflow();
        $service = app(ExactTargets::class);
        $id = $service->plan($target['actor'], $target['run'], 'resume', [], (string) Str::uuid());
        $identity = app(MinerIdentity::class);
        $decision = $identity->match($target['actor'], $this->observation($target['actor'], ['serial_number' => 'synthetic-replacement', 'controller_id' => 'synthetic-replacement-controller']));
        $identity->resolve($target['actor'], $decision['id'], $target['miner'], 'Synthetic controller replacement', 'replacement');
        $this->assertSame('target_mismatch', $service->execute($id)['code']);
        $this->assertSame(0, DB::table('replay_mutation_effects')->count());
    }

    public function test_identity_mismatch_after_a_mutation_is_unknown_and_not_repeated(): void
    {
        $target = $this->workflow();
        $service = app(ExactTargets::class);
        $id = $service->plan($target['actor'], $target['run'], 'resume', [], (string) Str::uuid());
        $this->app->instance(ReplayMutations::class, new class extends ReplayMutations
        {
            public function mutate(\stdClass $manifest, array $payload, \Closure $cancelled, int $deadlineMs): array
            {
                $receipt = parent::mutate($manifest, $payload, $cancelled, $deadlineMs);
                $state = json_decode(DB::table('replay_target_states')->where('workflow_id', $manifest->workflow_id)->value('state'), true);
                $state['identity']['serial_number'] = 'synthetic-swapped';
                DB::table('replay_target_states')->where('workflow_id', $manifest->workflow_id)->update(['state' => json_encode($state)]);

                return $receipt;
            }
        });
        $result = $service->execute($id);
        $this->assertSame('unknown', $result['state']);
        $this->assertSame('target_mismatch', $result['code']);
        $this->assertSame($result, $service->execute($id));
        $this->assertSame(1, DB::table('replay_mutation_effects')->count());
    }

    public function test_cancellation_after_a_command_retains_its_effect_and_blocks_a_retry(): void
    {
        $target = $this->workflow();
        $service = app(ExactTargets::class);
        $id = $service->plan($target['actor'], $target['run'], 'resume', [], (string) Str::uuid());
        $result = $service->execute($id, fn () => DB::table('replay_mutation_effects')->where('manifest_id', $id)->exists());
        $this->assertSame('unknown', $result['state']);
        $this->assertSame('cancelled', $result['code']);
        $this->assertSame(1, DB::table('replay_mutation_effects')->count());
        $this->assertSame($result, $service->execute($id));
    }

    /** @return array<string, array{string, string}> */
    public static function adapterGuardLosses(): array
    {
        return ['lease' => ['lease', 'stale_lease'], 'authorization' => ['authorization', 'unauthorized'], 'identity' => ['identity', 'target_mismatch']];
    }

    #[DataProvider('adapterGuardLosses')]
    public function test_adapter_guards_reject_without_effect_after_outer_preflight(string $loss, string $code): void
    {
        $target = $this->workflow();
        $manifest = app(ExactTargets::class)->plan($target['actor'], $target['run'], 'resume', [], (string) Str::uuid());
        $this->app->instance(ReplayMutations::class, new class($loss) extends ReplayMutations
        {
            public function __construct(private string $loss) {}

            public function mutate(\stdClass $manifest, array $payload, \Closure $cancelled, int $deadlineMs): array
            {
                $document = json_decode($manifest->document, true);
                if ($this->loss === 'lease') {
                    DB::table('workflow_lease_claims')->where('id', $document['lease']['id'])->update(['expires_at' => now()->subSecond()]);
                } elseif ($this->loss === 'authorization') {
                    Gate::define('replay-mutation', fn () => false);
                } else {
                    $state = json_decode(DB::table('replay_target_states')->where('workflow_id', $manifest->workflow_id)->value('state'), true);
                    $state['identity']['serial_number'] = 'synthetic-swapped-before-write';
                    DB::table('replay_target_states')->where('workflow_id', $manifest->workflow_id)->update(['state' => json_encode($state)]);
                }

                return parent::mutate($manifest, $payload, $cancelled, $deadlineMs);
            }
        });
        $scheduler = app(WorkflowScheduler::class);
        $action = $scheduler->schedule($target['run'], 'resume', ['manifest_id' => $manifest], (string) Str::uuid(), now());
        $scheduler->run($action);
        $this->assertSame('blocked', DB::table('target_attempts')->where('manifest_id', $manifest)->value('state'));
        $this->assertSame($code, DB::table('target_attempts')->where('manifest_id', $manifest)->value('code'));
        $this->assertSame('failed', DB::table('workflow_actions')->where('id', $action)->value('state'));
        $result = DB::table('workflow_action_results')->where('action_id', $action)->first();
        $this->assertTrue(json_decode($result->document, true)['result']['no_effect']);
        $this->assertSame(0, DB::table('replay_mutation_effects')->count());
        $state = json_decode(DB::table('replay_target_states')->where('workflow_id', $target['run'])->value('state'), true);
        $this->assertFalse($state['runtime']['mining']);
    }

    /** @return array<string, array{string}> */
    public static function finalizationLosses(): array
    {
        return ['deadline' => ['deadline'], 'lease' => ['lease']];
    }

    #[DataProvider('finalizationLosses')]
    public function test_committed_verification_survives_later_scheduler_deadline_or_lease_loss(string $loss): void
    {
        $target = $this->workflow();
        $manifest = app(ExactTargets::class)->plan($target['actor'], $target['run'], 'resume', [], (string) Str::uuid());
        $this->app->instance(WorkflowExecutor::class, new class($loss) extends WorkflowExecutor
        {
            public function __construct(private string $loss) {}

            public function execute(\stdClass $action, \stdClass $run, int $remainingMs, \Closure $cancelled): array
            {
                $result = parent::execute($action, $run, $remainingMs, $cancelled);
                if ($this->loss === 'deadline') {
                    Carbon::setTestNow(now()->addSeconds(11));
                } else {
                    DB::table('workflow_lease_claims')->where('id', $run->lease_claim_id)->update(['expires_at' => now()->subSecond()]);
                }

                return $result;
            }
        });
        $scheduler = app(WorkflowScheduler::class);
        $action = $scheduler->schedule($target['run'], 'resume', ['manifest_id' => $manifest], (string) Str::uuid(), now());
        try {
            $scheduler->run($action);
            $this->assertSame('verified', DB::table('target_attempts')->where('manifest_id', $manifest)->value('state'));
            $this->assertSame('completed', DB::table('workflow_actions')->where('id', $action)->value('state'));
            $result = DB::table('workflow_action_results')->where('action_id', $action)->first();
            $this->assertSame('success', $result->code);
            $this->assertSame($manifest, json_decode($result->document, true)['result']['verified_manifest_id']);
            $this->assertSame('draft', DB::table('workflow_runs')->where('id', $target['run'])->value('state'));
            $this->assertSame(1, DB::table('workflow_runs')->where('id', $target['run'])->value('version'));
            $this->assertSame(1, DB::table('replay_mutation_effects')->count());
            if ($loss === 'deadline') {
                $pause = app(ExactTargets::class)->plan($target['actor'], $target['run'], 'pause', [], (string) Str::uuid());
                $this->assertNotEmpty($scheduler->schedule($target['run'], 'pause', ['manifest_id' => $pause], (string) Str::uuid(), now()));
            }
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_a_claimed_verification_reference_without_a_committed_attempt_cannot_bypass_deadline(): void
    {
        $target = $this->workflow();
        $manifest = app(ExactTargets::class)->plan($target['actor'], $target['run'], 'resume', [], (string) Str::uuid());
        $this->app->instance(WorkflowExecutor::class, new class($manifest) extends WorkflowExecutor
        {
            public function __construct(private string $manifest) {}

            public function execute(\stdClass $action, \stdClass $run, int $remainingMs, \Closure $cancelled): array
            {
                Carbon::setTestNow(now()->addSeconds(11));

                return ['state' => null, 'reason' => 'stage_verified', 'outcome' => null, 'safety_state' => null, 'verified_manifest_id' => $this->manifest];
            }
        });
        $scheduler = app(WorkflowScheduler::class);
        $action = $scheduler->schedule($target['run'], 'resume', ['manifest_id' => $manifest], (string) Str::uuid(), now());
        try {
            $scheduler->run($action);
            $this->assertSame('unknown', DB::table('workflow_actions')->where('id', $action)->value('state'));
            $this->assertSame(0, DB::table('target_attempts')->count());
            $this->assertSame(0, DB::table('replay_mutation_effects')->count());
            $this->assertSame(1, DB::table('workflow_runs')->where('id', $target['run'])->value('version'));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_reconciliation_preserves_verification_committed_by_the_current_action_attempt(): void
    {
        $target = $this->workflow();
        $manifest = app(ExactTargets::class)->plan($target['actor'], $target['run'], 'resume', [], (string) Str::uuid());
        $this->app->instance(WorkflowExecutor::class, new class extends WorkflowExecutor
        {
            public function execute(\stdClass $action, \stdClass $run, int $remainingMs, \Closure $cancelled): array
            {
                $result = parent::execute($action, $run, $remainingMs, $cancelled);
                Carbon::setTestNow(now()->addSeconds(11));
                app(WorkflowScheduler::class)->reconcile();

                return $result;
            }
        });
        $scheduler = app(WorkflowScheduler::class);
        $action = $scheduler->schedule($target['run'], 'resume', ['manifest_id' => $manifest], (string) Str::uuid(), now());
        try {
            $scheduler->run($action);
            $this->assertSame('verified', DB::table('target_attempts')->where('manifest_id', $manifest)->value('state'));
            $this->assertSame('completed', DB::table('workflow_actions')->where('id', $action)->value('state'));
            $result = DB::table('workflow_action_results')->where('action_id', $action)->first();
            $proof = json_decode($result->document, true)['result'];
            $this->assertSame('success', $result->code);
            $this->assertTrue($proof['recovered']);
            $this->assertSame($manifest, $proof['verified_manifest_id']);
            $this->assertSame(DB::table('target_attempts')->where('manifest_id', $manifest)->value('job_id'), $result->attempt_token);
            $this->assertSame(hash('sha256', $result->document), $result->content_hash);
            $this->assertSame('draft', DB::table('workflow_runs')->where('id', $target['run'])->value('state'));
            $this->assertSame(1, DB::table('workflow_runs')->where('id', $target['run'])->value('version'));
            $this->assertSame(1, DB::table('replay_mutation_effects')->count());
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_cancellation_preserves_verification_committed_before_worker_finalization(): void
    {
        $target = $this->workflow();
        $manifest = app(ExactTargets::class)->plan($target['actor'], $target['run'], 'resume', [], (string) Str::uuid());
        $this->app->instance(WorkflowExecutor::class, new class($target['actor']) extends WorkflowExecutor
        {
            public function __construct(private User $actor) {}

            public function execute(\stdClass $action, \stdClass $run, int $remainingMs, \Closure $cancelled): array
            {
                $result = parent::execute($action, $run, $remainingMs, $cancelled);
                app(WorkflowScheduler::class)->cancel($this->actor, $action->id);

                return $result;
            }
        });
        $scheduler = app(WorkflowScheduler::class);
        $action = $scheduler->schedule($target['run'], 'resume', ['manifest_id' => $manifest], (string) Str::uuid(), now());
        $scheduler->run($action);
        $this->assertSame('completed', DB::table('workflow_actions')->where('id', $action)->value('state'));
        $this->assertSame('success', DB::table('workflow_action_results')->where('action_id', $action)->value('code'));
        $audit = DB::table('workflow_action_cancellations')->where('action_id', $action)->first();
        $this->assertSame($target['actor']->getKey(), $audit->actor_id);
        $this->assertSame(DB::table('target_attempts')->where('manifest_id', $manifest)->value('job_id'), $audit->attempt_token);
        $this->assertSame('draft', DB::table('workflow_runs')->where('id', $target['run'])->value('state'));
        $this->assertSame(1, DB::table('workflow_runs')->where('id', $target['run'])->value('version'));
        $this->assertSame(1, DB::table('replay_mutation_effects')->count());
    }

    public function test_recovery_preserves_a_blocked_current_attempt_without_activating_unknown_outcome(): void
    {
        $target = $this->workflow();
        $manifest = app(ExactTargets::class)->plan($target['actor'], $target['run'], 'firmware', [], (string) Str::uuid(), ['ref' => 'synthetic/firmware-1', 'version' => 'synthetic-2.0', 'sha256' => hash('sha256', 'synthetic firmware metadata'), 'model' => 'S21', 'source_class' => 'synthetic', 'control_board' => null]);
        $this->app->instance(WorkflowExecutor::class, new class extends WorkflowExecutor
        {
            public function execute(\stdClass $action, \stdClass $run, int $remainingMs, \Closure $cancelled): array
            {
                try {
                    return parent::execute($action, $run, $remainingMs, $cancelled);
                } catch (WorkflowFailure $failure) {
                    Carbon::setTestNow(now()->addSeconds(11));
                    app(WorkflowScheduler::class)->reconcile();
                    throw $failure;
                }
            }
        });
        $scheduler = app(WorkflowScheduler::class);
        $action = $scheduler->schedule($target['run'], 'firmware', ['manifest_id' => $manifest], (string) Str::uuid(), now());
        try {
            $scheduler->run($action);
            $this->assertSame('blocked', DB::table('target_attempts')->where('manifest_id', $manifest)->value('state'));
            $this->assertSame('failed', DB::table('workflow_actions')->where('id', $action)->value('state'));
            $result = DB::table('workflow_action_results')->where('action_id', $action)->first();
            $proof = json_decode($result->document, true)['result'];
            $this->assertSame('unsupported', $result->code);
            $this->assertTrue($proof['recovered']);
            $this->assertTrue($proof['no_effect']);
            $this->assertSame(hash('sha256', $result->document), $result->content_hash);
            $this->assertSame(0, DB::table('replay_mutation_effects')->count());
            $this->assertSame(1, DB::table('workflow_runs')->where('id', $target['run'])->value('version'));
            $scheduler->schedule($target['run'], 'pause', [], (string) Str::uuid(), now());
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_recovery_cannot_consume_a_different_attempts_historical_verification(): void
    {
        $target = $this->workflow();
        $manifest = app(ExactTargets::class)->plan($target['actor'], $target['run'], 'resume', [], (string) Str::uuid());
        $this->assertSame('verified', app(ExactTargets::class)->execute($manifest)['state']);
        $scheduler = app(WorkflowScheduler::class);
        $action = $scheduler->schedule($target['run'], 'resume', ['manifest_id' => $manifest], (string) Str::uuid(), now());
        DB::table('workflow_actions')->where('id', $action)->update(['state' => 'running', 'attempts' => 1, 'attempt_token' => (string) Str::uuid(), 'attempt_deadline_at' => now()->subSecond()]);
        $scheduler->reconcile();
        $this->assertSame('failed', DB::table('workflow_actions')->where('id', $action)->value('state'));
        $result = DB::table('workflow_action_results')->where('action_id', $action)->first();
        $this->assertSame('changed_plan', $result->code);
        $this->assertTrue(json_decode($result->document, true)['result']['no_effect']);
        $this->assertSame(1, DB::table('replay_mutation_effects')->count());
    }

    /** @return array<string, array{bool}> */
    public static function foreignWorkflowAdvancement(): array
    {
        return ['same version' => [false], 'next version' => [true]];
    }

    #[DataProvider('foreignWorkflowAdvancement')]
    public function test_a_worker_lost_after_a_fresh_claim_rejection_recovers_without_reusing_the_old_effect(bool $advance): void
    {
        $target = $this->workflow();
        $manifest = app(ExactTargets::class)->plan($target['actor'], $target['run'], 'resume', [], (string) Str::uuid());
        $this->assertSame('verified', app(ExactTargets::class)->execute($manifest)['state']);
        $oldJob = DB::table('target_attempts')->where('manifest_id', $manifest)->value('job_id');
        if ($advance) {
            $scheduler = app(WorkflowScheduler::class);
            $intake = $scheduler->schedule($target['run'], 'intake', [], (string) Str::uuid(), now());
            $scheduler->run($intake);
            $this->assertSame(2, DB::table('workflow_runs')->where('id', $target['run'])->value('version'));
        }
        $this->app->instance(WorkflowExecutor::class, new class extends WorkflowExecutor
        {
            public function execute(\stdClass $action, \stdClass $run, int $remainingMs, \Closure $cancelled): array
            {
                try {
                    return parent::execute($action, $run, $remainingMs, $cancelled);
                } catch (WorkflowFailure $failure) {
                    Carbon::setTestNow(now()->addSeconds(11));
                    app(WorkflowScheduler::class)->reconcile();
                    throw $failure;
                }
            }
        });
        $scheduler = app(WorkflowScheduler::class);
        $action = $scheduler->schedule($target['run'], 'resume', ['manifest_id' => $manifest], (string) Str::uuid(), now());
        try {
            $scheduler->run($action);
            $this->assertSame('failed', DB::table('workflow_actions')->where('id', $action)->value('state'));
            $result = DB::table('workflow_action_results')->where('action_id', $action)->first();
            $proof = json_decode($result->document, true)['result'];
            $this->assertSame('changed_plan', $result->code);
            $this->assertTrue($proof['no_effect']);
            $this->assertTrue($proof['recovered']);
            $this->assertSame($oldJob, $proof['target_job_id']);
            $this->assertNotSame($oldJob, $result->attempt_token);
            $this->assertSame($oldJob, DB::table('target_attempts')->where('manifest_id', $manifest)->value('job_id'));
            $this->assertSame('verified', DB::table('target_attempts')->where('manifest_id', $manifest)->value('state'));
            $this->assertSame(1, DB::table('replay_mutation_effects')->count());
            $this->assertSame($advance ? 2 : 1, DB::table('workflow_runs')->where('id', $target['run'])->value('version'));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_cancellation_keeps_the_claim_until_a_late_no_effect_rejection_is_recorded(): void
    {
        $target = $this->workflow();
        $manifest = app(ExactTargets::class)->plan($target['actor'], $target['run'], 'resume', [], (string) Str::uuid());
        $adapter = new class($target['actor']) extends ReplayMutations
        {
            public ?string $stateAfterRequest = null;

            public ?string $tokenAfterRequest = null;

            public bool $requestHonored = false;

            public bool $pendingVisible = false;

            public function __construct(private User $actor) {}

            public function mutate(\stdClass $manifest, array $payload, \Closure $cancelled, int $deadlineMs): array
            {
                $action = DB::table('workflow_actions')->where('input->manifest_id', $manifest->id)->where('state', 'running')->first();
                app(WorkflowScheduler::class)->cancel($this->actor, $action->id);
                $current = DB::table('workflow_actions')->where('id', $action->id)->first();
                $this->stateAfterRequest = $current->state;
                $this->tokenAfterRequest = $current->attempt_token;
                $this->requestHonored = $cancelled();
                $this->pendingVisible = str_contains(Livewire::actingAs($this->actor)->test(WorkflowIndex::class)->set('selectedRun', $manifest->workflow_id)->call('loadRun')->html(), 'Cancellation requested');
                throw new WorkflowFailure('target_mismatch', noEffect: true);
            }
        };
        $this->app->instance(ReplayMutations::class, $adapter);
        $scheduler = app(WorkflowScheduler::class);
        $action = $scheduler->schedule($target['run'], 'resume', ['manifest_id' => $manifest], (string) Str::uuid(), now());
        $scheduler->run($action);
        $this->assertSame('running', $adapter->stateAfterRequest);
        $this->assertSame(DB::table('target_attempts')->where('manifest_id', $manifest)->value('job_id'), $adapter->tokenAfterRequest);
        $this->assertTrue($adapter->requestHonored);
        $this->assertTrue($adapter->pendingVisible);
        $this->assertSame('failed', DB::table('workflow_actions')->where('id', $action)->value('state'));
        $result = DB::table('workflow_action_results')->where('action_id', $action)->first();
        $this->assertSame('target_mismatch', $result->code);
        $this->assertTrue(json_decode($result->document, true)['result']['no_effect']);
        $this->assertSame(1, DB::table('workflow_action_cancellations')->where('action_id', $action)->count());
        $this->assertSame(0, DB::table('replay_mutation_effects')->count());
    }

    public function test_requested_cancellation_without_terminal_proof_recovers_as_unknown_at_the_existing_deadline(): void
    {
        $target = $this->workflow();
        $manifest = app(ExactTargets::class)->plan($target['actor'], $target['run'], 'resume', [], (string) Str::uuid());
        $scheduler = app(WorkflowScheduler::class);
        $action = $scheduler->schedule($target['run'], 'resume', ['manifest_id' => $manifest], (string) Str::uuid(), now());
        $token = (string) Str::uuid();
        DB::table('workflow_actions')->where('id', $action)->update(['state' => 'running', 'attempts' => 1, 'attempt_token' => $token, 'attempt_deadline_at' => now()->addSeconds(10)]);
        DB::table('target_attempts')->insert(['manifest_id' => $manifest, 'state' => 'running', 'job_id' => $token, 'started_at' => now(), 'deadline_at' => now()->addSeconds(10)]);
        $scheduler->cancel($target['actor'], $action);
        $originalRequest = DB::table('workflow_action_cancellations')->where('action_id', $action)->first();
        $scheduler->cancel($target['actor'], $action);
        $this->assertSame(1, DB::table('workflow_action_cancellations')->where('action_id', $action)->count());
        $this->assertEquals($originalRequest, DB::table('workflow_action_cancellations')->where('action_id', $action)->first());
        $this->assertSame('running', DB::table('workflow_actions')->where('id', $action)->value('state'));
        $this->assertSame($token, DB::table('workflow_actions')->where('id', $action)->value('attempt_token'));
        try {
            Carbon::setTestNow(now()->addSeconds(11));
            $scheduler->reconcile();
            $this->assertSame('unknown', DB::table('workflow_actions')->where('id', $action)->value('state'));
            $this->assertNull(DB::table('workflow_actions')->where('id', $action)->value('attempt_token'));
            $this->assertSame('interrupted', DB::table('workflow_action_results')->where('action_id', $action)->value('code'));
            $this->assertSame(1, DB::table('workflow_action_cancellations')->where('action_id', $action)->count());
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_cancellation_between_executor_checkpoint_and_target_claim_is_known_no_effect(): void
    {
        $target = $this->workflow();
        $manifest = app(ExactTargets::class)->plan($target['actor'], $target['run'], 'resume', [], (string) Str::uuid());
        $this->app->instance(ExactTargets::class, new class($target['actor']) extends ExactTargets
        {
            public function __construct(private User $actor) {}

            public function execute(string $id, ?\Closure $cancelled = null, ?int $deadlineMs = null, bool $fresh = false, ?string $jobId = null): array
            {
                $action = DB::table('workflow_actions')->where('attempt_token', $jobId)->first();
                app(WorkflowScheduler::class)->cancel($this->actor, $action->id);

                return parent::execute($id, $cancelled, $deadlineMs, $fresh, $jobId);
            }
        });
        $scheduler = app(WorkflowScheduler::class);
        $action = $scheduler->schedule($target['run'], 'resume', ['manifest_id' => $manifest], (string) Str::uuid(), now());
        $scheduler->run($action);
        $this->assertSame('cancelled', DB::table('workflow_actions')->where('id', $action)->value('state'));
        $result = DB::table('workflow_action_results')->where('action_id', $action)->first();
        $proof = json_decode($result->document, true)['result'];
        $this->assertTrue($proof['no_effect']);
        $this->assertTrue($proof['before_claim']);
        $this->assertSame(0, DB::table('target_attempts')->count());
        $this->assertSame(0, DB::table('replay_mutation_effects')->count());
        $this->assertSame(1, DB::table('workflow_action_cancellations')->where('action_id', $action)->count());
        $this->assertSame(1, DB::table('workflow_runs')->where('id', $target['run'])->value('version'));
        $scheduler->schedule($target['run'], 'pause', [], (string) Str::uuid(), now());
    }

    public function test_recovery_between_executor_checkpoint_and_target_claim_is_known_no_effect_timeout(): void
    {
        $target = $this->workflow();
        $manifest = app(ExactTargets::class)->plan($target['actor'], $target['run'], 'resume', [], (string) Str::uuid());
        $this->app->instance(ExactTargets::class, new class extends ExactTargets
        {
            public function execute(string $id, ?\Closure $cancelled = null, ?int $deadlineMs = null, bool $fresh = false, ?string $jobId = null): array
            {
                Carbon::setTestNow(now()->addSeconds(11));
                app(WorkflowScheduler::class)->reconcile();

                return parent::execute($id, $cancelled, $deadlineMs, $fresh, $jobId);
            }
        });
        $scheduler = app(WorkflowScheduler::class);
        $action = $scheduler->schedule($target['run'], 'resume', ['manifest_id' => $manifest], (string) Str::uuid(), now());
        try {
            $scheduler->run($action);
            $this->assertSame('failed', DB::table('workflow_actions')->where('id', $action)->value('state'));
            $result = DB::table('workflow_action_results')->where('action_id', $action)->first();
            $proof = json_decode($result->document, true)['result'];
            $this->assertSame('timeout', $result->code);
            $this->assertTrue($proof['no_effect']);
            $this->assertTrue($proof['before_claim']);
            $this->assertTrue($proof['recovered']);
            $this->assertSame(0, DB::table('target_attempts')->count());
            $this->assertSame(0, DB::table('replay_mutation_effects')->count());
            $this->assertSame(1, DB::table('workflow_runs')->where('id', $target['run'])->value('version'));
            $scheduler->schedule($target['run'], 'pause', [], (string) Str::uuid(), now());
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_repeated_cancellation_reuses_the_original_request_and_consumes_late_terminal_proof(): void
    {
        $target = $this->workflow();
        $manifest = app(ExactTargets::class)->plan($target['actor'], $target['run'], 'resume', [], (string) Str::uuid());
        $scheduler = app(WorkflowScheduler::class);
        $action = $scheduler->schedule($target['run'], 'resume', ['manifest_id' => $manifest], (string) Str::uuid(), now());
        $token = (string) Str::uuid();
        DB::table('workflow_actions')->where('id', $action)->update(['state' => 'running', 'attempts' => 1, 'attempt_token' => $token, 'attempt_deadline_at' => now()->addSeconds(10)]);
        DB::table('target_attempts')->insert(['manifest_id' => $manifest, 'state' => 'running', 'job_id' => $token, 'started_at' => now(), 'deadline_at' => now()->addSeconds(10)]);
        $scheduler->cancel($target['actor'], $action);
        $request = DB::table('workflow_action_cancellations')->where('action_id', $action)->first();
        DB::table('target_attempts')->where('manifest_id', $manifest)->update(['state' => 'blocked', 'code' => 'cancelled', 'finished_at' => now()]);
        $otherActor = $this->operator(true);
        $scheduler->cancel($otherActor, $action);
        $this->assertSame('cancelled', DB::table('workflow_actions')->where('id', $action)->value('state'));
        $this->assertEquals($request, DB::table('workflow_action_cancellations')->where('action_id', $action)->first());
        $this->assertSame(1, DB::table('workflow_action_cancellations')->where('action_id', $action)->count());
        $result = DB::table('workflow_action_results')->where('action_id', $action)->first();
        $proof = json_decode($result->document, true)['result'];
        $this->assertSame($target['actor']->getKey(), $proof['actor_id']);
        $this->assertTrue($proof['no_effect']);
        $this->assertSame(0, DB::table('replay_mutation_effects')->count());
    }

    public function test_cancellation_winning_the_final_guard_cannot_be_followed_by_verified_commit(): void
    {
        $target = $this->workflow();
        $manifest = app(ExactTargets::class)->plan($target['actor'], $target['run'], 'resume', [], (string) Str::uuid());
        $this->app->instance(ExactTargets::class, new class($target['actor']) extends ExactTargets
        {
            public function __construct(private User $actor) {}

            public function guard(array $document): void
            {
                parent::guard($document);
                if (DB::table('target_evidence')->where('manifest_id', $document['id'])->where('phase', 'postflight')->exists()) {
                    $action = DB::table('workflow_actions')->where('input->manifest_id', $document['id'])->where('state', 'running')->first();
                    if ($action !== null) {
                        app(WorkflowScheduler::class)->cancel($this->actor, $action->id);
                    }
                }
            }
        });
        $scheduler = app(WorkflowScheduler::class);
        $action = $scheduler->schedule($target['run'], 'resume', ['manifest_id' => $manifest], (string) Str::uuid(), now());
        $scheduler->run($action);
        $this->assertSame('unknown', DB::table('workflow_actions')->where('id', $action)->value('state'));
        $this->assertSame('unknown', DB::table('target_attempts')->where('manifest_id', $manifest)->value('state'));
        $this->assertSame('cancelled', DB::table('target_attempts')->where('manifest_id', $manifest)->value('code'));
        $this->assertSame(1, DB::table('workflow_action_cancellations')->where('action_id', $action)->count());
        $this->assertSame(1, DB::table('replay_mutation_effects')->count());
        $this->assertSame(1, DB::table('workflow_runs')->where('id', $target['run'])->value('version'));
    }

    public function test_a_supplied_job_id_must_belong_to_a_running_matching_action(): void
    {
        $target = $this->workflow();
        $manifest = app(ExactTargets::class)->plan($target['actor'], $target['run'], 'resume', [], (string) Str::uuid());
        $scheduler = app(WorkflowScheduler::class);
        $action = $scheduler->schedule($target['run'], 'pause', ['manifest_id' => $manifest], (string) Str::uuid(), now());
        $token = (string) Str::uuid();
        foreach (['pending', 'running'] as $state) {
            DB::table('workflow_actions')->where('id', $action)->update(['state' => $state, 'attempt_token' => $token]);
            try {
                app(ExactTargets::class)->execute($manifest, fresh: true, jobId: $token);
                $this->fail('Mismatched scheduler association accepted');
            } catch (WorkflowFailure $failure) {
                $this->assertSame('changed_plan', $failure->getMessage());
                $this->assertTrue($failure->noEffect);
            }
        }
        $this->assertSame(0, DB::table('target_attempts')->count());
        $this->assertSame(0, DB::table('replay_mutation_effects')->count());
    }

    public function test_scheduler_executes_only_the_manifest_action_for_its_own_workflow(): void
    {
        $target = $this->workflow();
        $manifest = app(ExactTargets::class)->plan($target['actor'], $target['run'], 'resume', [], (string) Str::uuid());
        $scheduler = app(WorkflowScheduler::class);
        $action = $scheduler->schedule($target['run'], 'resume', ['manifest_id' => $manifest], (string) Str::uuid(), now());
        $scheduler->run($action);
        $this->assertSame('completed', DB::table('workflow_actions')->where('id', $action)->value('state'));
        $this->assertSame('draft', DB::table('workflow_runs')->where('id', $target['run'])->value('state'));
        $this->assertSame(1, DB::table('replay_mutation_effects')->count());
    }

    public function test_concurrent_execution_commits_one_effect_and_one_verified_result(): void
    {
        $target = $this->workflow();
        $id = app(ExactTargets::class)->plan($target['actor'], $target['run'], 'resume', [], (string) Str::uuid());
        $processes = [new Process([PHP_BINARY, base_path('tests/Fixtures/execute-exact-target.php'), $id]), new Process([PHP_BINARY, base_path('tests/Fixtures/execute-exact-target.php'), $id])];
        foreach ($processes as $process) {
            $process->start();
        }
        foreach ($processes as $process) {
            $this->assertSame(0, $process->wait(), $process->getErrorOutput());
        }
        $this->assertSame('verified', DB::table('target_attempts')->where('manifest_id', $id)->value('state'));
        $this->assertSame(1, DB::table('replay_mutation_effects')->count());
        foreach (DB::table('target_evidence')->where('manifest_id', $id)->get() as $artifact) {
            $this->assertSame($artifact->content_hash, hash('sha256', $artifact->document));
        }
    }

    public function test_firmware_metadata_is_idempotent_without_authorizing_a_firmware_operation(): void
    {
        $target = $this->workflow();
        $destination = ['ref' => 'synthetic/firmware-1', 'version' => 'synthetic-2.0', 'sha256' => hash('sha256', 'synthetic firmware metadata'), 'model' => 'S21', 'source_class' => 'synthetic', 'control_board' => null];
        $service = app(ExactTargets::class);
        $key = (string) Str::uuid();
        $id = $service->plan($target['actor'], $target['run'], 'firmware', [], $key, $destination);
        $this->assertSame($id, $service->plan($target['actor'], $target['run'], 'firmware', [], $key, $destination));
        $this->assertSame('unsupported', $service->execute($id)['code']);
        $this->assertSame(0, DB::table('replay_mutation_effects')->count());
    }

    public function test_another_approved_action_cannot_run_while_target_readback_is_in_progress(): void
    {
        $target = $this->workflow();
        $service = app(ExactTargets::class);
        $first = $service->plan($target['actor'], $target['run'], 'resume', [], (string) Str::uuid());
        $second = $service->plan($target['actor'], $target['run'], 'pause', [], (string) Str::uuid());
        $adapter = new class($second) extends ReplayMutations
        {
            public ?array $otherResult = null;

            public function __construct(private string $other) {}

            public function client(string $runId, \Closure $cancelled): Client
            {
                if ($this->otherResult === null) {
                    $this->otherResult = app(ExactTargets::class)->execute($this->other);
                }

                return parent::client($runId, $cancelled);
            }
        };
        $this->app->instance(ReplayMutations::class, $adapter);
        $this->assertSame('verified', $service->execute($first)['state']);
        $this->assertSame('blocked', $adapter->otherResult['state']);
        $this->assertSame('busy', $adapter->otherResult['code']);
        $this->assertSame(1, DB::table('replay_mutation_effects')->count());
    }

    public function test_missing_model_evidence_does_not_block_a_reviewed_target(): void
    {
        $target = $this->workflowTarget(['model' => null]);
        $run = app(Workflows::class)->create($target['actor'], $target['miner'], $target['slot'], $target['profile'], (string) Str::uuid());
        $id = app(ExactTargets::class)->plan($target['actor'], $run, 'resume', [], (string) Str::uuid());
        $this->assertNull(json_decode(DB::table('target_manifests')->where('id', $id)->value('document'), true)['expected']['model']);
        $this->assertSame('verified', app(ExactTargets::class)->execute($id)['state']);
    }

    public function test_scheduler_preserves_unsupported_and_unauthorized_manifest_failures(): void
    {
        $target = $this->workflow();
        $service = app(ExactTargets::class);
        $destination = ['ref' => 'synthetic/firmware-1', 'version' => 'synthetic-2.0', 'sha256' => hash('sha256', 'synthetic firmware metadata'), 'model' => 'S21', 'source_class' => 'synthetic', 'control_board' => null];
        $firmware = $service->plan($target['actor'], $target['run'], 'firmware', [], (string) Str::uuid(), $destination);
        $resume = $service->plan($target['actor'], $target['run'], 'resume', [], (string) Str::uuid());
        $scheduler = app(WorkflowScheduler::class);
        $action = $scheduler->schedule($target['run'], 'firmware', ['manifest_id' => $firmware], (string) Str::uuid(), now());
        $scheduler->run($action);
        $this->assertSame('unsupported', DB::table('workflow_action_results')->where('action_id', $action)->value('code'));
        Gate::define('replay-mutation', fn () => false);
        $action = $scheduler->schedule($target['run'], 'resume', ['manifest_id' => $resume], (string) Str::uuid(), now());
        $scheduler->run($action);
        $this->assertSame('unauthorized', DB::table('workflow_action_results')->where('action_id', $action)->value('code'));
        $this->assertSame(0, DB::table('replay_mutation_effects')->count());
    }

    private function finishRun(array $target): void
    {
        app(Workflows::class)->abort($target['actor'], $target['run'], 1, (string) Str::uuid());
        foreach (['final_pause', 'verifying_stopped', 'complete'] as $index => $state) {
            app(Workflows::class)->advance($target['run'], $index + 2, $state, $state === 'complete' ? 'stop_verified' : 'stage_verified', (string) Str::uuid(), [['ref' => 'synthetic/stopped.json', 'sha256' => hash('sha256', 'synthetic stopped state')]], null, (string) Str::uuid(), $state === 'complete' ? 'verified_stopped' : null);
        }
    }

    public function test_unknown_write_in_a_prior_run_blocks_planning_for_the_same_target(): void
    {
        $target = $this->workflow();
        $service = app(ExactTargets::class);
        $id = $service->plan($target['actor'], $target['run'], 'resume', [], (string) Str::uuid());
        $this->assertSame('unknown', $service->execute($id, fn () => DB::table('replay_mutation_effects')->where('manifest_id', $id)->exists())['state']);
        $this->finishRun($target);
        $run = app(Workflows::class)->create($target['actor'], $target['miner'], $target['slot'], $target['profile'], (string) Str::uuid());
        $this->expectException(WorkflowFailure::class);
        $this->expectExceptionMessage('unresolved_outcome');
        $service->plan($target['actor'], $run, 'resume', [], (string) Str::uuid());
    }

    public function test_retained_uncertain_attempt_blocks_an_already_approved_later_run(): void
    {
        $target = $this->workflow();
        $service = app(ExactTargets::class);
        $old = $service->plan($target['actor'], $target['run'], 'resume', [], (string) Str::uuid());
        $this->finishRun($target);
        $run = app(Workflows::class)->create($target['actor'], $target['miner'], $target['slot'], $target['profile'], (string) Str::uuid());
        $new = $service->plan($target['actor'], $run, 'resume', [], (string) Str::uuid());
        DB::table('target_attempts')->insert(['manifest_id' => $old, 'state' => 'unknown', 'code' => 'interrupted', 'job_id' => (string) Str::uuid(), 'started_at' => now()->subSeconds(11), 'deadline_at' => now()->subSecond(), 'finished_at' => now()]);
        $this->assertSame(['state' => 'blocked', 'code' => 'unresolved_outcome', 'manifest_id' => $new], $service->execute($new));
        $this->assertSame(0, DB::table('replay_mutation_effects')->count());
    }

    public function test_identity_registry_is_locked_during_initial_and_final_guard_checks(): void
    {
        // Lock probes must not consume the application clock used by deadline tests.
        Carbon::setTestNow(Carbon::createFromTimestampMs(Carbon::now()->getTimestampMs()));
        try {
            $target = $this->workflow();
            $service = app(ExactTargets::class);
            $id = $service->plan($target['actor'], $target['run'], 'resume', [], (string) Str::uuid());
            $leases = new class extends WorkflowLeases
            {
                public array $unlocked = [];

                private int $calls = 0;

                public function run(string $claimId, int $macFence, int $slotFence, \Closure $stage, bool $allowPostStageLoss = false): mixed
                {
                    if (in_array(++$this->calls, [1, 5], true)) {
                        $probe = new Process([PHP_BINARY, base_path('tests/Fixtures/probe-identity-lock.php')]);
                        $probe->setTimeout(5);
                        if ($probe->run() !== 0) {
                            $this->unlocked[] = $this->calls;
                        }
                    }

                    return parent::run($claimId, $macFence, $slotFence, $stage, $allowPostStageLoss);
                }
            };
            $this->app->instance(WorkflowLeases::class, $leases);
            $result = $service->execute($id);
            $this->assertSame('verified', $result['state'], json_encode($result, JSON_THROW_ON_ERROR));
            $this->assertSame([], $leases->unlocked);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_scheduler_budget_prevents_a_command_after_its_original_deadline(): void
    {
        $target = $this->workflow();
        $id = app(ExactTargets::class)->plan($target['actor'], $target['run'], 'resume', [], (string) Str::uuid());
        $this->app->instance(ReplayMutations::class, new class extends ReplayMutations
        {
            public function client(string $runId, \Closure $cancelled): Client
            {
                Carbon::setTestNow(now()->addSeconds(2));

                return parent::client($runId, $cancelled);
            }
        });
        try {
            $result = app(ExactTargets::class)->execute($id, null, now()->getTimestampMs() + 1000);
            $this->assertSame('blocked', $result['state']);
            $this->assertSame('timeout', $result['code']);
            $this->assertSame(0, DB::table('replay_mutation_effects')->count());
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_targeted_reads_accept_the_domain_identifier_grammar(): void
    {
        $target = $this->workflowTarget(['model' => 'S21:test', 'serial_number' => 'synthetic:serial', 'controller_id' => 'synthetic:controller']);
        $run = app(Workflows::class)->create($target['actor'], $target['miner'], $target['slot'], $target['profile'], (string) Str::uuid());
        $id = app(ExactTargets::class)->plan($target['actor'], $run, 'resume', [], (string) Str::uuid());
        $this->assertSame('verified', app(ExactTargets::class)->execute($id)['state']);
    }

    public function test_retained_legacy_model_label_can_verify_an_exact_target(): void
    {
        $target = $this->workflowTarget(['model' => null]);
        $link = DB::table('miner_identity_links')->where('miner_id', $target['miner'])->first();
        $facts = json_decode($link->facts, true);
        $facts['model'] = 'Antminer S21 Pro';
        $decision = (array) DB::table('identity_decisions')->where('id', $link->decision_id)->first();
        unset($decision['sequence']);
        $decision['supersedes_id'] = $decision['id'];
        $decision['id'] = (string) Str::ulid();
        DB::table('identity_decisions')->insert($decision);
        $retained = (array) $link;
        unset($retained['sequence']);
        $retained['id'] = (string) Str::ulid();
        $retained['decision_id'] = $decision['id'];
        $retained['facts'] = json_encode($facts);
        DB::table('miner_identity_links')->insert($retained);
        app(MinerHistory::class)->capture($decision['id']);
        DB::table('miners')->where('id', $target['miner'])->update(['model' => $facts['model']]);
        $run = app(Workflows::class)->create($target['actor'], $target['miner'], $target['slot'], $target['profile'], (string) Str::uuid());
        $id = app(ExactTargets::class)->plan($target['actor'], $run, 'resume', [], (string) Str::uuid());
        $this->assertSame('verified', app(ExactTargets::class)->execute($id)['state']);
    }

    public function test_fresh_location_review_preserves_independent_observed_mismatch(): void
    {
        $target = $this->workflow();
        $service = app(ExactTargets::class);
        $service->plan($target['actor'], $target['run'], 'resume', [], (string) Str::uuid());
        $state = json_decode(DB::table('replay_target_states')->where('workflow_id', $target['run'])->value('state'), true);
        $state['identity']['mac_address'] = '020000000002';
        $state['identity']['serial_number'] = null;
        DB::table('replay_target_states')->where('workflow_id', $target['run'])->update(['state' => json_encode($state)]);
        app(MinerIdentity::class)->match($target['actor'], $this->observation($target['actor'], ['firmware_family' => 'vnish', 'firmware_version' => 'synthetic-1.0'], '192.0.2.2'));
        $id = $service->plan($target['actor'], $target['run'], 'resume', [], (string) Str::uuid());
        $after = json_decode(DB::table('replay_target_states')->where('workflow_id', $target['run'])->value('state'), true);
        $this->assertSame('192.0.2.2', $after['identity']['ip_address']);
        $this->assertSame('020000000002', $after['identity']['mac_address']);
        $this->assertNull($after['identity']['serial_number']);
        $this->assertSame('target_mismatch', $service->execute($id)['code']);
        $this->assertSame(0, DB::table('replay_mutation_effects')->count());
    }

    public function test_replanning_unchanged_review_does_not_erase_observed_identity_mismatch(): void
    {
        $target = $this->workflow();
        $service = app(ExactTargets::class);
        $service->plan($target['actor'], $target['run'], 'resume', [], (string) Str::uuid());
        $state = json_decode(DB::table('replay_target_states')->where('workflow_id', $target['run'])->value('state'), true);
        $state['identity']['mac_address'] = '020000000002';
        DB::table('replay_target_states')->where('workflow_id', $target['run'])->update(['state' => json_encode($state)]);
        $id = $service->plan($target['actor'], $target['run'], 'resume', [], (string) Str::uuid());
        $this->assertSame('target_mismatch', $service->execute($id)['code']);
        $this->assertSame(0, DB::table('replay_mutation_effects')->count());
    }

    public function test_a_fresh_plan_updates_identity_without_resetting_runtime_or_configuration(): void
    {
        $target = $this->workflow();
        $service = app(ExactTargets::class);
        $resume = $service->plan($target['actor'], $target['run'], 'resume', [], (string) Str::uuid());
        $this->assertSame('verified', $service->execute($resume)['state']);
        $settings = $service->plan($target['actor'], $target['run'], 'settings_apply', ['ignore_broken_sensors' => false], (string) Str::uuid());
        $this->assertSame('verified', $service->execute($settings)['state']);
        $before = json_decode(DB::table('replay_target_states')->where('workflow_id', $target['run'])->value('state'), true);
        app(MinerIdentity::class)->match($target['actor'], $this->observation($target['actor'], ['firmware_family' => 'vnish', 'firmware_version' => 'synthetic-1.0'], '192.0.2.2'));
        $pause = $service->plan($target['actor'], $target['run'], 'pause', [], (string) Str::uuid());
        $after = json_decode(DB::table('replay_target_states')->where('workflow_id', $target['run'])->value('state'), true);
        $this->assertSame('192.0.2.2', $after['identity']['ip_address']);
        $this->assertSame($before['runtime'], $after['runtime']);
        $this->assertSame($before['settings_hash'], $after['settings_hash']);
        $this->assertSame($before['pools_hash'], $after['pools_hash']);
        $this->assertSame('verified', $service->execute($pause)['state']);
    }

    public function test_a_new_action_cannot_reuse_a_historical_verified_manifest(): void
    {
        $target = $this->workflow();
        $service = app(ExactTargets::class);
        $resume = $service->plan($target['actor'], $target['run'], 'resume', [], (string) Str::uuid());
        $this->assertSame('verified', $service->execute($resume)['state']);
        $pause = $service->plan($target['actor'], $target['run'], 'pause', [], (string) Str::uuid());
        $this->assertSame('verified', $service->execute($pause)['state']);
        $scheduler = app(WorkflowScheduler::class);
        $action = $scheduler->schedule($target['run'], 'resume', ['manifest_id' => $resume], (string) Str::uuid(), now());
        $scheduler->run($action);
        $this->assertSame('failed', DB::table('workflow_actions')->where('id', $action)->value('state'));
        $this->assertSame('changed_plan', DB::table('workflow_action_results')->where('action_id', $action)->value('code'));
        $result = DB::table('workflow_action_results')->where('action_id', $action)->first();
        $this->assertTrue(json_decode($result->document, true)['result']['no_effect']);
        $this->assertSame(2, DB::table('replay_mutation_effects')->count());
    }

    public function test_missing_or_wrong_operation_manifests_are_rejected_without_effect(): void
    {
        $target = $this->workflow();
        $pause = app(ExactTargets::class)->plan($target['actor'], $target['run'], 'pause', [], (string) Str::uuid());
        $run = DB::table('workflow_runs')->where('id', $target['run'])->first();
        foreach ([[], ['manifest_id' => $pause]] as $input) {
            try {
                app(WorkflowExecutor::class)->execute((object) ['operation' => 'resume', 'input' => json_encode($input)], $run, 100, fn () => false);
                $this->fail('A rejected manifest reached execution.');
            } catch (WorkflowFailure $failure) {
                $this->assertSame('unsupported', $failure->getMessage());
                $this->assertTrue($failure->noEffect);
            }
        }
        $this->assertSame(0, DB::table('replay_mutation_effects')->count());
    }

    public function test_a_manifest_consumed_between_scheduler_check_and_claim_cannot_complete_a_new_action(): void
    {
        $target = $this->workflow();
        $resume = app(ExactTargets::class)->plan($target['actor'], $target['run'], 'resume', [], (string) Str::uuid());
        $this->app->instance(ExactTargets::class, new class extends ExactTargets
        {
            public function execute(string $id, ?\Closure $cancelled = null, ?int $deadlineMs = null, bool $fresh = false, ?string $jobId = null): array
            {
                parent::execute($id);

                return parent::execute($id, $cancelled, $deadlineMs, $fresh, $jobId);
            }
        });
        $scheduler = app(WorkflowScheduler::class);
        $action = $scheduler->schedule($target['run'], 'resume', ['manifest_id' => $resume], (string) Str::uuid(), now());
        $scheduler->run($action);
        $this->assertSame('failed', DB::table('workflow_actions')->where('id', $action)->value('state'));
        $result = DB::table('workflow_action_results')->where('action_id', $action)->first();
        $this->assertSame('changed_plan', $result->code);
        $this->assertTrue(json_decode($result->document, true)['result']['no_effect']);
        $this->assertSame(1, DB::table('replay_mutation_effects')->count());
    }

    public function test_fresh_rejection_classifies_an_expired_direct_attempt_without_overwriting_it(): void
    {
        $target = $this->workflow();
        $service = app(ExactTargets::class);
        $resume = $service->plan($target['actor'], $target['run'], 'resume', [], (string) Str::uuid());
        $job = (string) Str::uuid();
        DB::table('target_attempts')->insert(['manifest_id' => $resume, 'state' => 'running', 'code' => null, 'job_id' => $job, 'started_at' => now()->subSeconds(11), 'deadline_at' => now()->subSecond()]);
        $this->assertSame(['state' => 'blocked', 'code' => 'changed_plan', 'manifest_id' => $resume], $service->execute($resume, fresh: true));
        $attempt = DB::table('target_attempts')->where('manifest_id', $resume)->first();
        $this->assertSame('unknown', $attempt->state);
        $this->assertSame('interrupted', $attempt->code);
        $this->assertSame($job, $attempt->job_id);
        $evidence = DB::table('target_evidence')->where('manifest_id', $resume)->where('phase', 'result')->first();
        $this->assertSame(['code' => 'interrupted', 'state' => 'unknown'], json_decode($evidence->document, true));
        $this->assertSame(hash('sha256', $evidence->document), $evidence->content_hash);
        $this->assertSame(0, DB::table('replay_mutation_effects')->count());
        $this->expectException(WorkflowFailure::class);
        $this->expectExceptionMessage('unresolved_outcome');
        $service->plan($target['actor'], $target['run'], 'pause', [], (string) Str::uuid());
    }

    public function test_expired_attempt_on_another_manifest_is_recovered_before_blocking_a_new_plan(): void
    {
        $target = $this->workflow();
        $service = app(ExactTargets::class);
        $first = $service->plan($target['actor'], $target['run'], 'resume', [], (string) Str::uuid());
        $second = $service->plan($target['actor'], $target['run'], 'pause', [], (string) Str::uuid());
        DB::table('target_attempts')->insert(['manifest_id' => $first, 'state' => 'running', 'code' => null, 'job_id' => (string) Str::uuid(), 'started_at' => now()->subSeconds(11), 'deadline_at' => now()->subSecond()]);
        $this->assertSame(['state' => 'blocked', 'code' => 'unresolved_outcome', 'manifest_id' => $second], $service->execute($second, fresh: true));
        $attempt = DB::table('target_attempts')->where('manifest_id', $first)->first();
        $this->assertSame('unknown', $attempt->state);
        $this->assertSame('interrupted', $attempt->code);
        $this->assertSame(1, DB::table('target_evidence')->where('manifest_id', $first)->where('phase', 'result')->count());
    }

    public function test_planning_recovery_survives_a_rejected_plan(): void
    {
        $target = $this->workflow();
        $service = app(ExactTargets::class);
        $first = $service->plan($target['actor'], $target['run'], 'resume', [], (string) Str::uuid());
        DB::table('target_attempts')->insert(['manifest_id' => $first, 'state' => 'running', 'code' => null, 'job_id' => (string) Str::uuid(), 'started_at' => now()->subSeconds(11), 'deadline_at' => now()->subSecond()]);
        try {
            $service->plan($target['actor'], $target['run'], 'pause', [], (string) Str::uuid());
            $this->fail('Unresolved attempt permitted a plan.');
        } catch (WorkflowFailure $failure) {
            $this->assertSame('unresolved_outcome', $failure->getMessage());
        }
        $this->assertSame('unknown', DB::table('target_attempts')->where('manifest_id', $first)->value('state'));
        $this->assertSame('interrupted', DB::table('target_attempts')->where('manifest_id', $first)->value('code'));
        $this->assertSame(1, DB::table('target_evidence')->where('manifest_id', $first)->where('phase', 'result')->count());
    }

    public function test_invoked_effect_is_retained_when_the_lease_expires_after_the_write(): void
    {
        $target = $this->workflow();
        $id = app(ExactTargets::class)->plan($target['actor'], $target['run'], 'resume', [], (string) Str::uuid());
        $this->app->instance(WorkflowLeases::class, new class extends WorkflowLeases
        {
            public function run(string $claimId, int $macFence, int $slotFence, \Closure $stage, bool $allowPostStageLoss = false): mixed
            {
                return parent::run($claimId, $macFence, $slotFence, function () use ($stage, $claimId, $allowPostStageLoss) {
                    $result = $stage();
                    if ($allowPostStageLoss) {
                        DB::table('workflow_lease_claims')->where('id', $claimId)->update(['expires_at' => now()->subSecond()]);
                    }

                    return $result;
                }, $allowPostStageLoss);
            }
        });
        $result = app(ExactTargets::class)->execute($id);
        $this->assertSame('unknown', $result['state']);
        $this->assertSame('stale_lease', $result['code']);
        $this->assertSame(1, DB::table('replay_mutation_effects')->count());
        $state = json_decode(DB::table('replay_target_states')->where('workflow_id', $target['run'])->value('state'), true);
        $this->assertTrue($state['runtime']['mining']);
    }

    public function test_the_scheduler_deadline_prevents_a_late_mutation(): void
    {
        $target = $this->workflow();
        $manifest = app(ExactTargets::class)->plan($target['actor'], $target['run'], 'resume', [], (string) Str::uuid());
        $this->app->instance(ReplayMutations::class, new class extends ReplayMutations
        {
            public function client(string $runId, \Closure $cancelled): Client
            {
                Carbon::setTestNow(now()->addSeconds(6));

                return parent::client($runId, $cancelled);
            }
        });
        $scheduler = app(WorkflowScheduler::class);
        $action = $scheduler->schedule($target['run'], 'resume', ['manifest_id' => $manifest], (string) Str::uuid(), now()->subSeconds(WorkflowAction::WINDOW_SECONDS - 5));
        try {
            $scheduler->run($action);
            $this->assertSame(0, DB::table('replay_mutation_effects')->count());
            $this->assertSame('blocked', DB::table('target_attempts')->where('manifest_id', $manifest)->value('state'));
            $this->assertSame('cancelled', DB::table('workflow_actions')->where('id', $action)->value('state'));
            $result = DB::table('workflow_action_results')->where('action_id', $action)->first();
            $this->assertSame('cancelled', $result->code);
            $this->assertTrue(json_decode($result->document, true)['result']['no_effect']);
            $pause = app(ExactTargets::class)->plan($target['actor'], $target['run'], 'pause', [], (string) Str::uuid());
            $this->assertNotEmpty($scheduler->schedule($target['run'], 'pause', ['manifest_id' => $pause], (string) Str::uuid(), now()));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_public_plan_validation_requires_the_declared_lowercase_uuidv4_key(): void
    {
        $target = $this->workflow();
        foreach (['123E4567-E89B-42D3-A456-426614174000', '01957de0-8566-76b3-8edf-1d9a5a6c23d0'] as $key) {
            try {
                app(ExactTargets::class)->plan($target['actor'], $target['run'], 'pause', [], $key);
                $this->fail('An unsupported key passed public validation.');
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(0, DB::table('target_manifests')->count());
    }
}
