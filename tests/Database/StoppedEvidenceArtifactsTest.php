<?php

namespace Tests\Database;

use App\Application\ExactTargets;
use App\Application\TerminalSafety;
use App\Application\Workflows;
use App\Infrastructure\MinerAgent\Contract;
use App\Infrastructure\MinerAgent\ReplayMutations;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\WorkflowFixtures;
use Tests\TestCase;

class StoppedEvidenceArtifactsTest extends TestCase
{
    use WorkflowFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate:fresh', ['--force' => true]);
        Queue::fake();
    }

    /** @param array<string, mixed> $facts
     * @return array<string, mixed>
     */
    private function terminal(array $facts = []): array
    {
        $target = $this->workflowTarget($facts);
        $target['run'] = app(Workflows::class)->create($target['actor'], $target['miner'], $target['slot'], $target['profile'], (string) Str::uuid());
        app(ExactTargets::class)->plan($target['actor'], $target['run'], 'resume', [], (string) Str::uuid());
        app(Workflows::class)->abort($target['actor'], $target['run'], 1, (string) Str::uuid());

        return $target;
    }

    public function test_success_retains_fresh_identity_runtime_and_versioned_synthetic_metrics(): void
    {
        $target = $this->terminal();
        app(TerminalSafety::class)->run($target['run']);
        $this->assertSame('verified_stopped', DB::table('workflow_runs')->where('id', $target['run'])->value('safety_state'));
        $event = DB::table('terminal_safety_events')->where('workflow_id', $target['run'])->where('state', 'verified_stopped')->first();
        $proof = app(TerminalSafety::class)->document($event);
        $this->assertCount(3, $proof['reading']['read_refs']);
        foreach (['observation', 'runtime_status', 'stop_metrics'] as $index => $operation) {
            $reference = $proof['reading']['read_refs'][$index];
            $source = DB::table('target_read_artifacts')->where('id', substr($reference['ref'], strlen('target-read-artifacts/')))->first();
            $this->assertSame($target['run'], $source->workflow_id);
            $this->assertSame($operation, $source->operation);
            $this->assertSame($reference['sha256'], hash('sha256', $source->document));
            $this->assertGreaterThanOrEqual($proof['not_before_ms'], Carbon::parse($source->recorded_at)->getTimestampMs());
            if ($operation === 'stop_metrics') {
                $metrics = json_decode($source->document, true, flags: JSON_THROW_ON_ERROR);
                $this->assertSame('replay-stop-metrics-1.0', $metrics['schema_version']);
                $this->assertSame('synthetic', $metrics['source_class']);
                $this->assertSame('runtime_model', $metrics['basis']);
                $this->assertSame($proof['reading']['read_refs'][1], $metrics['runtime_ref']);
                $this->assertSame(0, $metrics['power_w']);
                $this->assertSame(Carbon::parse($source->recorded_at)->getTimestampMs(), $metrics['observed_at_ms']);
            }
        }
    }

    /** @return array<string, array{string}> */
    public static function invalidSources(): array
    {
        $cases = ['empty', 'duplicate', 'missing', 'hash', 'stored_hash', 'operation', 'stale', 'future', 'identity_payload', 'runtime_payload', 'metrics_payload', 'metrics_time', 'metrics_version', 'cross_run'];

        return array_combine($cases, array_map(fn ($case) => [$case], $cases));
    }

    #[DataProvider('invalidSources')]
    public function test_unbound_sources_cannot_complete_a_workflow(string $case): void
    {
        $target = $this->terminal();
        $other = $case === 'cross_run' ? $this->terminal(['mac_address' => '020000000002', 'serial_number' => 'synthetic-other-serial', 'controller_id' => 'synthetic-other-controller']) : null;
        $this->app->instance(ReplayMutations::class, new class($case, $other['run'] ?? null) extends ReplayMutations
        {
            public function __construct(private string $case, private ?string $otherRun) {}

            public function stopEvidence(string $runId, \Closure $cancelled, int $deadlineMs): array
            {
                $reading = parent::stopEvidence($runId, $cancelled, $deadlineMs);
                if ($this->case === 'empty') {
                    $reading['read_refs'] = [];
                } elseif ($this->case === 'duplicate') {
                    $reading['read_refs'][1] = $reading['read_refs'][0];
                } elseif ($this->case === 'missing') {
                    $reading['read_refs'][0]['ref'] = 'target-read-artifacts/'.Str::ulid();
                } elseif ($this->case === 'hash') {
                    $reading['read_refs'][0]['sha256'] = str_repeat('0', 64);
                } elseif ($this->case === 'operation') {
                    [$reading['read_refs'][0], $reading['read_refs'][1]] = [$reading['read_refs'][1], $reading['read_refs'][0]];
                } elseif ($this->case === 'cross_run') {
                    $reading['read_refs'][2] = parent::stopEvidence($this->otherRun, $cancelled, $deadlineMs)['read_refs'][2];
                } else {
                    $index = match ($this->case) {
                        'runtime_payload' => 1,
                        'metrics_payload', 'metrics_time', 'metrics_version' => 2,
                        default => 0,
                    };
                    $row = (array) DB::table('target_read_artifacts')->where('id', substr($reading['read_refs'][$index]['ref'], strlen('target-read-artifacts/')))->first();
                    $row['id'] = (string) Str::ulid();
                    $data = json_decode($row['document'], true, flags: JSON_THROW_ON_ERROR);
                    if ($this->case === 'stale' || $this->case === 'future') {
                        $row['recorded_at'] = now()->addSeconds($this->case === 'stale' ? -1 : 1)->format('Y-m-d H:i:s.v');
                    } elseif ($this->case === 'identity_payload') {
                        $data['serial_number'] = 'synthetic-unrelated-serial';
                    } elseif ($this->case === 'runtime_payload') {
                        $data['mining'] = true;
                    } elseif ($this->case === 'metrics_payload') {
                        $data['power_w'] = 100;
                    } elseif ($this->case === 'metrics_time') {
                        $data['observed_at_ms'] = now()->subSecond()->getTimestampMs();
                    } elseif ($this->case === 'metrics_version') {
                        $data['schema_version'] = 'unsupported-version';
                    }
                    $row['document'] = Contract::canonicalJson($data);
                    $row['content_hash'] = $this->case === 'stored_hash' ? str_repeat('0', 64) : hash('sha256', $row['document']);
                    DB::table('target_read_artifacts')->insert($row);
                    $reading['read_refs'][$index] = ['ref' => 'target-read-artifacts/'.$row['id'], 'sha256' => $row['content_hash']];
                }

                return $reading;
            }
        });
        app(TerminalSafety::class)->run($target['run']);
        $run = DB::table('workflow_runs')->where('id', $target['run'])->first();
        $this->assertSame('attention_required', $run->safety_state);
        $this->assertNull($run->completed_at);
        $this->assertSame(0, DB::table('terminal_safety_events')->where('workflow_id', $target['run'])->where('state', 'verified_stopped')->count());
    }

    public function test_unsupported_measurements_remain_explicit_in_the_raw_source(): void
    {
        $target = $this->terminal();
        $state = json_decode(DB::table('replay_target_states')->where('workflow_id', $target['run'])->value('state'), true, flags: JSON_THROW_ON_ERROR);
        $state['stop_metrics'] = ['capabilities' => ['hashrate' => false, 'power' => false, 'fans' => false], 'hashrate_ths' => null, 'power_w' => null, 'fan_rpm' => null];
        DB::table('replay_target_states')->where('workflow_id', $target['run'])->update(['state' => Contract::canonicalJson($state)]);
        app(TerminalSafety::class)->run($target['run']);
        $this->assertSame('verified_stopped', DB::table('workflow_runs')->where('id', $target['run'])->value('safety_state'));
        $source = DB::table('target_read_artifacts')->where('workflow_id', $target['run'])->where('operation', 'stop_metrics')->first();
        $metrics = json_decode($source->document, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('replay_state', $metrics['basis']);
        $this->assertNull($metrics['power_w']);
        $this->assertSame(Contract::canonicalJson($state['stop_metrics']['capabilities']), Contract::canonicalJson($metrics['capabilities']));
    }
}
