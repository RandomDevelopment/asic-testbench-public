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

    public function test_saved_candidate_evidence_is_advisory_and_preserves_source_provenance(): void
    {
        $actor = $this->operator();
        $candidate = $this->observation($actor, ['firmware_family' => 'vnish', 'firmware_version' => '1.2.3', 'build_name' => 'MegaMiner']);
        $before = DB::table('discovery_candidates')->where('id', $candidate)->first();
        $result = app(FirmwareEvidence::class)->candidate($candidate);
        $this->assertSame('vnish', $result['family']);
        $this->assertSame('confirmed', $result['confidence']);
        $this->assertNull($result['distributor']);
        $this->assertSame('$.firmware_family', $result['fields']['family']['path']);
        $this->assertSame('discovery-candidates/'.$candidate, $result['evidence']['ref']);
        $this->assertSame(hash('sha256', $before->observation), $result['evidence']['sha256']);
        $this->assertSame(json_decode($before->artifact, true), $result['source_artifact']);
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
