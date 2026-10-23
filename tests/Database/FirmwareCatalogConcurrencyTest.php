<?php

namespace Tests\Database;

use App\Application\CatalogFirmwareTransitions;
use App\Application\ExactTargets;
use App\Application\FirmwareCatalog;
use App\Application\FirmwareTransitions;
use App\Application\Profiles;
use App\Application\Workflows;
use App\Domain\FirmwarePlan;
use App\Domain\WorkflowFailure;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use Tests\Support\CatalogArtifacts;
use Tests\Support\ReusesDatabaseSchema;
use Tests\Support\WorkflowFixtures;
use Tests\TestCase;
use Tests\Unit\FirmwareDriverTest;

class FirmwareCatalogConcurrencyTest extends TestCase
{
    use ReusesDatabaseSchema;
    use WorkflowFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        config(['database.connections.catalog_peer' => config('database.connections.mariadb')]);
    }

    protected function tearDown(): void
    {
        DB::setDefaultConnection('mariadb');
        DB::purge('catalog_peer');
        File::deleteDirectory(storage_path('firmware-private'));
        parent::tearDown();
    }

    private function transition(?string $artifact = null, bool $plan = true, array $facts = []): array
    {
        $target = $this->workflowTarget($facts + ['firmware_family' => 'stock']);
        if ($artifact === null) {
            $file = tempnam(sys_get_temp_dir(), 'catalog-concurrency-');
            file_put_contents($file, CatalogArtifacts::BYTES);
            try {
                $artifact = app(FirmwareCatalog::class)->intake($target['actor'], CatalogArtifacts::manifest(), $file, true);
            } finally {
                unlink($file);
            }
        }
        $data = config('profiles.defaults');
        $data['firmware_catalog'] = [$artifact];
        $profile = DB::table('profile_versions')->where('id', $target['profile'])->value('profile_id');
        $version = app(Profiles::class)->publish($target['actor'], $profile, $data);
        $run = app(Workflows::class)->create($target['actor'], $target['miner'], $target['slot'], $version, (string) Str::uuid());
        $request = FirmwareDriverTest::request();
        $resolved = app(FirmwareCatalog::class)->resolve($target['actor'], $version, $artifact, 'S21', 'synthetic-board');
        $request['destination'] = $resolved['artifact'];
        $manifest = $plan ? app(FirmwareTransitions::class)->plan($target['actor'], $run, $request, (string) Str::uuid()) : null;

        return $target + compact('artifact', 'version', 'run', 'request', 'manifest', 'resolved');
    }

    private function revokeFromPeer(array $target): void
    {
        DB::setDefaultConnection('catalog_peer');
        try {
            app(FirmwareCatalog::class)->revoke($target['actor'], $target['artifact'], 'Synthetic concurrent withdrawal');
        } finally {
            DB::setDefaultConnection('mariadb');
        }
    }

    public function test_current_revocation_read_rejects_a_commit_after_the_transaction_snapshot(): void
    {
        $target = $this->transition();
        $this->assertSame('REPEATABLE-READ', DB::selectOne('SELECT @@tx_isolation AS isolation_level')->isolation_level);
        DB::beginTransaction();
        try {
            $this->assertFalse(DB::table('firmware_artifact_revocations')->where('artifact_id', $target['artifact'])->exists());
            $this->revokeFromPeer($target);
            $this->assertTrue(DB::connection('catalog_peer')->table('firmware_artifact_revocations')->where('artifact_id', $target['artifact'])->exists());
            $this->expectException(WorkflowFailure::class);
            $this->expectExceptionMessage('invalid_destination');
            app(FirmwareCatalog::class)->verify($target['resolved']['artifact'], $target['resolved']['revision']);
        } finally {
            DB::rollBack();
        }
    }

    public function test_guarded_effect_rejects_a_withdrawal_committed_after_its_snapshot(): void
    {
        $target = $this->transition();
        $before = function () use ($target): void {
            $this->assertGreaterThan(0, DB::transactionLevel());
            $this->assertFalse(DB::table('firmware_artifact_revocations')->where('artifact_id', $target['artifact'])->exists());
            $this->revokeFromPeer($target);
        };
        $this->app->instance(FirmwareCatalog::class, new class($before) extends FirmwareCatalog
        {
            public function __construct(private ?Closure $before) {}

            public function verify(array $artifact, ?array $revision = null): array
            {
                if ($this->before !== null) {
                    $before = $this->before;
                    $this->before = null;
                    $before();
                }

                return parent::verify($artifact, $revision);
            }
        });
        $result = app(ExactTargets::class)->execute($target['manifest']);
        $this->assertSame('blocked', $result['state'], json_encode($result));
        $this->assertSame('invalid_destination', $result['code']);
        $this->assertSame(0, DB::table('target_evidence')->where('phase', 'firmware_effect')->count());
        $this->assertSame(0, DB::table('replay_mutation_effects')->count());
    }

    public function test_planning_and_execution_of_distinct_workflows_share_registry_then_artifact_lock_order(): void
    {
        $executor = $this->transition();
        $planner = $this->transition($executor['artifact'], false, ['mac_address' => '020000000002', 'serial_number' => 'synthetic-serial-2', 'controller_id' => 'synthetic-controller-2']);
        $input = new InputStream;
        $execute = new Process([PHP_BINARY, base_path('tests/Fixtures/catalog-lock-order.php'), 'execute', $executor['manifest']]);
        $execute->setInput($input)->setTimeout(15);
        $requestFile = tempnam(sys_get_temp_dir(), 'catalog-plan-');
        file_put_contents($requestFile, json_encode($planner['request'], JSON_THROW_ON_ERROR));
        $plan = new Process([PHP_BINARY, base_path('tests/Fixtures/catalog-lock-order.php'), 'plan', (string) $planner['actor']->getKey(), $planner['run'], $requestFile]);
        $plan->setTimeout(15);
        try {
            $execute->start();
            $this->assertTrue($execute->waitUntil(fn ($type, $buffer) => str_contains($buffer, 'executor_registry_locked')), $execute->getOutput().$execute->getErrorOutput());
            $plan->start();
            $this->assertTrue($plan->waitUntil(fn ($type, $buffer) => str_contains($buffer, 'planner_registry_requested')), $plan->getOutput().$plan->getErrorOutput());
            $input->write("continue\n");
            $input->close();
            $execute->wait();
            $plan->wait();
            $this->assertSame(0, $execute->getExitCode(), $execute->getOutput().$execute->getErrorOutput());
            $this->assertSame(0, $plan->getExitCode(), $plan->getOutput().$plan->getErrorOutput());
            $this->assertStringContainsString('"state":"verified"', $execute->getOutput());
            $this->assertSame(2, DB::table('target_manifests')->count());
        } finally {
            $execute->stop(0);
            $plan->stop(0);
            unlink($requestFile);
        }
    }

    public function test_selection_approval_and_use_lock_multiple_artifacts_in_id_order(): void
    {
        $actor = $this->operator(true);
        $bytes = "Harmless synthetic stock intermediate bytes.\n";
        $metadata = array_replace(CatalogArtifacts::manifest(), ['family' => 'stock', 'version' => 'synthetic-stock-1.0', 'sha256' => hash('sha256', $bytes), 'size_bytes' => strlen($bytes)]);
        $file = tempnam(sys_get_temp_dir(), 'catalog-intermediate-');
        file_put_contents($file, $bytes);
        try {
            $intermediate = app(FirmwareCatalog::class)->intake($actor, $metadata, $file, true);
        } finally {
            unlink($file);
        }
        $target = $this->transition();
        $data = config('profiles.defaults');
        $data['firmware_catalog'] = [$target['artifact'], $intermediate];
        $next = $this->workflowTarget(['firmware_family' => 'braiins', 'mac_address' => '020000000002', 'serial_number' => 'synthetic-serial-2', 'controller_id' => 'synthetic-controller-2']);
        $profile = DB::table('profile_versions')->where('id', $next['profile'])->value('profile_id');
        $version = app(Profiles::class)->publish($next['actor'], $profile, $data);
        $runId = app(Workflows::class)->create($next['actor'], $next['miner'], $next['slot'], $version, (string) Str::uuid());
        $request = FirmwareDriverTest::request('braiins');
        $request['destination'] = $target['request']['destination'];
        $request['intermediate'] = app(FirmwareCatalog::class)->resolve($target['actor'], $version, $intermediate, 'S21', 'synthetic-board')['artifact'];
        $locked = [];
        DB::listen(function (QueryExecuted $query) use (&$locked): void {
            if (str_contains($query->sql, '`firmware_artifacts`') && str_contains($query->sql, 'for update')) {
                $locked[] = $query->bindings[0];
            }
        });
        $expected = [$target['artifact'], $intermediate];
        sort($expected, SORT_STRING);
        foreach (['selection', 'approval', 'use'] as $operation) {
            $locked = [];
            DB::transaction(function () use ($target, $runId, $request, $expected, $operation): void {
                if ($operation === 'selection') {
                    app(FirmwareCatalog::class)->validateSelection(array_reverse($expected));
                } elseif ($operation === 'approval') {
                    app(CatalogFirmwareTransitions::class)->approve($target['actor'], $runId, FirmwarePlan::build($request));
                } else {
                    app(CatalogFirmwareTransitions::class)->verify(FirmwarePlan::build($request));
                }
            });
            $this->assertSame($expected, $locked, $operation);
        }
    }
}
