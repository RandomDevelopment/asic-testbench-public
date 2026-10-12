<?php

namespace Tests\Database;

use App\Application\ChassisFacts;
use App\Application\MinerIdentity;
use App\Livewire\Inventory;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\Uid\Ulid;
use Tests\Support\InventoryFixtures;
use Tests\TestCase;

class ChassisFactsTest extends TestCase
{
    use InventoryFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate:fresh', ['--force' => true]);
        Queue::fake();
    }

    public function test_attributed_corrections_append_new_chassis_facts(): void
    {
        $actor = $this->operator();
        $miner = $this->identifiedMiner($actor);
        $chassis = DB::table('miner_identity_links')->where('miner_id', $miner['miner_id'])->value('chassis_id');
        $facts = app(ChassisFacts::class);
        $unknown = ['sticker_model' => null, 'sticker_hashrate_ths' => null, 'owner' => null, 'visual_condition' => null];
        $a = $facts->record($actor, $chassis, $unknown, 'Label unreadable on intake.', null);
        $b = $facts->record($actor, $chassis, array_replace($unknown, ['sticker_hashrate_ths' => 188, 'owner' => 'Synthetic owner']), 'Operator inspected the chassis label.', $a);
        $this->assertSame(2, DB::table('chassis_facts')->count());
        $this->assertSame($a, DB::table('chassis_facts')->where('id', $b)->value('supersedes_id'));
        $this->assertSame($actor->getKey(), DB::table('chassis_facts')->where('id', $b)->value('actor_id'));
        $this->assertNull(json_decode(DB::table('chassis_facts')->where('id', $a)->value('facts'), true)['sticker_hashrate_ths']);
        $this->assertSame(188, json_decode($facts->current($chassis)->facts, true)['sticker_hashrate_ths']);
    }

    public function test_zero_rating_and_controller_replacement_keep_the_same_chassis_facts(): void
    {
        $actor = $this->operator();
        $miner = $this->identifiedMiner($actor);
        $facts = app(ChassisFacts::class);
        $chassis = $facts->chassisForMiner($miner['miner_id']);
        $id = $facts->record($actor, $chassis, ['sticker_model' => null, 'sticker_hashrate_ths' => 0, 'owner' => '0', 'visual_condition' => null], 'Synthetic zero-valued label observation.', null);
        $identity = app(MinerIdentity::class);
        $conflict = $identity->match($actor, $this->observation($actor, ['controller_id' => 'replacement']));
        $identity->resolve($actor, $conflict['id'], $miner['miner_id'], 'Same physical chassis after controller replacement.', 'replacement');
        $this->assertSame($chassis, $facts->chassisForMiner($miner['miner_id']));
        $this->assertSame($id, $facts->current($chassis)->id);
        $this->assertSame(0, json_decode($facts->current($chassis)->facts, true)['sticker_hashrate_ths']);
    }

    public function test_stale_edits_do_not_replace_current_facts(): void
    {
        $actor = $this->operator();
        $miner = $this->identifiedMiner($actor);
        $facts = app(ChassisFacts::class);
        $chassis = $facts->chassisForMiner($miner['miner_id']);
        $data = ['sticker_model' => null, 'sticker_hashrate_ths' => null, 'owner' => null, 'visual_condition' => null];
        $facts->record($actor, $chassis, $data, 'Unknown at intake.', null);
        $this->expectException(ValidationException::class);
        $facts->record($actor, $chassis, $data, 'Concurrent stale edit.', null);
    }

    public function test_backdated_identifiers_do_not_hide_later_fact_corrections(): void
    {
        $actor = $this->operator();
        $miner = $this->identifiedMiner($actor);
        $service = app(ChassisFacts::class);
        $chassis = $service->chassisForMiner($miner['miner_id']);
        $data = ['sticker_model' => null, 'sticker_hashrate_ths' => 188, 'owner' => null, 'visual_condition' => null];
        $first = $service->record($actor, $chassis, $data, 'First synthetic label.', null);
        Str::createUlidsUsing(fn () => new Ulid('01ARZ3NDEKTSV4RRFFQ69G5FAV'));
        try {
            $second = $service->record($actor, $chassis, array_replace($data, ['sticker_hashrate_ths' => 200]), 'Later label correction with a backdated identifier.', $first);
        } finally {
            Str::createUlidsUsing(null);
        }
        $this->assertSame($second, $service->current($chassis)->id);
        $this->assertSame($second, $service->history($chassis)->last()->id);
    }

    public function test_browser_requires_physical_confirmation_and_preserves_html_as_text(): void
    {
        $actor = $this->operator();
        $miner = $this->identifiedMiner($actor);
        $component = Livewire::actingAs($actor)->test(Inventory::class)->set('historyMiner', $miner['miner_id'])->call('loadFacts')->set('stickerRating', '188')->set('owner', '<script>synthetic</script>')->set('factReason', 'Synthetic physical review.')->call('saveFacts')->assertHasErrors('physicalConfirmed');
        $component->set('physicalConfirmed', true)->call('saveFacts')->assertHasNoErrors()->assertSee('Chassis facts recorded.')->assertDontSeeHtml('<script>synthetic</script>');
        $component->set('historyMiner', 'changed-selection')->call('saveFacts')->assertHasErrors('facts');
        $this->assertSame(1, DB::table('chassis_facts')->count());
    }

    public function test_facts_cannot_be_rewritten_and_migration_preserves_existing_versions(): void
    {
        $this->test_attributed_corrections_append_new_chassis_facts();
        $migration = require database_path('migrations/2026_10_11_030000_create_chassis_facts.php');
        $migration->up();
        $this->assertSame(2, DB::table('chassis_facts')->count());
        $this->expectException(QueryException::class);
        DB::table('chassis_facts')->delete();
    }

    public function test_small_stored_ratings_remain_editable_after_reloading(): void
    {
        $actor = $this->operator();
        $miner = $this->identifiedMiner($actor)['miner_id'];
        $component = Livewire::actingAs($actor)->test(Inventory::class)->set('historyMiner', $miner)->call('loadFacts')
            ->set('stickerRating', '0.000001')->set('physicalConfirmed', true)->set('factReason', 'Synthetic small rating.')
            ->call('saveFacts')->assertHasNoErrors()->call('loadFacts')->assertSet('stickerRating', '0.000001')
            ->set('owner', 'Corrected owner')->set('physicalConfirmed', true)->set('factReason', 'Corrected ownership only.')
            ->call('saveFacts')->assertHasNoErrors();
        $this->assertSame(2, DB::table('chassis_facts')->count());
        $this->assertSame(0.000001, json_decode(DB::table('chassis_facts')->orderByDesc('sequence')->value('facts'), true)['sticker_hashrate_ths']);
    }

    public function test_unpersisted_users_cannot_amend_physical_facts(): void
    {
        $this->expectException(AuthorizationException::class);
        app(ChassisFacts::class)->record(new User, 'untrusted', [], '', null);
    }

    public function test_refresh_labels_the_database_current_facts_without_changing_the_edit_token(): void
    {
        $actor = $this->operator();
        $miner = $this->identifiedMiner($actor)['miner_id'];
        $facts = app(ChassisFacts::class);
        $chassis = $facts->chassisForMiner($miner);
        $data = ['sticker_model' => null, 'sticker_hashrate_ths' => null, 'owner' => 'Old synthetic owner', 'visual_condition' => null];
        $old = $facts->record($actor, $chassis, $data, 'First physical record.', null);
        $component = Livewire::actingAs($actor)->test(Inventory::class)->set('historyMiner', $miner)->call('loadFacts');
        $fresh = $facts->record($actor, $chassis, array_replace($data, ['owner' => 'Fresh synthetic owner']), 'Another operator corrected ownership.', $old);
        $component->call('$refresh')->assertSet('loadedFactId', $old);
        preg_match_all('/<article[^>]*>(.*?)<\/article>/s', $component->html(), $articles);
        $current = array_values(array_filter($articles[1], fn ($article) => str_contains($article, 'Fresh synthetic owner')));
        $historical = array_values(array_filter($articles[1], fn ($article) => str_contains($article, 'Old synthetic owner')));
        $this->assertCount(1, $current);
        $this->assertStringContainsString('Current chassis facts', $current[0]);
        $this->assertCount(1, $historical);
        $this->assertStringContainsString('Historical chassis facts', $historical[0]);
        $component->set('physicalConfirmed', true)->set('factReason', 'Stale editor correction.')->call('saveFacts')->assertHasErrors('facts');
        $this->assertSame($fresh, $facts->current($chassis)->id);
    }
}
