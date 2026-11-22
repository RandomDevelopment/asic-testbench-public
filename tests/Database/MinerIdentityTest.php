<?php

namespace Tests\Database;

use App\Application\Discovery;
use App\Application\MinerIdentity;
use App\Domain\IdentityMatcher;
use App\Livewire\Inventory;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\Process\Process;
use Symfony\Component\Uid\Ulid;
use Tests\TestCase;

class MinerIdentityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate:fresh', ['--force' => true]);
        Queue::fake();
    }

    public function test_matching_repeated_observations_keeps_one_miner_and_separate_evidence(): void
    {
        $actor = User::create(['name' => 'Synthetic', 'email' => 'identity@example.invalid', 'password' => 'synthetic-password-42']);
        $discovery = app(Discovery::class);
        $run = $discovery->start($actor, '192.0.2.0/30', 30000);
        for ($index = 0; $index < 4; $index++) {
            $discovery->advance($run);
        }
        $service = app(MinerIdentity::class);
        $candidates = DB::table('discovery_candidates')->orderBy('address')->get();
        $a = $service->match($actor, $candidates[0]->id);
        $b = $service->match($actor, $candidates[1]->id);
        $this->assertSame('new', $a['outcome']);
        $this->assertSame('matched', $b['outcome']);
        $this->assertSame($a['miner_id'], $b['miner_id']);
        $this->assertSame($b, $service->match($actor, $candidates[1]->id));
        $this->assertSame(1, DB::table('miners')->count());
        $this->assertSame(IdentityMatcher::VERSION, DB::table('miners')->value('source'));
        $this->assertSame(1, DB::table('chassis')->count());
        $this->assertSame(1, DB::table('controllers')->count());
        $this->assertSame(2, DB::table('identity_decisions')->count());
    }

    public function test_controller_swap_requires_review_and_preserves_chassis_and_original_decision(): void
    {
        $actor = $this->actor();
        $service = app(MinerIdentity::class);
        $a = $service->match($actor, $this->candidate($actor));
        $before = DB::table('miner_identity_links')->first();
        $candidate = $this->candidate($actor, ['controller_id' => 'replacement-controller']);
        $conflict = $service->match($actor, $candidate);
        $this->assertSame('conflicting', $conflict['outcome']);
        $this->assertNull($conflict['miner_id']);
        $resolved = $service->resolve($actor, $conflict['id'], $a['miner_id'], 'Operator confirmed the same physical chassis after controller repair.', 'replacement');
        $after = DB::table('miner_identity_links')->orderByDesc('id')->first();
        $this->assertSame($before->chassis_id, $after->chassis_id);
        $this->assertNotSame($before->controller_id, $after->controller_id);
        $this->assertSame($conflict['id'], $resolved['supersedes_id']);
        $this->assertSame('conflicting', DB::table('identity_decisions')->where('id', $conflict['id'])->value('outcome'));
        $this->expectException(ValidationException::class);
        $service->resolve($actor, $conflict['id'], null, 'A stale second resolution.', 'separate');
    }

    public function test_reused_ip_and_split_identifiers_do_not_merge_distinct_miners(): void
    {
        $actor = $this->actor();
        $service = app(MinerIdentity::class);
        $a = $service->match($actor, $this->candidate($actor));
        $b = $service->match($actor, $this->candidate($actor, ['mac_address' => '020000000002', 'serial_number' => 'other-serial', 'controller_id' => 'other-controller']));
        $this->assertNotSame($a['miner_id'], $b['miner_id']);
        $decision = $service->match($actor, $this->candidate($actor, ['serial_number' => 'other-serial']));
        $this->assertSame('conflicting', $decision['outcome']);
        $this->assertSame(2, count(json_decode($decision['candidates'], true)));
        $this->assertSame(2, DB::table('miners')->count());
    }

    public function test_unknown_facts_need_attributed_resolution_and_browser_rejects_changed_selection(): void
    {
        $actor = $this->actor();
        $candidate = $this->candidate($actor, ['model' => null, 'mac_address' => null, 'serial_number' => null, 'controller_id' => null]);
        $component = Livewire::actingAs($actor)->test(Inventory::class)->set('candidate', $candidate)->call('review')->assertSee('Identity ambiguous');
        $decision = DB::table('identity_decisions')->first();
        $this->assertSame(0, DB::table('miners')->count());
        $component->call('resolve')->assertHasErrors('reason');
        $component->set('candidate', 'changed-selection')->set('reason', 'Synthetic physical inspection.')->call('resolve')->assertHasErrors('candidate');
        $component->set('candidate', $candidate)->set('resolutionType', 'separate')->call('resolve')->assertHasNoErrors()->assertSee('Identity new');
        $resolved = DB::table('identity_decisions')->orderByDesc('id')->first();
        $this->assertSame($actor->getKey(), $resolved->actor_id);
        $this->assertSame($decision->id, $resolved->supersedes_id);
        $this->assertNull(DB::table('miners')->value('model'));
    }

    public function test_missing_values_do_not_erase_last_known_identity_and_evidence_cannot_be_rewritten(): void
    {
        $actor = $this->actor();
        $service = app(MinerIdentity::class);
        $service->match($actor, $this->candidate($actor));
        $service->match($actor, $this->candidate($actor, ['model' => null]));
        $link = DB::table('miner_identity_links')->orderByDesc('id')->first();
        $this->assertSame('S21', json_decode($link->facts, true)['model']);
        $saved = [];
        foreach (['users', 'discovery_runs', 'discovery_candidates', 'miners', 'chassis', 'controllers', 'identity_decisions', 'miner_identity_links', 'miner_observations'] as $table) {
            $saved[$table] = DB::table($table)->get()->map(fn ($row) => (array) $row)->all();
        }
        Artisan::call('migrate:fresh', ['--force' => true, '--realpath' => true, '--path' => array_filter(glob(database_path('migrations/*.php')), fn ($path) => basename($path) <= '2026_10_11_020001_version_history_interpretations.php')]);
        foreach ($saved as $table => $rows) {
            if ($rows !== []) {
                $columns = array_flip(Schema::getColumnListing($table));
                DB::table($table)->insert(array_map(fn ($row) => array_intersect_key($row, $columns), $rows));
            }
        }
        $migration = require database_path('migrations/2026_10_11_010000_create_miner_identity.php');
        $migration->up();
        foreach (['identity_decisions', 'miner_identity_links'] as $table) {
            try {
                DB::table($table)->delete();
                $this->fail('Identity evidence was deleted.');
            } catch (QueryException $exception) {
                $this->assertSame('45000', $exception->errorInfo[0]);
            }
        }
        $this->assertSame(0, Artisan::call('migrate:rollback', ['--force' => true]));
        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]));
        $this->assertSame(0, DB::table('identity_decisions')->count());
    }

    public function test_only_persisted_operators_can_match_identity(): void
    {
        $this->expectException(AuthorizationException::class);
        app(MinerIdentity::class)->match(new User, 'untrusted');
    }

    public function test_concurrent_reviewers_commit_one_identity_and_one_decision(): void
    {
        $actor = $this->actor();
        $candidate = $this->candidate($actor);
        $processes = [new Process([PHP_BINARY, base_path('tests/Fixtures/match-identity.php'), (string) $actor->getKey(), $candidate]), new Process([PHP_BINARY, base_path('tests/Fixtures/match-identity.php'), (string) $actor->getKey(), $candidate])];
        foreach ($processes as $process) {
            $process->start();
        }
        foreach ($processes as $process) {
            $this->assertSame(0, $process->wait(), $process->getErrorOutput());
        }
        $this->assertSame($processes[0]->getOutput(), $processes[1]->getOutput());
        $this->assertSame(1, DB::table('identity_decisions')->count());
        $this->assertSame(1, DB::table('miners')->count());
    }

    public function test_later_approval_is_current_even_when_its_ulid_timestamp_is_older(): void
    {
        $actor = $this->actor();
        $service = app(MinerIdentity::class);
        $first = $service->match($actor, $this->candidate($actor));
        $candidate = $this->candidate($actor, ['model' => 'Corrected-model']);
        $conflict = $service->match($actor, $candidate);
        Str::createUlidsUsing(fn () => new Ulid('01ARZ3NDEKTSV4RRFFQ69G5FAV'));
        try {
            $service->resolve($actor, $conflict['id'], $first['miner_id'], 'Later physical approval with a backdated identifier timestamp.', 'correction');
        } finally {
            Str::createUlidsUsing(null);
        }
        $this->assertSame('matched', $service->match($actor, $candidate)['outcome']);
        $current = $service->currentLinks()->first();
        $this->assertSame('Corrected-model', json_decode($current->facts, true)['model']);
    }

    public function test_retired_identifiers_require_review_instead_of_creating_a_duplicate(): void
    {
        $actor = $this->actor();
        $service = app(MinerIdentity::class);
        $miner = $service->match($actor, $this->candidate($actor))['miner_id'];
        $replacement = ['serial_number' => 'replacement-serial', 'controller_id' => 'replacement-controller'];
        $decision = $service->match($actor, $this->candidate($actor, $replacement));
        $service->resolve($actor, $decision['id'], $miner, 'Same physical chassis after its controller was replaced.', 'replacement');
        $decision = $service->match($actor, $this->candidate($actor, array_replace($replacement, ['mac_address' => '020000000002'])));
        $service->resolve($actor, $decision['id'], $miner, 'Replacement network identifier on the same chassis.', 'correction');
        $returning = $service->match($actor, $this->candidate($actor));
        $this->assertSame('ambiguous', $returning['outcome']);
        $this->assertSame([$miner], json_decode($returning['candidates'], true));
        $this->assertSame(1, DB::table('miners')->count());
        $this->assertSame(1, DB::table('chassis')->count());
        $separate = $service->resolve($actor, $returning['id'], null, 'Physical inspection proves a separate unit with reused identifiers.', 'separate');
        $again = $service->match($actor, $this->candidate($actor));
        $this->assertSame('conflicting', $again['outcome']);
        $this->assertEqualsCanonicalizing([$miner, $separate['miner_id']], json_decode($again['candidates'], true));
    }

    public function test_reviewing_another_candidate_clears_resolution_evidence(): void
    {
        $actor = $this->actor();
        $miner = app(MinerIdentity::class)->match($actor, $this->candidate($actor))['miner_id'];
        $unknown = ['model' => null, 'mac_address' => null, 'serial_number' => null, 'controller_id' => null];
        $a = $this->candidate($actor, $unknown);
        $b = $this->candidate($actor, $unknown);
        $component = Livewire::actingAs($actor)->test(Inventory::class)->set('candidate', $a)->call('review')
            ->set('miner', $miner)->set('resolutionType', 'correction')->set('reason', 'Physical evidence for candidate A only.');
        $component->set('candidate', $b)->call('review')->assertSet('miner', '')->assertSet('reason', '')->assertSet('resolutionType', '')
            ->call('resolve')->assertHasErrors('reason');
        $this->assertNull(DB::table('identity_decisions')->where('candidate_id', $b)->value('miner_id'));
    }

    public function test_accepted_model_corrections_update_the_inventory_summary(): void
    {
        $actor = $this->actor();
        $service = app(MinerIdentity::class);
        $miner = $service->match($actor, $this->candidate($actor))['miner_id'];
        $decision = $service->match($actor, $this->candidate($actor, ['model' => 'Corrected-model']));
        $service->resolve($actor, $decision['id'], $miner, 'The operator verified the corrected chassis model.', 'correction');
        $this->assertSame('Corrected-model', DB::table('miners')->where('id', $miner)->value('model'));
        $service->match($actor, $this->candidate($actor, ['model' => null]));
        $this->assertSame('Corrected-model', DB::table('miners')->where('id', $miner)->value('model'));
        Livewire::actingAs($actor)->test(Inventory::class)->assertSee('Corrected-model');
    }

    public function test_reinstalled_controller_reuses_its_original_canonical_identity(): void
    {
        $actor = $this->actor();
        $service = app(MinerIdentity::class);
        $miner = $service->match($actor, $this->candidate($actor))['miner_id'];
        $original = $service->currentLinks()->first()->controller_id;
        $replacement = $service->match($actor, $this->candidate($actor, ['mac_address' => null, 'serial_number' => 'replacement-serial', 'controller_id' => null]));
        $service->resolve($actor, $replacement['id'], $miner, 'Physically confirmed replacement controller B.', 'replacement');
        $returning = $service->match($actor, $this->candidate($actor));
        $service->resolve($actor, $returning['id'], $miner, 'Physically confirmed original controller reinstalled.', 'transfer');
        $this->assertSame($original, $service->currentLinks()->first()->controller_id);
        $this->assertSame(2, DB::table('controllers')->count());
        $this->assertSame(3, DB::table('miner_identity_links')->count());
    }

    public function test_resolution_picker_includes_older_matching_miners(): void
    {
        $actor = $this->actor();
        $service = app(MinerIdentity::class);
        $miner = $service->match($actor, $this->candidate($actor))['miner_id'];
        for ($index = 0; $index < 50; $index++) {
            DB::table('miners')->insert(['id' => (string) Str::ulid(), 'model' => 'Synthetic newer miner', 'source' => 'test', 'created_at' => now(), 'updated_at' => now()]);
        }
        $candidate = $this->candidate($actor, ['controller_id' => 'replacement-controller']);
        Livewire::actingAs($actor)->test(Inventory::class)->set('candidate', $candidate)->call('review')
            ->assertViewHas('miners', fn ($miners) => $miners->contains('id', $miner))
            ->set('miner', $miner)->set('resolutionType', 'replacement')->set('reason', 'Operator verified the older chassis with a replaced controller.')
            ->call('resolve')->assertHasNoErrors()->assertSee('Identity matched');
        $this->assertSame($miner, DB::table('identity_decisions')->where('candidate_id', $candidate)->orderByDesc('sequence')->value('miner_id'));
    }

    public function test_learning_a_controller_identifier_preserves_its_existing_canonical_identity(): void
    {
        $actor = $this->actor();
        $service = app(MinerIdentity::class);
        $miner = $service->match($actor, $this->candidate($actor, ['controller_id' => null]))['miner_id'];
        $before = $service->currentLinks()->first();
        $learned = $service->match($actor, $this->candidate($actor));
        $this->assertSame('matched', $learned['outcome']);
        $this->assertSame($before->controller_id, $service->currentLinks()->first()->controller_id);
        $this->assertSame(1, DB::table('controllers')->count());
        $this->assertNull(json_decode($before->facts, true)['controller_id']);
        $this->assertSame('synthetic-controller', json_decode($service->currentLinks()->first()->facts, true)['controller_id']);
        $replacement = $service->match($actor, $this->candidate($actor, ['controller_id' => 'different-controller']));
        $this->assertSame('conflicting', $replacement['outcome']);
        $service->resolve($actor, $replacement['id'], $miner, 'Operator confirmed an actual replacement controller.', 'replacement');
        $this->assertNotSame($before->controller_id, $service->currentLinks()->first()->controller_id);
        $this->assertSame(2, DB::table('controllers')->count());
    }

    public function test_controller_correction_keeps_the_canonical_controller(): void
    {
        $actor = $this->actor();
        $service = app(MinerIdentity::class);
        $miner = $service->match($actor, $this->candidate($actor))['miner_id'];
        $before = $service->currentLinks()->first();
        $candidate = $this->candidate($actor, ['controller_id' => 'corrected-controller']);
        $component = Livewire::actingAs($actor)->test(Inventory::class)->set('candidate', $candidate)->call('review')
            ->set('miner', $miner)->set('reason', 'The old controller identifier was recorded incorrectly.')
            ->call('resolve')->assertHasErrors('resolutionType')->set('resolutionType', 'correction')->call('resolve')->assertHasNoErrors();
        $this->assertSame($before->controller_id, $service->currentLinks()->first()->controller_id);
        $this->assertSame('correction', DB::table('identity_decisions')->where('id', $component->get('decisionId'))->value('resolution_type'));
        $this->assertSame(1, DB::table('controllers')->count());
    }

    public function test_serial_only_controller_replacement_creates_a_new_controller(): void
    {
        $actor = $this->actor();
        $service = app(MinerIdentity::class);
        $miner = $service->match($actor, $this->candidate($actor))['miner_id'];
        $before = $service->currentLinks()->first();
        $decision = $service->match($actor, $this->candidate($actor, ['serial_number' => 'replacement-serial']));
        $service->resolve($actor, $decision['id'], $miner, 'Physical controller replacement confirmed.', 'replacement');
        $this->assertNotSame($before->controller_id, $service->currentLinks()->first()->controller_id);
        $this->assertSame($before->chassis_id, $service->currentLinks()->first()->chassis_id);
    }

    public function test_transferred_controller_reuses_its_identity_across_miners(): void
    {
        $actor = $this->actor();
        $service = app(MinerIdentity::class);
        $a = $service->match($actor, $this->candidate($actor))['miner_id'];
        $controller = $service->currentLinks()->first()->controller_id;
        $b = $service->match($actor, $this->candidate($actor, ['mac_address' => '020000000002', 'serial_number' => 'other-serial', 'controller_id' => 'other-controller']))['miner_id'];
        $decision = $service->match($actor, $this->candidate($actor, ['mac_address' => null, 'serial_number' => null]));
        $service->resolve($actor, $decision['id'], $b, 'Controller transferred from the first chassis.', 'transfer');
        $this->assertSame($controller, $service->currentLinks()->firstWhere('miner_id', $b)->controller_id);
        $this->assertSame(2, DB::table('controllers')->count());
        $this->assertSame(2, DB::table('miners')->count());
        $this->assertNotSame(DB::table('miner_identity_links')->where('miner_id', $a)->orderByDesc('sequence')->value('chassis_id'), $service->currentLinks()->firstWhere('miner_id', $b)->chassis_id);
    }

    public function test_first_identity_link_preserves_a_legacy_model_when_the_observation_is_unknown(): void
    {
        $actor = $this->actor();
        $service = app(MinerIdentity::class);
        $miner = (string) Str::ulid();
        DB::table('miners')->insert(['id' => $miner, 'model' => 'Retained legacy model', 'source' => 'legacy', 'created_at' => now(), 'updated_at' => now()]);
        $decision = $service->match($actor, $this->candidate($actor, ['model' => null, 'mac_address' => null, 'serial_number' => null, 'controller_id' => null]));
        $service->resolve($actor, $decision['id'], $miner, 'Physically attributed to the retained miner.', 'correction');
        $this->assertSame('Retained legacy model', DB::table('miners')->where('id', $miner)->value('model'));
        $this->assertSame('Retained legacy model', json_decode($service->currentLinks()->first()->facts, true)['model']);
    }

    public function test_ambiguous_controller_transfers_do_not_choose_an_arbitrary_retained_component(): void
    {
        $actor = $this->actor();
        $service = app(MinerIdentity::class);
        $service->match($actor, $this->candidate($actor));
        $reused = $service->match($actor, $this->candidate($actor, ['mac_address' => null, 'serial_number' => null]));
        $service->resolve($actor, $reused['id'], null, 'Separate physical controller with a reused identifier.', 'separate');
        $miner = $service->match($actor, $this->candidate($actor, ['mac_address' => '020000000002', 'serial_number' => 'other-serial', 'controller_id' => 'other-controller']))['miner_id'];
        $decision = $service->match($actor, $this->candidate($actor, ['mac_address' => '020000000002', 'serial_number' => 'other-serial']));
        $before = DB::table('identity_decisions')->count();
        try {
            $service->resolve($actor, $decision['id'], $miner, 'Transfer with ambiguous retained component evidence.', 'transfer');
            $this->fail('An arbitrary controller was selected.');
        } catch (ValidationException $failure) {
            $this->assertArrayHasKey('resolutionType', $failure->errors());
        }
        $this->assertSame($before, DB::table('identity_decisions')->count());
        $this->assertSame(3, DB::table('controllers')->count());
    }

    public function test_split_retained_controller_signals_cannot_commit_a_transfer(): void
    {
        $actor = $this->actor();
        $service = app(MinerIdentity::class);
        $a = $service->match($actor, $this->candidate($actor))['miner_id'];
        $b = $service->match($actor, $this->candidate($actor, ['mac_address' => '020000000002', 'serial_number' => 'other-serial', 'controller_id' => 'other-controller']))['miner_id'];
        $target = $service->match($actor, $this->candidate($actor, ['mac_address' => '020000000004', 'serial_number' => 'target-serial', 'controller_id' => 'target-controller']))['miner_id'];
        $before = $service->currentLinks()->firstWhere('miner_id', $target);
        foreach ([
            ['mac_address' => '020000000001', 'serial_number' => null, 'controller_id' => 'other-controller'],
            ['mac_address' => null, 'serial_number' => 'synthetic-serial', 'controller_id' => 'other-controller'],
            ['mac_address' => '020000000001', 'serial_number' => 'other-serial', 'controller_id' => null],
        ] as $facts) {
            $decision = $service->match($actor, $this->candidate($actor, $facts));
            $this->assertSame('conflicting', $decision['outcome']);
            $this->assertEqualsCanonicalizing([$a, $b], json_decode($decision['candidates'], true));
            $count = DB::table('identity_decisions')->count();
            try {
                $service->resolve($actor, $decision['id'], $target, 'Synthetic replacement with inconsistent retained signals.', 'transfer');
                $this->fail('Conflicting component signals were accepted.');
            } catch (ValidationException $failure) {
                $this->assertArrayHasKey('resolutionType', $failure->errors());
            }
            $this->assertSame($count, DB::table('identity_decisions')->count());
            $this->assertSame(3, DB::table('controllers')->count());
            $this->assertSame(3, DB::table('miner_identity_links')->count());
            $this->assertEquals($before, $service->currentLinks()->firstWhere('miner_id', $target));
        }
    }

    public function test_transfers_can_reuse_a_controller_from_a_single_retained_mac_or_serial(): void
    {
        $actor = $this->actor();
        $service = app(MinerIdentity::class);
        $service->match($actor, $this->candidate($actor));
        $controller = $service->currentLinks()->first()->controller_id;
        foreach ([['mac_address' => '020000000001', 'serial_number' => null], ['mac_address' => null, 'serial_number' => 'synthetic-serial']] as $index => $facts) {
            $target = $service->match($actor, $this->candidate($actor, ['mac_address' => '02000000000'.($index + 2), 'serial_number' => 'target-serial-'.$index, 'controller_id' => 'target-controller-'.$index]))['miner_id'];
            $decision = $service->match($actor, $this->candidate($actor, array_replace($facts, ['controller_id' => null])));
            $service->resolve($actor, $decision['id'], $target, 'Physical transfer confirmed using partial retained component evidence.', 'transfer');
            $this->assertSame($controller, $service->currentLinks()->firstWhere('miner_id', $target)->controller_id);
            $this->assertSame($index + 2, DB::table('controllers')->count());
        }
    }

    public function test_replacements_distinguish_unknown_identifiers_from_literal_null_and_zero(): void
    {
        $actor = $this->actor();
        $service = app(MinerIdentity::class);
        $service->match($actor, $this->candidate($actor, ['serial_number' => null]));
        $target = $service->match($actor, $this->candidate($actor, ['mac_address' => '020000000002', 'serial_number' => 'target-serial', 'controller_id' => 'target-controller']))['miner_id'];
        $unknown = ['mac_address' => null, 'serial_number' => null, 'controller_id' => null];
        $decision = $service->match($actor, $this->candidate($actor, array_replace($unknown, ['serial_number' => 'null'])));
        $service->resolve($actor, $decision['id'], $target, 'Replacement has a literal synthetic null serial.', 'replacement');
        $this->assertSame(3, DB::table('controllers')->count());
        $zero = $service->match($actor, $this->candidate($actor, ['mac_address' => '020000000004', 'serial_number' => '0', 'controller_id' => 'zero-controller']))['miner_id'];
        $controller = $service->currentLinks()->firstWhere('miner_id', $zero)->controller_id;
        $decision = $service->match($actor, $this->candidate($actor, array_replace($unknown, ['serial_number' => '0'])));
        $service->resolve($actor, $decision['id'], $target, 'Transferred controller has a literal synthetic zero serial.', 'transfer');
        $this->assertSame($controller, $service->currentLinks()->firstWhere('miner_id', $target)->controller_id);
        $this->assertSame(4, DB::table('controllers')->count());
        $decision = $service->match($actor, $this->candidate($actor, $unknown));
        $service->resolve($actor, $decision['id'], $target, 'Physical replacement confirmed without reported identifiers.', 'replacement');
        $this->assertNotSame($controller, $service->currentLinks()->firstWhere('miner_id', $target)->controller_id);
        $this->assertSame(5, DB::table('controllers')->count());
    }

    public function test_legacy_models_do_not_prevent_independent_intake(): void
    {
        $actor = $this->actor();
        $legacy = (string) Str::ulid();
        DB::table('miners')->insert(['id' => $legacy, 'model' => 'Retained legacy model', 'source' => 'legacy', 'created_at' => now(), 'updated_at' => now()]);
        $identity = app(MinerIdentity::class);
        $unknown = $identity->match($actor, $this->candidate($actor, ['model' => null, 'mac_address' => null, 'serial_number' => null, 'controller_id' => null]));
        $identity->resolve($actor, $unknown['id'], $legacy, 'Physically confirmed the retained legacy chassis.', 'correction');
        $next = $identity->match($actor, $this->candidate($actor));
        $this->assertSame('new', $next['outcome']);
        $this->assertNotSame($legacy, $next['miner_id']);
        $this->assertSame('Retained legacy model', DB::table('miners')->where('id', $legacy)->value('model'));
        $this->assertSame('Retained legacy model', json_decode($identity->currentLinks()->firstWhere('miner_id', $legacy)->facts, true)['model']);
    }

    public function test_unresolved_identity_remains_selectable_after_fifty_newer_accepted_candidates(): void
    {
        $actor = $this->actor();
        $identity = app(MinerIdentity::class);
        $miner = $identity->match($actor, $this->candidate($actor))['miner_id'];
        $old = $this->candidate($actor, ['controller_id' => 'corrected-controller']);
        $conflict = $identity->match($actor, $old);
        for ($index = 0; $index < 50; $index++) {
            $identity->match($actor, $this->candidate($actor));
        }
        Livewire::actingAs($actor)->test(Inventory::class)->assertSeeHtml('value="'.$old.'"')
            ->set('candidate', $old)->call('review')->set('miner', $miner)->set('resolutionType', 'correction')
            ->set('reason', 'Physically confirmed the reported controller correction.')->call('resolve')->assertHasNoErrors();
        $this->assertTrue(DB::table('identity_decisions')->where('supersedes_id', $conflict['id'])->exists());
        Livewire::actingAs($actor)->test(Inventory::class)->assertDontSeeHtml('value="'.$old.'"')
            ->assertViewHas('candidates', fn ($candidates) => $candidates->count() === 50 && $candidates->pluck('id')->unique()->count() === 50);
    }

    public function test_transfer_retires_the_source_relationship_without_losing_chassis_or_evidence(): void
    {
        $actor = $this->actor();
        $service = app(MinerIdentity::class);
        $source = $service->match($actor, $this->candidate($actor))['miner_id'];
        $original = $service->currentLinks()->firstWhere('miner_id', $source);
        $target = $service->match($actor, $this->candidate($actor, ['mac_address' => '020000000002', 'serial_number' => 'target-serial', 'controller_id' => 'target-controller']))['miner_id'];
        $transfer = $service->match($actor, $this->candidate($actor, ['model' => 'S19']));
        $service->resolve($actor, $transfer['id'], $target, 'Physically confirmed transfer to the target chassis.', 'transfer');
        $next = $service->match($actor, $this->candidate($actor, ['model' => 'S19']));
        $this->assertSame('matched', $next['outcome']);
        $this->assertSame($target, $next['miner_id']);
        $this->assertNull($service->currentLinks()->firstWhere('miner_id', $source));
        $this->assertEquals($original, DB::table('miner_identity_links')->where('id', $original->id)->first());
        $unknown = $service->match($actor, $this->candidate($actor, ['model' => null, 'mac_address' => null, 'serial_number' => null, 'controller_id' => null]));
        $service->resolve($actor, $unknown['id'], $source, 'Physically confirmed the original chassis with an unidentified controller.', 'correction');
        $restored = $service->currentLinks()->firstWhere('miner_id', $source);
        $this->assertSame($original->chassis_id, $restored->chassis_id);
        $this->assertNotSame($original->controller_id, $restored->controller_id);
        $facts = json_decode($restored->facts, true);
        $this->assertNull($facts['mac_address']);
        $this->assertNull($facts['serial_number']);
        $this->assertNull($facts['controller_id']);
        $this->assertSame($original->controller_id, $service->currentLinks()->firstWhere('miner_id', $target)->controller_id);
    }

    public function test_partial_transfer_keeps_older_identifiers_attributed_to_the_destination(): void
    {
        $actor = $this->actor();
        $service = app(MinerIdentity::class);
        $service->match($actor, $this->candidate($actor));
        $target = $service->match($actor, $this->candidate($actor, ['mac_address' => '020000000002', 'serial_number' => 'target-serial', 'controller_id' => 'target-controller']))['miner_id'];
        $transfer = $service->match($actor, $this->candidate($actor, ['model' => null, 'serial_number' => null, 'controller_id' => null]));
        $service->resolve($actor, $transfer['id'], $target, 'Confirmed transfer using the retained MAC identifier.', 'transfer');
        $later = $service->match($actor, $this->candidate($actor, ['model' => null, 'mac_address' => null]));
        $this->assertSame('ambiguous', $later['outcome']);
        $this->assertSame([$target], json_decode($later['candidates'], true));
        $this->assertSame(2, DB::table('miners')->count());
        $service->resolve($actor, $later['id'], $target, 'Confirmed the remaining identifiers on the transferred controller.', 'correction');
        $complete = $service->match($actor, $this->candidate($actor));
        $this->assertSame('matched', $complete['outcome']);
        $this->assertSame($target, $complete['miner_id']);
    }

    public function test_new_replacement_does_not_reclaim_a_transferred_controller_from_one_retained_signal(): void
    {
        $actor = $this->actor();
        $service = app(MinerIdentity::class);
        $source = $service->match($actor, $this->candidate($actor))['miner_id'];
        $original = $service->currentLinks()->firstWhere('miner_id', $source);
        $target = $service->match($actor, $this->candidate($actor, ['mac_address' => '020000000002', 'serial_number' => 'target-serial', 'controller_id' => 'target-controller']))['miner_id'];
        $transfer = $service->match($actor, $this->candidate($actor, ['model' => 'S19']));
        $service->resolve($actor, $transfer['id'], $target, 'Confirmed transfer of the retained controller.', 'transfer');
        $new = $service->match($actor, $this->candidate($actor, ['mac_address' => '020000000003', 'controller_id' => 'fresh-controller']));
        $service->resolve($actor, $new['id'], $source, 'Confirmed new hardware retaining the chassis serial label.', 'replacement');
        $current = $service->currentLinks()->firstWhere('miner_id', $source);
        $this->assertNotSame($original->controller_id, $current->controller_id);
        $this->assertSame($original->chassis_id, $current->chassis_id);
        $this->assertSame($original->controller_id, $service->currentLinks()->firstWhere('miner_id', $target)->controller_id);
        $this->assertSame(3, DB::table('controllers')->count());
        $this->assertSame('replacement', DB::table('identity_decisions')->where('candidate_id', $new['candidate_id'])->orderByDesc('sequence')->value('resolution_type'));
    }

    public function test_transfer_without_a_retained_controller_rejects_atomically(): void
    {
        $actor = $this->actor();
        $service = app(MinerIdentity::class);
        $miner = $service->match($actor, $this->candidate($actor))['miner_id'];
        $decision = $service->match($actor, $this->candidate($actor, ['mac_address' => null, 'serial_number' => 'new-serial', 'controller_id' => null]));
        $before = $service->currentLinks()->first();
        $count = DB::table('identity_decisions')->count();
        try {
            $service->resolve($actor, $decision['id'], $miner, 'Operator selected an unidentified retained controller.', 'transfer');
            $this->fail('An unknown controller was transferred.');
        } catch (ValidationException $failure) {
            $this->assertArrayHasKey('resolutionType', $failure->errors());
        }
        $this->assertSame($count, DB::table('identity_decisions')->count());
        $this->assertSame(1, DB::table('controllers')->count());
        $this->assertEquals($before, $service->currentLinks()->first());
    }

    public function test_identity_changes_require_a_fresh_review_before_resolving_an_older_candidate(): void
    {
        $actor = $this->actor();
        $service = app(MinerIdentity::class);
        $miner = $service->match($actor, $this->candidate($actor))['miner_id'];
        $candidate = $this->candidate($actor, ['controller_id' => 'older-controller']);
        $component = Livewire::actingAs($actor)->test(Inventory::class)->set('candidate', $candidate)->call('review');
        $decision = DB::table('identity_decisions')->where('candidate_id', $candidate)->first();
        $this->assertSame((array) $decision, $service->match($actor, $candidate));
        $service->match($actor, $this->candidate($actor, ['controller_id' => 'another-unresolved-controller']));
        $this->assertSame((array) $decision, $service->match($actor, $candidate));
        $newer = $service->match($actor, $this->candidate($actor, ['controller_id' => 'newer-controller']));
        $service->resolve($actor, $newer['id'], $miner, 'Physical inspection confirms the newer controller.', 'replacement');
        $link = $service->currentLinks()->first();
        $counts = [DB::table('identity_decisions')->count(), DB::table('miner_identity_links')->count(), DB::table('controllers')->count(), DB::table('miners')->count()];
        foreach (['correction', 'replacement', 'transfer', 'separate'] as $type) {
            $component->set('miner', $type === 'separate' ? '' : $miner)->set('resolutionType', $type)->set('reason', 'Physical evidence from the older review.')
                ->call('resolve')->assertHasErrors('decision');
            $this->assertEquals($link, $service->currentLinks()->first());
            $this->assertSame($counts, [DB::table('identity_decisions')->count(), DB::table('miner_identity_links')->count(), DB::table('controllers')->count(), DB::table('miners')->count()]);
        }
        $component->call('review')->assertHasNoErrors()->assertSet('reason', '')->assertSet('miner', '')->assertSet('resolutionType', '');
        $fresh = DB::table('identity_decisions')->where('candidate_id', $candidate)->orderByDesc('sequence')->first();
        $this->assertNotSame($decision->id, $fresh->id);
        $this->assertSame($decision->id, $fresh->supersedes_id);
        $this->assertSame('conflicting', $fresh->outcome);
        $this->assertSame((array) $fresh, $service->match($actor, $candidate));
        $component->set('miner', $miner)->set('resolutionType', 'replacement')->set('reason', 'Renewed physical inspection confirms the controller now installed.')
            ->call('resolve')->assertHasNoErrors();
        $this->assertSame('older-controller', json_decode($service->currentLinks()->first()->facts, true)['controller_id']);
        $this->assertSame((array) $decision, (array) DB::table('identity_decisions')->where('id', $decision->id)->first());
    }

    public function test_old_controller_signals_require_review_before_enriching_its_replacement(): void
    {
        $actor = $this->actor();
        $identity = app(MinerIdentity::class);
        foreach (['mac_address', 'serial_number', 'controller_id'] as $index => $missing) {
            $original = ['mac_address' => '02000000000'.($index + 1), 'serial_number' => 'old-serial-'.$index, 'controller_id' => 'old-controller-'.$index];
            $miner = $identity->match($actor, $this->candidate($actor, $original))['miner_id'];
            $replacement = array_replace($original, [$missing => null, $missing === 'controller_id' ? 'serial_number' : 'controller_id' => 'new-identifier-'.$index]);
            $decision = $identity->match($actor, $this->candidate($actor, $replacement));
            $identity->resolve($actor, $decision['id'], $miner, 'Confirmed a new controller with one unreadable identifier.', 'replacement');
            $before = $identity->currentLinks()->firstWhere('miner_id', $miner);
            $incoming = array_replace($replacement, [$missing => $original[$missing]]);
            $decision = $identity->match($actor, $this->candidate($actor, $incoming));
            $this->assertSame('ambiguous', $decision['outcome']);
            $this->assertEquals($before, $identity->currentLinks()->firstWhere('miner_id', $miner));
            $this->assertNull(json_decode($before->facts, true)[$missing]);
            $identity->resolve($actor, $decision['id'], $miner, 'Physical inspection confirms the retained identifier on the new controller.', 'correction');
            $this->assertSame('matched', $identity->match($actor, $this->candidate($actor, $incoming))['outcome']);
        }
    }

    public function test_retained_controller_can_transfer_to_a_new_physical_chassis(): void
    {
        $actor = $this->actor();
        $identity = app(MinerIdentity::class);
        $source = $identity->match($actor, $this->candidate($actor))['miner_id'];
        $original = $identity->currentLinks()->first();
        $candidate = $this->candidate($actor, ['model' => 'S19']);
        Livewire::actingAs($actor)->test(Inventory::class)->set('candidate', $candidate)->call('review')
            ->set('miner', '')->set('resolutionType', 'transfer')->set('reason', 'Retained controller installed in a previously unrecorded physical chassis.')
            ->call('resolve')->assertHasNoErrors();
        $target = $identity->currentLinks()->first();
        $this->assertNotSame($source, $target->miner_id);
        $this->assertNotSame($original->chassis_id, $target->chassis_id);
        $this->assertSame($original->controller_id, $target->controller_id);
        $this->assertSame(2, DB::table('miners')->count());
        $this->assertSame(2, DB::table('chassis')->count());
        $this->assertSame(1, DB::table('controllers')->count());
        $this->assertSame('transfer', DB::table('identity_decisions')->orderByDesc('sequence')->value('resolution_type'));
        $this->assertSame(IdentityMatcher::VERSION, DB::table('miners')->where('id', $target->miner_id)->value('source'));
    }

    public function test_source_version_upgrade_preserves_the_original_matcher_version(): void
    {
        $actor = $this->actor();
        $miner = app(MinerIdentity::class)->match($actor, $this->candidate($actor))['miner_id'];
        DB::table('miners')->where('id', $miner)->update(['source' => 'identity-identity-1.3']);
        $legacy = (string) Str::ulid();
        DB::table('miners')->insert(['id' => $legacy, 'source' => 'legacy']);
        $migration = require database_path('migrations/2026_10_11_010001_correct_identity_source_versions.php');
        $migration->up();
        $migration->up();
        $migration->down();
        $this->assertSame('identity-1.3', DB::table('miners')->where('id', $miner)->value('source'));
        $this->assertSame('legacy', DB::table('miners')->where('id', $legacy)->value('source'));
    }

    private function actor(): User
    {
        return User::create(['name' => 'Synthetic', 'email' => 'identity-'.Str::uuid().'@example.invalid', 'password' => 'synthetic-password-42']);
    }

    /** @param array<string, string|null> $changes */
    private function candidate(User $actor, array $changes = []): string
    {
        $run = app(Discovery::class)->start($actor, '192.0.2.1', 30000);
        $facts = array_replace(['model' => 'S21', 'mac_address' => '020000000001', 'serial_number' => 'synthetic-serial', 'controller_id' => 'synthetic-controller'], $changes);
        $id = (string) Str::ulid();
        $document = json_encode($facts, JSON_THROW_ON_ERROR);
        DB::table('discovery_candidates')->insert(['id' => $id, 'run_id' => $run, 'address' => '192.0.2.1', 'correlation_id' => (string) Str::uuid(), 'observation' => $document, 'artifact' => json_encode(['source_class' => 'synthetic', 'parser_version' => 'identity-test-1.0', 'sha256' => hash('sha256', $document), 'ref' => 'identity-test']), 'replay_time_ms' => 0, 'recorded_at' => now()]);

        DB::table('discovery_runs')->where('id', $run)->update(['state' => 'completed', 'processed' => 1, 'started_at' => now(), 'deadline_at' => now()->addSeconds(30), 'finished_at' => now()]);

        return $id;
    }
}
