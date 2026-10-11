<?php

namespace Tests\Database;

use App\Application\Discovery;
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
        $resolved = $service->resolve($actor, $conflict['id'], $a['miner_id'], 'Operator confirmed the same physical chassis after controller repair.');
        $after = DB::table('miner_identity_links')->orderByDesc('id')->first();
        $this->assertSame($before->chassis_id, $after->chassis_id);
        $this->assertNotSame($before->controller_id, $after->controller_id);
        $this->assertSame($conflict['id'], $resolved['supersedes_id']);
        $this->assertSame('conflicting', DB::table('identity_decisions')->where('id', $conflict['id'])->value('outcome'));
        $this->expectException(ValidationException::class);
        $service->resolve($actor, $conflict['id'], null, 'A stale second resolution.');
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
        $component->set('candidate', $candidate)->call('resolve')->assertHasNoErrors()->assertSee('Identity new');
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
            $service->resolve($actor, $conflict['id'], $first['miner_id'], 'Later physical approval with a backdated identifier timestamp.');
        } finally {
            Str::createUlidsUsing(null);
        }
        $this->assertSame('matched', $service->match($actor, $candidate)['outcome']);
        $current = $service->currentLinks()->first();
        $this->assertSame('Corrected-model', json_decode($current->facts, true)['model']);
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

        return $id;
    }
}
