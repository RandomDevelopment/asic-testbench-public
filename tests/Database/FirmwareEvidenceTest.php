<?php

namespace Tests\Database;

use App\Application\FirmwareEvidence;
use App\Domain\CanonicalJson;
use App\Domain\FirmwareClassifier;
use App\Infrastructure\MinerAgent\Contract;
use App\Livewire\Inventory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ReusesDatabaseSchema;
use Tests\Support\WorkflowFixtures;
use Tests\TestCase;

class FirmwareEvidenceTest extends TestCase
{
    use ReusesDatabaseSchema;
    use WorkflowFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
    }

    public static function savedObservations(): iterable
    {
        $synthetic = '{"firmware_family":"vnish","firmware_version":"1.2.3","build_name":"MegaMiner"}';
        yield 'explicit family' => [$synthetic, ['ref' => 'inventory-test', 'sha256' => hash('sha256', $synthetic), 'source_class' => 'synthetic', 'parser_version' => 'inventory-test-1.0'], 'vnish', 'confirmed', '1.2.3'];

        $manifest = CanonicalJson::decode(file_get_contents(__DIR__.'/../firmware-replay/manifest.json'));
        foreach ($manifest['cases'] as $case) {
            if ($case['kind'] === 'classification' && $case['format'] === 'observation' && $case['source_class'] === 'sanitized-capture') {
                $artifact = ['ref' => 'sanitized-capture/'.$case['name'], 'sha256' => $case['raw_sha256'], 'source_class' => $case['source_class'], 'parser_version' => $case['provenance']['source_parser_version']];
                yield $case['name'] => [$case['payload'], $artifact, $case['expected']['family'], $case['expected']['confidence'], $case['expected']['version']];
            }
        }
    }

    #[DataProvider('savedObservations')]
    public function test_saved_candidate_evidence_is_advisory_and_preserves_source_provenance(string $payload, array $artifact, ?string $family, string $confidence, string $version): void
    {
        $actor = $this->operator();
        $original = $this->observation($actor);
        $row = DB::table('discovery_candidates')->where('id', $original)->first();
        $candidate = (string) Str::ulid();
        DB::table('discovery_candidates')->insert(array_replace((array) $row, [
            'id' => $candidate,
            'address' => '192.0.2.2',
            'correlation_id' => (string) Str::uuid(),
            'observation' => $payload,
            'artifact' => CanonicalJson::encode($artifact),
        ]));
        $before = DB::table('discovery_candidates')->where('id', $candidate)->first();
        $result = app(FirmwareEvidence::class)->candidate($candidate);
        $this->assertSame($family, $result['family']);
        $this->assertSame($confidence, $result['confidence']);
        $this->assertSame($version, $result['version']);
        $this->assertNull($result['distributor']);
        $this->assertSame('$.firmware_family', $result['fields']['family']['path']);
        $this->assertEquals(array_replace($artifact, ['ref' => 'discovery-candidates/'.$candidate]), $result['evidence']);
        $this->assertEquals($artifact, $result['source_artifact']);
        $this->assertFalse($result['transition_authorized']);
        $this->assertEquals($before, DB::table('discovery_candidates')->where('id', $candidate)->first());
        $this->assertSame(0, DB::table('target_manifests')->count());
    }

    public function test_intake_and_selected_profile_plan_show_detection_without_granting_a_write(): void
    {
        $target = $this->workflowTarget(['firmware_family' => 'luxos', 'firmware_version' => '2026.10.1']);
        Livewire::actingAs($target['actor'])->test(Inventory::class)
            ->set('candidate', $target['candidate'])->call('review')->assertHasNoErrors()
            ->set('workflowProfile', $target['profile'])
            ->assertSee('Firmware detection')->assertSee('luxos')->assertSee('2026.10.1')
            ->assertSee('Firmware planning evidence')
            ->assertSee('Detection does not authorize firmware changes.')
            ->assertViewHas('firmware', fn ($result) => $result['parser_version'] === FirmwareClassifier::PARSER && $result['transition_authorized'] === false);
        $this->assertSame(0, DB::table('target_manifests')->count());
    }

    public function test_missing_firmware_remains_unknown_in_the_intake(): void
    {
        $actor = $this->operator();
        $candidate = $this->observation($actor);
        Livewire::actingAs($actor)->test(Inventory::class)
            ->set('candidate', $candidate)->call('review')
            ->assertSee('Firmware detection needs review.')
            ->assertViewHas('firmware', fn ($result) => $result['family'] === null && $result['confidence'] === 'unknown');
    }

    public function test_pinned_replay_projection_keeps_the_original_raw_reference_without_inventing_firmware(): void
    {
        $actor = $this->operator();
        $candidate = $this->observation($actor);
        $row = DB::table('discovery_candidates')->where('id', $candidate)->first();
        $copy = (array) $row;
        $copy['id'] = (string) Str::ulid();
        $copy['address'] = '192.0.2.2';
        $copy['correlation_id'] = (string) Str::uuid();
        $copy['artifact'] = CanonicalJson::encode(Contract::artifact());
        DB::table('discovery_candidates')->insert($copy);
        $result = app(FirmwareEvidence::class)->candidate($copy['id']);
        $this->assertSame('unknown', $result['confidence']);
        $this->assertNull($result['family']);
        $this->assertEquals(Contract::artifact(), $result['source_artifact']);
        $this->assertNotSame($result['source_artifact']['sha256'], $result['evidence']['sha256']);
    }

    public function test_tampered_artifact_metadata_cannot_be_used_for_intake_detection(): void
    {
        $actor = $this->operator();
        $candidate = $this->observation($actor, ['firmware_family' => 'vnish', 'firmware_version' => '1.2.3']);
        $row = DB::table('discovery_candidates')->where('id', $candidate)->first();
        // Insert a separate synthetic imported row; retained evidence stays immutable.
        $copy = (array) $row;
        $copy['id'] = (string) Str::ulid();
        $copy['address'] = '192.0.2.2';
        $copy['artifact'] = json_encode(array_replace(json_decode($row->artifact, true), ['sha256' => str_repeat('0', 64)]));
        $copy['correlation_id'] = (string) Str::uuid();
        DB::table('discovery_candidates')->insert($copy);
        $this->expectException(InvalidArgumentException::class);
        app(FirmwareEvidence::class)->candidate($copy['id']);
    }
}
