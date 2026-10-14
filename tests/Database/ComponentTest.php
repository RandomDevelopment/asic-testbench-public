<?php

namespace Tests\Database;

use App\Application\Components;
use App\Application\Telemetry;
use App\Application\WorkflowScheduler;
use App\Domain\ComponentEvidence;
use App\Livewire\WorkflowIndex;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\TimedWorkflowFixtures;
use Tests\TestCase;

class ComponentTest extends TestCase
{
    use TimedWorkflowFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate:fresh', ['--force' => true]);
        Queue::fake();
    }

    public function test_component_facts_link_to_immutable_raw_and_render_without_policy(): void
    {
        $target = $this->timedWorkflow();
        app(Telemetry::class)->scheduleNext($target['run']);
        app(WorkflowScheduler::class)->run(DB::table('workflow_actions')->where('operation', 'sample')->value('id'));
        $sample = DB::table('telemetry_samples')->first();
        $row = DB::table('component_evidence')->first();
        $this->assertNotNull($row);
        $this->assertSame($row->id, app(Components::class)->extract($sample->id));
        $document = app(Components::class)->document($row);
        $this->assertSame($sample->artifact_id, $row->artifact_id);
        $this->assertSame(ComponentEvidence::PARSER, $row->parser_version);
        $this->assertSame('telemetry-artifacts/'.$sample->artifact_id, $document['raw_ref']);
        $this->assertArrayNotHasKey('outcome', $document);
        $historical = (array) $row;
        $historical['id'] = (string) Str::ulid();
        $historical['parser_version'] = 'synthetic-components-0.9';
        $old = $document;
        $old['parser_version'] = $historical['parser_version'];
        $historical['document'] = json_encode($old, JSON_THROW_ON_ERROR);
        $historical['content_hash'] = hash('sha256', $historical['document']);
        DB::table('component_evidence')->insert($historical);
        $this->assertSame('synthetic-components-0.9', app(Components::class)->document((object) $historical)['parser_version']);
        $this->actingAs($target['actor'])->get(route('workflow.sample.raw', ['workflow' => $target['run'], 'sample' => $sample->id]))->assertOk()->assertHeader('Content-Type', 'application/octet-stream')->assertContent(DB::table('telemetry_artifacts')->where('id', $sample->artifact_id)->value('raw'));
        $this->get(route('workflow.sample.raw', ['workflow' => (string) Str::ulid(), 'sample' => $sample->id]))->assertNotFound();
        $this->assertNull(DB::table('workflow_runs')->where('id', $target['run'])->value('outcome'));
        Livewire::actingAs($target['actor'])->test(WorkflowIndex::class)->set('selectedRun', $target['run'])->call('loadRun')->assertSee('Component evidence')->assertSee('board/0')->assertSee('observed_chips')->assertSee('Source path')->assertSee('synthetic-components-0.9')->assertSee('asicrs-components-1.0')->assertSee('Collection boards: present')->assertSee('Location light absent');
        $migration = require database_path('migrations/2026_10_14_030000_create_component_evidence.php');
        $migration->up();
        $this->expectException(QueryException::class);
        DB::table('component_evidence')->update(['document' => '{}']);
    }
}
