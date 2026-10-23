<?php

namespace Tests\Database;

use App\Application\ExactTargets;
use App\Application\FirmwareCatalog;
use App\Application\FirmwareTransitions;
use App\Application\Profiles;
use App\Application\Workflows;
use App\Domain\WorkflowFailure;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CatalogArtifacts;
use Tests\Support\WorkflowFixtures;
use Tests\TestCase;
use Tests\Unit\FirmwareDriverTest;

class FirmwareCatalogIntegrationTest extends TestCase
{
    use WorkflowFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate:fresh', ['--force' => true]);
        Queue::fake();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(storage_path('firmware-private'));
        parent::tearDown();
    }

    private function catalogTransition(): array
    {
        $target = $this->workflowTarget(['firmware_family' => 'stock']);
        $file = tempnam(sys_get_temp_dir(), 'firmware-text-');
        file_put_contents($file, CatalogArtifacts::BYTES);
        try {
            $id = app(FirmwareCatalog::class)->intake($target['actor'], CatalogArtifacts::manifest(), $file, true);
        } finally {
            unlink($file);
        }
        $configuration = config('profiles.defaults');
        $configuration['firmware_catalog'] = [$id];
        $profile = DB::table('profile_versions')->where('id', $target['profile'])->value('profile_id');
        $version = app(Profiles::class)->publish($target['actor'], $profile, $configuration);
        $run = app(Workflows::class)->create($target['actor'], $target['miner'], $target['slot'], $version, (string) Str::uuid());
        $request = FirmwareDriverTest::request();
        $request['destination'] = app(FirmwareCatalog::class)->resolve($target['actor'], $version, $id, 'S21', 'synthetic-board')['artifact'];
        $manifest = app(FirmwareTransitions::class)->plan($target['actor'], $run, $request, (string) Str::uuid());

        return $target + ['artifact' => $id, 'manifest' => $manifest, 'run' => $run, 'request' => $request];
    }

    public function test_catalog_bytes_and_frozen_revision_reach_real_executor_and_vendor_audit(): void
    {
        $target = $this->catalogTransition();
        $result = app(ExactTargets::class)->execute($target['manifest']);
        $this->assertSame('verified', $result['state']);
        $this->assertSame($result, app(ExactTargets::class)->execute($target['manifest']));
        $this->assertSame(1, DB::table('target_evidence')->where('phase', 'firmware_catalog')->count());
        $this->assertSame(1, DB::table('target_evidence')->where('phase', 'firmware_vendor')->count());
        $selection = json_decode(DB::table('target_evidence')->where('phase', 'firmware_catalog')->value('document'), true);
        $this->assertSame('firmware-artifacts/'.$target['artifact'], $selection['artifacts'][0]['ref']);
        $this->assertSame(DB::table('firmware_artifacts')->value('content_hash'), $selection['artifacts'][0]['sha256']);
        $bundle = app(FirmwareTransitions::class)->diagnosticBundle($target['actor'], $target['run']);
        $this->assertNotEmpty($bundle['artifacts']);
        $this->assertSame(1, DB::table('replay_mutation_effects')->count());
    }

    public static function changedArtifacts(): array
    {
        return ['revoked' => ['revoked'], 'substituted bytes' => ['substituted']];
    }

    #[DataProvider('changedArtifacts')]
    public function test_an_artifact_changed_after_planning_is_blocked_before_any_effect(string $change): void
    {
        $target = $this->catalogTransition();
        if ($change === 'revoked') {
            app(FirmwareCatalog::class)->revoke($target['actor'], $target['artifact'], 'Synthetic review withdrawn.');
        } else {
            file_put_contents(storage_path('firmware-private/'.$target['artifact']), str_repeat('x', strlen(CatalogArtifacts::BYTES)));
        }
        $this->assertSame('blocked', app(ExactTargets::class)->execute($target['manifest'])['state']);
        $this->assertSame(0, DB::table('replay_mutation_effects')->count());
        $this->assertSame(0, DB::table('target_evidence')->where('phase', 'firmware_effect')->count());
    }

    public function test_a_catalog_reference_without_approved_bytes_cannot_be_planned(): void
    {
        $target = $this->workflowTarget(['firmware_family' => 'stock']);
        $run = app(Workflows::class)->create($target['actor'], $target['miner'], $target['slot'], $target['profile'], (string) Str::uuid());
        $request = FirmwareDriverTest::request();
        $request['destination']['ref'] = 'firmware-artifacts/'.Str::ulid();
        $this->expectException(WorkflowFailure::class);
        app(FirmwareTransitions::class)->plan($target['actor'], $run, $request, (string) Str::uuid());
    }
}
