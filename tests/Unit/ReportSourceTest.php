<?php

namespace Tests\Unit;

use App\Application\Profiles;
use App\Application\Reports;
use App\Domain\CanonicalJson;
use App\Domain\ComponentEvidence;
use App\Domain\ReportData;
use Illuminate\Container\Container;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\ReportFixtures;

class ReportSourceTest extends TestCase
{
    use ReportFixtures;

    private mixed $previousContainer;

    private mixed $previousFacades;

    private mixed $previousDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousContainer = Container::getInstance();
        $this->previousFacades = Facade::getFacadeApplication();
        $this->previousDatabase = DB::getFacadeRoot();
        $container = new Container;
        Container::setInstance($container);
        Facade::setFacadeApplication($container);
        $container->instance(Profiles::class, new class extends Profiles
        {
            public function configuration(string $version): array
            {
                return ['test_policy' => ['version' => 'test-policy-1.0']];
            }
        });
        DB::swap(new SQLiteConnection(new \PDO('sqlite::memory:')));
        // Retained-row SQL behavior only; MariaDB lifecycle coverage is in ReportTest.
        foreach ([
            'workflow_events' => 'id TEXT, workflow_id TEXT, accepted INTEGER, to_state TEXT, version INTEGER, sequence INTEGER, evidence TEXT, reason TEXT',
            'profile_versions' => 'id TEXT, version INTEGER, schema_version TEXT, content_hash TEXT',
            'chassis_facts' => 'chassis_id TEXT, recorded_at TEXT, sequence INTEGER',
            'test_evaluations' => 'id TEXT, workflow_id TEXT, document TEXT, content_hash TEXT',
            'telemetry_samples' => 'id TEXT, workflow_id TEXT, artifact_id TEXT, document TEXT, content_hash TEXT',
            'telemetry_artifacts' => 'id TEXT, workflow_id TEXT, raw TEXT, content_hash TEXT',
            'component_evidence' => 'id TEXT, sample_id TEXT, artifact_id TEXT, document TEXT, content_hash TEXT',
        ] as $table => $columns) {
            DB::statement('CREATE TABLE '.$table.' ('.$columns.')');
        }
    }

    protected function tearDown(): void
    {
        DB::clearResolvedInstance('db');
        Facade::setFacadeApplication($this->previousFacades);
        Container::setInstance($this->previousContainer);
        if ($this->previousDatabase !== null) {
            DB::swap($this->previousDatabase);
        }
        parent::tearDown();
    }

    public function test_evaluated_snapshot_retains_owned_component_bytes_and_frozen_firmware_readback(): void
    {
        $run = $this->retainedRun();
        $data = (new \ReflectionMethod(Reports::class, 'initial'))->invoke(new Reports, $run);
        ReportData::validate($data);
        $component = DB::table('component_evidence')->first();
        $this->assertSame(CanonicalJson::decode($component->document), $data['components'][0]);
        $this->assertContains(['ref' => 'component-evidence/'.$component->id, 'sha256' => $component->content_hash], $data['evidence']);
        $this->assertSame('FAIL', $data['run']['outcome']);
        $this->assertSame(['state' => 'known', 'value' => 'synthetic-2.0'], $data['firmware']['version']);
        $this->assertSame('synthetic-1.0', $data['internal']['target']['firmware_version']);
    }

    #[DataProvider('invalidComponents')]
    public function test_component_sources_reject_foreign_missing_or_changed_evidence(string $scenario): void
    {
        $run = $this->retainedRun();
        $component = DB::table('component_evidence')->first();
        $hash = $component->content_hash;
        match ($scenario) {
            'foreign' => DB::table('telemetry_samples')->update(['workflow_id' => $this->id(9)]),
            'missing' => DB::table('telemetry_samples')->delete(),
            'stored_hash' => DB::table('component_evidence')->update(['content_hash' => str_repeat('0', 64)]),
            'bytes' => DB::table('component_evidence')->update(['document' => '{}']),
            'reference_hash' => $hash = str_repeat('0', 64),
        };
        $this->expectException(\InvalidArgumentException::class);
        (new \ReflectionMethod(Reports::class, 'source'))->invoke(new Reports, 'component_evidence', $component->id, $run->id, $hash);
    }

    public static function invalidComponents(): array
    {
        return array_map(fn ($value) => [$value], ['foreign', 'missing', 'stored_hash', 'bytes', 'reference_hash']);
    }

    #[DataProvider('unevaluatedOutcomes')]
    public function test_unevaluated_firmware_is_unavailable_instead_of_promoting_intake_values(string $outcome): void
    {
        $run = $this->retainedRun();
        $run->outcome = $outcome;
        DB::table('workflow_events')->update(['evidence' => '[]']);
        $data = (new \ReflectionMethod(Reports::class, 'initial'))->invoke(new Reports, $run);
        ReportData::validate($data);
        $expected = array_fill_keys(['family', 'version'], ['state' => 'unavailable', 'value' => null]);
        $this->assertSame($expected, $data['firmware']);
        $this->assertSame($expected, ReportData::project($data, 'customer')['firmware']);
        $this->assertSame('synthetic-1.0', $data['internal']['target']['firmware_version']);
    }

    public static function unevaluatedOutcomes(): array
    {
        return [['ABORTED'], ['BLOCKED']];
    }

    public function test_partial_frozen_readback_does_not_fill_missing_firmware_from_intake(): void
    {
        $run = $this->retainedRun();
        $row = DB::table('test_evaluations')->first();
        $evaluation = CanonicalJson::decode($row->document);
        $evaluation['input_refs'] = [];
        unset($evaluation['inputs']['configuration_proof']['readback']['firmware_version']);
        $document = CanonicalJson::encode($evaluation);
        $hash = hash('sha256', $document);
        DB::table('test_evaluations')->update(['document' => $document, 'content_hash' => $hash]);
        DB::table('workflow_events')->update(['evidence' => json_encode([['ref' => 'test-evaluations/'.$row->id, 'sha256' => $hash]], JSON_THROW_ON_ERROR)]);
        $data = (new \ReflectionMethod(Reports::class, 'initial'))->invoke(new Reports, $run);
        $this->assertSame(['state' => 'known', 'value' => 'vnish'], $data['firmware']['family']);
        $this->assertSame(['state' => 'unavailable', 'value' => null], $data['firmware']['version']);
    }

    private function id(int $value): string
    {
        return '01K'.str_pad((string) $value, 23, '0', STR_PAD_LEFT);
    }

    private function retainedRun(): \stdClass
    {
        $run = (object) ['id' => $this->id(1), 'miner_id' => $this->id(1), 'chassis_id' => $this->id(1), 'profile_version_id' => $this->id(3), 'outcome' => 'FAIL', 'result_at' => '2026-10-15 06:00:00.000', 'target_snapshot' => json_encode(['controller_id' => $this->id(1), 'identity' => ['model' => 'S21'], 'firmware_family' => 'stock', 'firmware_version' => 'synthetic-1.0'], JSON_THROW_ON_ERROR)];
        DB::table('profile_versions')->insert(['id' => $run->profile_version_id, 'version' => 1, 'schema_version' => 'profiles-1.0', 'content_hash' => str_repeat('a', 64)]);
        $sample = CanonicalJson::encode(['synthetic' => true]);
        DB::table('telemetry_samples')->insert(['id' => $this->id(4), 'workflow_id' => $run->id, 'artifact_id' => $this->id(5), 'document' => $sample, 'content_hash' => hash('sha256', $sample)]);
        DB::table('telemetry_artifacts')->insert(['id' => $this->id(5), 'workflow_id' => $run->id, 'raw' => '{}', 'content_hash' => hash('sha256', '{}')]);
        $component = CanonicalJson::encode(['schema_version' => ComponentEvidence::VERSION, 'parser_version' => ComponentEvidence::PARSER, 'sample_id' => $this->id(4), 'facts' => []]);
        $componentHash = hash('sha256', $component);
        DB::table('component_evidence')->insert(['id' => $this->id(6), 'sample_id' => $this->id(4), 'artifact_id' => $this->id(5), 'document' => $component, 'content_hash' => $componentHash]);
        $evaluation = $this->reportData('FAIL')['evaluation']['value'];
        $evaluation += ['profile_version_id' => $run->profile_version_id, 'workflow_version' => 1];
        $evaluation['inputs']['configuration_proof'] = ['verified' => true, 'reason' => 'configuration_verified', 'readback' => ['firmware_family' => 'vnish', 'firmware_version' => 'synthetic-2.0']];
        $evaluation['input_refs'] = [['ref' => 'telemetry-samples/'.$this->id(4), 'sha256' => hash('sha256', $sample)], ['ref' => 'component-evidence/'.$this->id(6), 'sha256' => $componentHash]];
        $document = CanonicalJson::encode($evaluation);
        $hash = hash('sha256', $document);
        DB::table('test_evaluations')->insert(['id' => $this->id(7), 'workflow_id' => $run->id, 'document' => $document, 'content_hash' => $hash]);
        DB::table('workflow_events')->insert(['id' => $this->id(2), 'workflow_id' => $run->id, 'accepted' => 1, 'to_state' => 'finalizing', 'version' => 2, 'sequence' => 2, 'evidence' => json_encode([['ref' => 'test-evaluations/'.$this->id(7), 'sha256' => $hash]], JSON_THROW_ON_ERROR), 'reason' => 'stage_verified']);

        return $run;
    }
}
