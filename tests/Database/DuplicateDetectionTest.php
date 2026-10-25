<?php

namespace Tests\Database;

use App\Application\ChassisFacts;
use App\Application\DuplicateDetection;
use App\Application\FirmwareCatalog;
use App\Application\MinerIdentity;
use App\Application\Profiles;
use App\Application\WorkflowLeases;
use App\Domain\WorkflowFailure;
use App\Livewire\Inventory;
use App\Livewire\WorkflowIndex;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\CatalogArtifacts;
use Tests\Support\ReusesDatabaseSchema;
use Tests\Support\WorkflowFixtures;
use Tests\TestCase;

class DuplicateDetectionTest extends TestCase
{
    use ReusesDatabaseSchema;
    use WorkflowFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(storage_path('firmware-private'));
        parent::tearDown();
    }

    public function test_authorized_retest_creates_a_new_run_and_preserves_previous_firmware_and_result(): void
    {
        $target = $this->workflowTarget();
        $previous = $this->completedWorkflow($target);
        $service = app(DuplicateDetection::class);
        $summary = $service->inspect($target['decision']['id']);
        $this->assertSame('same_device_retest', $summary['kind']);
        $this->assertSame(1, $summary['previous_count']);
        $this->assertSame('ABORTED', $summary['latest']['outcome']);
        $this->assertSame('synthetic-1.0', $summary['latest']['firmware_version']);
        $key = (string) Str::uuid();
        $retest = $service->start($target['actor'], $target['decision']['id'], $target['slot'], $target['profile'], $key);
        $this->assertNotSame($previous, $retest);
        $this->assertSame($retest, $service->start($target['actor'], $target['decision']['id'], $target['slot'], $target['profile'], $key));
        $this->assertSame(2, DB::table('workflow_runs')->count());
        $this->assertSame('complete', DB::table('workflow_runs')->where('id', $previous)->value('state'));
        $this->assertSame('ABORTED', DB::table('workflow_runs')->where('id', $previous)->value('outcome'));
        $this->assertSame('duplicate_active', $service->inspect($target['decision']['id'])['kind']);
        $this->assertSame($previous, $service->inspect($target['decision']['id'])['latest']['id']);
        $this->assertSame('ABORTED', $service->inspect($target['decision']['id'])['latest']['outcome']);
        $this->expectException(WorkflowFailure::class);
        $service->start($target['actor'], $target['decision']['id'], $target['slot'], $target['profile'], (string) Str::uuid());
    }

    public function test_reused_ip_is_new_equipment_and_duplicate_mac_is_a_known_device(): void
    {
        $target = $this->workflowTarget();
        $duplicate = app(MinerIdentity::class)->match($target['actor'], $this->observation($target['actor'], [], '192.0.2.2'));
        $this->assertSame('seen_before', app(DuplicateDetection::class)->inspect($duplicate['id'])['kind']);
        $different = app(MinerIdentity::class)->match($target['actor'], $this->observation($target['actor'], ['mac_address' => '020000000002', 'serial_number' => 'synthetic-other', 'controller_id' => 'synthetic-other-controller'], '192.0.2.1'));
        $this->assertNotSame($target['miner'], $different['miner_id']);
        $this->assertSame('new_equipment', app(DuplicateDetection::class)->inspect($different['id'])['kind']);
    }

    public function test_controller_replacement_keeps_chassis_test_history_and_blocks_old_controller_intake(): void
    {
        $target = $this->workflowTarget();
        $this->completedWorkflow($target);
        $candidate = $this->observation($target['actor'], ['serial_number' => 'synthetic-replacement', 'controller_id' => 'synthetic-replacement-controller']);
        $identity = app(MinerIdentity::class);
        $decision = $identity->match($target['actor'], $candidate);
        $decision = $identity->resolve($target['actor'], $decision['id'], $target['miner'], 'Synthetic physical controller replacement', 'replacement');
        $service = app(DuplicateDetection::class);
        $this->assertSame('same_device_retest', $service->inspect($decision['id'])['kind']);
        $this->assertSame(1, $service->inspect($decision['id'])['previous_count']);
        $this->assertSame('conflicting_identity', $service->inspect($target['decision']['id'])['kind']);
        $this->assertTrue($service->inspect($target['decision']['id'])['blocked']);
    }

    public function test_intake_shows_retest_history_and_records_an_independent_attempt(): void
    {
        $target = $this->workflowTarget();
        $this->completedWorkflow($target);
        Livewire::actingAs($target['actor'])->test(Inventory::class)
            ->set('candidate', $target['candidate'])->call('review')
            ->assertSee('Same-device retest')->assertSee('Previous test attempts: 1')
            ->set('workflowSlot', $target['slot'])->set('workflowProfile', $target['profile'])
            ->call('startAttempt')->assertHasNoErrors()->assertSee('Workflow recorded.')
            ->assertSee('Duplicate active observation');
        $this->assertSame(2, DB::table('workflow_runs')->count());
    }

    public function test_intake_shows_the_retained_identity_used_by_the_new_workflow(): void
    {
        $target = $this->workflowTarget();
        $candidate = $this->observation($target['actor'], ['mac_address' => null], '192.0.2.2');
        $component = Livewire::actingAs($target['actor'])->test(Inventory::class)
            ->set('candidate', $candidate)->call('review')->assertHasNoErrors()
            ->assertViewHas('intake', fn ($intake) => $intake['target']['mac_address'] === '02:00:00:00:00:01')
            ->assertSeeHtmlInOrder(['Reviewed target', '02:00:00:00:00:01', 'synthetic-serial', 'synthetic-controller'])
            ->set('workflowSlot', $target['slot'])->set('workflowProfile', $target['profile'])
            ->call('startAttempt')->assertHasNoErrors();
        $snapshot = json_decode(DB::table('workflow_runs')->where('id', $component->get('workflowId'))->value('target_snapshot'), true);
        $this->assertSame('02:00:00:00:00:01', $snapshot['identity']['mac_address']);
        $this->assertSame('192.0.2.2', $snapshot['ip_address']);
        $this->assertNull(json_decode(DB::table('discovery_candidates')->where('id', $candidate)->value('observation'), true)['mac_address']);
    }

    public function test_intake_shows_the_matched_chassis_facts_independently_of_history_selection(): void
    {
        $target = $this->workflowTarget();
        $service = app(ChassisFacts::class);
        $chassis = $service->chassisForMiner($target['miner']);
        $facts = ['sticker_model' => 'S21', 'sticker_hashrate_ths' => 188, 'owner' => 'Synthetic target owner', 'visual_condition' => null];
        $previous = $service->record($target['actor'], $chassis, $facts, 'Synthetic verified chassis label.', null);
        $other = app(MinerIdentity::class)->match($target['actor'], $this->observation($target['actor'], ['mac_address' => '020000000002', 'serial_number' => 'synthetic-other', 'controller_id' => 'synthetic-other-controller']));
        $service->record($target['actor'], $service->chassisForMiner($other['miner_id']), array_replace($facts, ['owner' => 'Synthetic other owner', 'sticker_hashrate_ths' => 190]), 'Synthetic other chassis label.', null);
        $component = Livewire::actingAs($target['actor'])->test(Inventory::class)
            ->set('historyMiner', $other['miner_id'])->call('loadFacts')
            ->set('candidate', $target['candidate'])->call('review')
            ->assertViewHas('intake', fn ($intake) => $intake['chassis_facts'] === $facts)
            ->assertSeeHtmlInOrder(['Reviewed target', 'Verified sticker rating', '188 TH/s', 'Owner or customer', 'Synthetic target owner']);
        $zero = array_replace($facts, ['sticker_hashrate_ths' => 0, 'owner' => '0']);
        $service->record($target['actor'], $chassis, $zero, 'Synthetic zero-valued label.', $previous);
        $component->call('$refresh')->assertViewHas('intake', fn ($intake) => $intake['chassis_facts'] === $zero)
            ->assertSeeHtmlInOrder(['Reviewed target', 'Verified sticker rating', '0 TH/s', 'Owner or customer', '0']);
    }

    public function test_intake_reviews_the_selected_immutable_profile_before_start(): void
    {
        $target = $this->workflowTarget();
        $file = tempnam(sys_get_temp_dir(), 'firmware-text-');
        file_put_contents($file, CatalogArtifacts::BYTES);
        try {
            $artifact = app(FirmwareCatalog::class)->intake($target['actor'], CatalogArtifacts::manifest(), $file, true);
        } finally {
            unlink($file);
        }
        $profile = DB::table('profile_versions')->where('id', $target['profile'])->value('profile_id');
        $plan = array_replace(config('profiles.defaults'), ['firmware_catalog' => [$artifact], 'pools' => [['url' => 'stratum+tcp://pool.example.invalid:3333', 'worker_template' => '{{slot}}']], 'worker_template' => '{{site}}.{{miner}}', 'test_policy' => array_replace(config('profiles.defaults.test_policy'), ['duration_seconds' => 3600]), 'print_default' => true, 'final_state' => 'leave-running']);
        $version = app(Profiles::class)->publish($target['actor'], $profile, $plan);
        $component = Livewire::actingAs($target['actor'])->test(Inventory::class)
            ->set('candidate', $target['candidate'])->call('review')
            ->assertViewHas('profilePlan', null)->assertDontSee('Create test attempt')
            ->set('workflowProfile', $target['profile'])->assertViewHas('profilePlan', config('profiles.defaults'))
            ->assertSee('Automatically print report: No')->assertSee('Test duration: 1800 seconds')
            ->set('workflowProfile', $version)->assertViewHas('profilePlan', $plan)
            ->assertSee($artifact)->assertSee('stratum+tcp://pool.example.invalid:3333')->assertSee('{{site}}.{{miner}}')
            ->assertSee('No firmware setting changes configured')->assertSee('Test duration: 3600 seconds')
            ->assertSee('Automatically print report: Yes')->assertSee('Final state: leave-running')
            ->set('workflowSlot', $target['slot'])->call('startAttempt')->assertHasNoErrors();
        $this->assertSame($version, DB::table('workflow_runs')->where('id', $component->get('workflowId'))->value('profile_version_id'));
    }

    public function test_another_candidate_review_requires_fresh_workflow_selections(): void
    {
        $target = $this->workflowTarget();
        $next = $this->observation($target['actor'], ['mac_address' => '020000000002', 'serial_number' => 'synthetic-other', 'controller_id' => 'synthetic-other-controller']);
        Livewire::actingAs($target['actor'])->test(Inventory::class)
            ->set('candidate', $target['candidate'])->call('review')
            ->set('workflowSlot', $target['slot'])->set('workflowProfile', $target['profile'])
            ->set('candidate', $next)->call('review')->assertHasNoErrors()
            ->assertSet('workflowSlot', '')->assertSet('workflowProfile', '')
            ->call('startAttempt')->assertHasErrors(['workflowSlot' => 'required', 'workflowProfile' => 'required']);
        $this->assertSame(0, DB::table('workflow_runs')->count());
    }

    public function test_one_matching_identifier_is_a_probable_match_and_still_blocks_start(): void
    {
        $target = $this->workflowTarget();
        $decision = app(MinerIdentity::class)->match($target['actor'], $this->observation($target['actor'], ['serial_number' => null, 'controller_id' => null], '192.0.2.2'));
        $summary = app(DuplicateDetection::class)->inspect($decision['id']);
        $this->assertSame('probable_match', $summary['kind']);
        $this->assertTrue($summary['blocked']);
    }

    public function test_a_placeholder_mac_can_be_recorded_but_cannot_start_an_exact_target_workflow(): void
    {
        $actor = $this->operator();
        $decision = app(MinerIdentity::class)->match($actor, $this->observation($actor, ['mac_address' => 'synthetic-mac-placeholder']));
        $summary = app(DuplicateDetection::class)->inspect($decision['id']);
        $this->assertSame('new_equipment', $summary['kind']);
        $this->assertTrue($summary['blocked']);
    }

    public function test_live_standalone_lease_blocks_intake_until_released(): void
    {
        $target = $this->workflowTarget();
        $leases = app(WorkflowLeases::class);
        $claim = $leases->acquire($target['actor'], $target['miner'], $target['slot'], '02:00:00:00:00:01', (string) Str::ulid(), 60);
        $summary = app(DuplicateDetection::class)->inspect($target['decision']['id']);
        $this->assertSame('duplicate_active', $summary['kind']);
        $this->assertTrue($summary['blocked']);
        $this->assertSame(0, $summary['previous_count']);
        $leases->release($claim['id'], $claim['mac_fence'], $claim['slot_fence']);
        $this->assertFalse(app(DuplicateDetection::class)->inspect($target['decision']['id'])['blocked']);
    }

    public function test_acknowledged_start_rotates_the_request_key(): void
    {
        $target = $this->workflowTarget();
        $component = Livewire::actingAs($target['actor'])->test(Inventory::class)
            ->set('candidate', $target['candidate'])->call('review')
            ->set('workflowSlot', $target['slot'])->set('workflowProfile', $target['profile']);
        $key = $component->get('workflowKey');
        $component->call('startAttempt')->assertHasNoErrors();
        $this->assertNotSame($key, $component->get('workflowKey'));
    }

    public function test_transferred_mac_keeps_its_live_ownership_warning(): void
    {
        $source = $this->workflowTarget();
        app(WorkflowLeases::class)->acquire($source['actor'], $source['miner'], $source['slot'], '02:00:00:00:00:01', (string) Str::ulid(), 60);
        $identity = app(MinerIdentity::class);
        $target = $identity->match($source['actor'], $this->observation($source['actor'], ['mac_address' => '020000000002', 'serial_number' => 'target-serial', 'controller_id' => 'target-controller']))['miner_id'];
        $decision = $identity->match($source['actor'], $this->observation($source['actor'], ['model' => 'S19']));
        $resolved = $identity->resolve($source['actor'], $decision['id'], $target, 'Synthetic controller transfer.', 'transfer');
        $this->assertTrue(app(DuplicateDetection::class)->inspect($resolved['id'])['blocked']);
    }

    public function test_reassigned_slot_keeps_an_unfinished_workflow_warning_without_copying_history(): void
    {
        $source = $this->workflowTarget();
        app(DuplicateDetection::class)->start($source['actor'], $source['decision']['id'], $source['slot'], $source['profile'], (string) Str::uuid());
        $decision = app(MinerIdentity::class)->match($source['actor'], $this->observation($source['actor'], ['mac_address' => '020000000002', 'serial_number' => 'target-serial', 'controller_id' => 'target-controller']));
        DB::table('bench_slots')->where('id', $source['slot'])->update(['active_miner_id' => $decision['miner_id']]);
        Carbon::setTestNow(now()->addSeconds(61));
        try {
            $summary = app(DuplicateDetection::class)->inspect($decision['id']);
            $this->assertTrue($summary['blocked']);
            $this->assertSame(0, $summary['previous_count']);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_history_links_open_a_retained_run_outside_the_latest_fifty(): void
    {
        $target = $this->workflowTarget();
        $id = $this->completedWorkflow($target);
        $row = (array) DB::table('workflow_runs')->where('id', $id)->first();
        for ($index = 0; $index < 51; $index++) {
            DB::table('workflow_runs')->insert(array_replace($row, ['id' => (string) Str::ulid(), 'idempotency_key' => (string) Str::uuid(), 'created_at' => now()->addSeconds($index + 1)]));
        }
        Livewire::actingAs($target['actor'])->withQueryParams(['run' => $id])->test(WorkflowIndex::class)
            ->assertSet('runId', $id)->assertSee('operator_abort');
    }

    public function test_unresolved_candidates_do_not_share_a_singular_latest_result(): void
    {
        $target = $this->workflowTarget();
        $this->completedWorkflow($target);
        $identity = app(MinerIdentity::class);
        $other = $identity->match($target['actor'], $this->observation($target['actor'], ['mac_address' => '020000000002', 'serial_number' => 'other-serial', 'controller_id' => 'other-controller']));
        $second = array_replace($target, ['miner' => $other['miner_id'], 'slot' => (string) Str::ulid()]);
        DB::table('bench_slots')->insert(['id' => $second['slot'], 'site_id' => $target['site'], 'name' => 'Other synthetic slot', 'active_miner_id' => $second['miner']]);
        $this->completedWorkflow($second);
        $conflict = $identity->match($target['actor'], $this->observation($target['actor'], ['serial_number' => 'other-serial', 'controller_id' => 'other-controller']));
        $summary = app(DuplicateDetection::class)->inspect($conflict['id']);
        $this->assertSame('conflicting_identity', $summary['kind']);
        $this->assertSame(2, $summary['result_count']);
        $this->assertNull($summary['latest']);
    }

    public function test_a_new_current_observation_requires_review_before_a_new_start(): void
    {
        $target = $this->workflowTarget();
        $current = app(MinerIdentity::class)->match($target['actor'], $this->observation($target['actor'], [], '192.0.2.2'));
        $service = app(DuplicateDetection::class);
        $this->assertTrue($service->inspect($target['decision']['id'])['blocked']);
        $this->assertFalse($service->inspect($current['id'])['blocked']);
        $this->expectException(WorkflowFailure::class);
        $service->start($target['actor'], $target['decision']['id'], $target['slot'], $target['profile'], (string) Str::uuid());
    }

    public function test_intake_hides_legacy_profiles_and_explains_supported_policy_requirement(): void
    {
        $target = $this->workflowTarget();
        $data = config('profiles.defaults');
        $data['test_policy'] = ['duration_seconds' => 1800];
        $legacy = app(Profiles::class)->create($target['actor'], 'Synthetic legacy intake profile', $data);
        Livewire::actingAs($target['actor'])->test(Inventory::class)->set('candidate', $target['candidate'])->call('review')->assertViewHas('profiles', fn ($profiles) => ! $profiles->contains(fn ($profile) => $profile->name === 'Synthetic legacy intake profile'));
        $version = DB::table('profile_versions')->where('profile_id', $legacy)->value('id');
        Livewire::actingAs($target['actor'])->test(Inventory::class)->set('candidate', $target['candidate'])->call('review')->set('workflowSlot', $target['slot'])->set('workflowProfile', $version)->call('startAttempt')->assertHasErrors('workflowProfile')->assertSee('Publish a profile with a supported timing policy');
    }
}
