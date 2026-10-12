<?php

namespace Tests\Database;

use App\Application\MinerHistory;
use App\Application\MinerIdentity;
use App\Domain\HistoryFacts;
use App\Livewire\Inventory;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\InventoryFixtures;
use Tests\TestCase;

class MinerHistoryTest extends TestCase
{
    use InventoryFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate:fresh', ['--force' => true]);
        Queue::fake();
    }

    public function test_ip_and_firmware_changes_preserve_traceable_history(): void
    {
        $actor = $this->operator();
        $identity = app(MinerIdentity::class);
        $a = $identity->match($actor, $this->observation($actor, ['firmware_family' => 'VNish', 'firmware_version' => 'v1', 'board_identifiers' => ['board-0']]));
        $identity->match($actor, $this->observation($actor, ['firmware_family' => 'VNish', 'firmware_version' => 'v2', 'board_identifiers' => ['board-0']], '192.0.2.9'));
        $history = app(MinerHistory::class)->timeline($a['miner_id']);
        $this->assertSame(2, count($history));
        $this->assertSame('192.0.2.1', $history[0]->ip_address);
        $this->assertSame('v1', $history[0]->firmware_version);
        $this->assertSame('192.0.2.9', $history[1]->ip_address);
        $this->assertSame('v2', $history[1]->firmware_version);
        $this->assertSame('inventory-test-1.0', $history[1]->parser_version);
        $this->assertSame('synthetic', $history[1]->source);
        $this->assertSame(2, DB::table('miner_observations')->count());
    }

    public function test_controller_and_serial_conflicts_preserve_evidence_until_resolution(): void
    {
        $actor = $this->operator();
        $identity = app(MinerIdentity::class);
        $first = $this->identifiedMiner($actor);
        $old = DB::table('miner_observations')->first();
        $conflict = $identity->match($actor, $this->observation($actor, ['controller_id' => 'replacement', 'serial_number' => 'replacement-serial']));
        $history = app(MinerHistory::class);
        $this->assertSame(1, count($history->conflicts($first['miner_id'])));
        $this->assertSame(1, count($history->timeline($first['miner_id'])));
        $identity->resolve($actor, $conflict['id'], $first['miner_id'], 'Same chassis, replacement controller confirmed physically.', 'replacement');
        $new = $history->timeline($first['miner_id'])->last();
        $this->assertSame($old->chassis_id, $new->chassis_id);
        $this->assertNotSame($old->controller_id, $new->controller_id);
        $this->assertSame('replacement-serial', $new->serial_number);
        $this->assertSame(0, count($history->conflicts($first['miner_id'])));
        Livewire::actingAs($actor)->test(Inventory::class)->set('historyMiner', $first['miner_id'])->assertSee('replacement-serial')->assertSee('Historical')->assertSee('Current observation');
    }

    public function test_first_last_seen_and_unknown_current_facts_are_explicit(): void
    {
        $actor = $this->operator();
        $first = $this->identifiedMiner($actor);
        Carbon::setTestNow(now()->addMinutes(1));
        try {
            app(MinerIdentity::class)->match($actor, $this->observation($actor, ['model' => null]));
        } finally {
            Carbon::setTestNow();
        }
        $history = app(MinerHistory::class);
        $facts = $history->identifiers($first['miner_id']);
        $model = array_values(array_filter($facts, fn ($fact) => $fact['field'] === 'model'))[0];
        $mac = array_values(array_filter($facts, fn ($fact) => $fact['field'] === 'mac_address'))[0];
        $this->assertFalse($model['current']);
        $this->assertTrue($mac['current']);
        $this->assertGreaterThan($mac['first_seen'], $mac['last_seen']);
        $this->assertNull($history->timeline($first['miner_id'])->last()->model);
    }

    public function test_history_migration_backfills_without_guessing_old_slots_and_rejects_rewrites(): void
    {
        $actor = $this->operator();
        $first = $this->identifiedMiner($actor);
        $migration = require database_path('migrations/2026_10_11_020000_create_miner_history.php');
        $migration->down();
        $migration->up();
        $migration->up();
        $this->assertSame(1, DB::table('miner_observations')->where('miner_id', $first['miner_id'])->count());
        $this->assertNull(DB::table('miner_observations')->value('bench_slot_id'));
        $this->expectException(QueryException::class);
        DB::table('miner_observations')->update(['source' => 'rewritten']);
    }

    public function test_each_board_retains_its_own_history_across_list_changes(): void
    {
        $actor = $this->operator();
        $identity = app(MinerIdentity::class);
        $first = $identity->match($actor, $this->observation($actor, ['board_identifiers' => ['A', 'B']]));
        Carbon::setTestNow(now()->addMinute());
        try {
            $identity->match($actor, $this->observation($actor, ['board_identifiers' => ['A', 'C']]));
            $facts = array_column(array_filter(app(MinerHistory::class)->identifiers($first['miner_id']), fn ($fact) => $fact['field'] === 'board_identifiers'), null, 'value');
            $this->assertCount(3, $facts);
            $this->assertTrue($facts['A']['current']);
            $this->assertGreaterThan($facts['A']['first_seen'], $facts['A']['last_seen']);
            $this->assertFalse($facts['B']['current']);
            $this->assertTrue($facts['C']['current']);
            $identity->match($actor, $this->observation($actor, ['board_identifiers' => null]));
            $boards = array_filter(app(MinerHistory::class)->identifiers($first['miner_id']), fn ($fact) => $fact['field'] === 'board_identifiers');
            $this->assertSame([], array_values(array_filter($boards, fn ($fact) => $fact['current'])));
            $this->assertSame(['A', 'B'], json_decode(app(MinerHistory::class)->timeline($first['miner_id'])->first()->board_identifiers, true));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_identifier_summary_uses_the_latest_accepted_occurrence_provenance(): void
    {
        $actor = $this->operator();
        $first = $this->identifiedMiner($actor);
        Carbon::setTestNow(now()->addMinute());
        try {
            app(MinerIdentity::class)->match($actor, $this->observation($actor, source: 'sanitized-capture'));
            $history = app(MinerHistory::class);
            $mac = array_values(array_filter($history->identifiers($first['miner_id']), fn ($fact) => $fact['field'] === 'mac_address'))[0];
            $this->assertSame('sanitized-capture', $mac['source']);
            $this->assertSame('observed', $mac['confidence']);
            $this->assertGreaterThan($mac['first_seen'], $mac['last_seen']);
            $this->assertSame('synthetic', $history->timeline($first['miner_id'])->first()->source);
            $this->assertSame('replay', $history->timeline($first['miner_id'])->first()->confidence);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_resolved_history_shows_the_approving_actor_and_reason(): void
    {
        $actor = $this->operator();
        $reviewer = $this->operator();
        $reviewer->update(['name' => 'Synthetic repair reviewer']);
        $identity = app(MinerIdentity::class);
        $miner = $this->identifiedMiner($actor)['miner_id'];
        $conflict = $identity->match($actor, $this->observation($actor, ['controller_id' => 'replacement-controller']));
        $reason = 'Physically confirmed the replacement on this same chassis.';
        $identity->resolve($reviewer, $conflict['id'], $miner, $reason, 'correction');
        Livewire::actingAs($actor)->test(Inventory::class)->set('historyMiner', $miner)
            ->assertSee('Synthetic repair reviewer')->assertSee($reason)->assertSee('Operator resolution:');
    }

    public function test_history_selector_keeps_older_miners_accessible(): void
    {
        $actor = $this->operator();
        $miner = $this->identifiedMiner($actor)['miner_id'];
        for ($index = 0; $index < 50; $index++) {
            DB::table('miners')->insert(['id' => (string) Str::ulid(), 'model' => 'Synthetic newer miner', 'source' => 'test', 'created_at' => now(), 'updated_at' => now()]);
        }
        Livewire::actingAs($actor)->test(Inventory::class)->assertViewHas('miners', fn ($miners) => $miners->contains('id', $miner))
            ->set('historyMiner', $miner)->assertSee('synthetic-controller');
    }

    public function test_transferred_controller_evidence_is_historical_on_the_source_miner(): void
    {
        $actor = $this->operator();
        $identity = app(MinerIdentity::class);
        $source = $this->identifiedMiner($actor)['miner_id'];
        $target = $identity->match($actor, $this->observation($actor, ['mac_address' => '020000000002', 'serial_number' => 'target-serial', 'controller_id' => 'target-controller']))['miner_id'];
        $decision = $identity->match($actor, $this->observation($actor, ['model' => 'S19']));
        $identity->resolve($actor, $decision['id'], $target, 'Physically confirmed transfer to the target chassis.', 'transfer');
        $history = app(MinerHistory::class);
        $this->assertCount(1, $history->timeline($source));
        $this->assertNotEmpty($history->identifiers($source));
        $this->assertSame([], array_values(array_filter($history->identifiers($source), fn ($fact) => $fact['current'])));
        $this->assertNotEmpty(array_filter($history->identifiers($target), fn ($fact) => $fact['current']));
    }

    public function test_rich_candidate_reviews_render_board_lists_and_unknown_values(): void
    {
        $actor = $this->operator();
        foreach ([['board-0', 'board-1'], [], null] as $boards) {
            $candidate = $this->observation($actor, ['board_identifiers' => $boards]);
            Livewire::actingAs($actor)->test(Inventory::class)->set('candidate', $candidate)->call('review')->assertHasNoErrors()
                ->assertSee($boards === null ? 'Unknown' : json_encode($boards, JSON_THROW_ON_ERROR));
        }
    }

    public static function reparseContexts(): array
    {
        return [[true, true], [false, true], [true, false], [false, false]];
    }

    #[DataProvider('reparseContexts')]
    public function test_history_reparsing_appends_a_versioned_interpretation_and_preserves_old_facts(bool $knownSlot, bool $backfill): void
    {
        $actor = $this->operator();
        $decision = $this->identifiedMiner($actor);
        $versionMigration = require database_path('migrations/2026_10_11_020001_version_history_interpretations.php');
        $versionMigration->down();
        $before = DB::table('miner_observations')->first();
        $site = (string) Str::ulid();
        $slot = (string) Str::ulid();
        DB::table('sites')->insert(['id' => $site, 'name' => 'Synthetic original bench']);
        DB::table('bench_slots')->insert(['id' => $slot, 'site_id' => $site, 'name' => 'Original position', 'active_miner_id' => $decision['miner_id']]);
        $originalSlot = $knownSlot ? $slot : null;
        DB::unprepared('DROP TRIGGER immutable_miner_observations_UPDATE');
        DB::table('miner_observations')->where('id', $before->id)->update(['schema_version' => 'history-legacy', 'model' => 'Incorrect-old-model', 'bench_slot_id' => $originalSlot]);
        DB::unprepared("CREATE TRIGGER immutable_miner_observations_UPDATE BEFORE UPDATE ON miner_observations FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Miner history is immutable'");
        $legacy = DB::table('miner_observations')->first();
        $history = app(MinerHistory::class);
        if ($backfill) {
            $versionMigration->up();
        } else {
            DB::statement('ALTER TABLE miner_observations ADD UNIQUE miner_observations_decision_version_unique (decision_id, schema_version), DROP INDEX miner_observations_decision_id_unique');
            $history->capture($decision['id']);
        }
        $versionMigration->up();
        $history->capture($decision['id']);
        $history->capture($decision['id']);
        $this->assertSame(2, DB::table('miner_observations')->count());
        $this->assertEquals($legacy, DB::table('miner_observations')->where('id', $legacy->id)->first());
        $current = $history->timeline($decision['miner_id'])->last();
        $this->assertSame(HistoryFacts::VERSION, $current->schema_version);
        $this->assertSame('S21', $current->model);
        $this->assertSame($legacy->artifact, $current->artifact);
        $this->assertSame($legacy->parser_version, $current->parser_version);
        $this->assertSame($legacy->observed_at, $current->observed_at);
        $this->assertSame($originalSlot, $current->bench_slot_id);
        $models = array_values(array_filter($history->identifiers($decision['miner_id']), fn ($fact) => $fact['field'] === 'model'));
        $this->assertSame(['S21'], array_column($models, 'value'));
        Livewire::actingAs($actor)->test(Inventory::class)->set('historyMiner', $decision['miner_id'])->assertSee('history-legacy')->assertSee(HistoryFacts::VERSION);
        $this->expectException(QueryException::class);
        DB::table('miner_observations')->where('id', $current->id)->update(['model' => 'Rewritten']);
    }
}
