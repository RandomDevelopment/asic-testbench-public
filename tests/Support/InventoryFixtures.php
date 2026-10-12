<?php

namespace Tests\Support;

use App\Application\Discovery;
use App\Application\MinerIdentity;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

trait InventoryFixtures
{
    protected function operator(bool $administrator = false): User
    {
        return User::create(['name' => 'Synthetic', 'email' => 'inventory-'.Str::uuid().'@example.invalid', 'password' => 'synthetic-password-42', 'administrator' => $administrator]);
    }

    /** @param array<string, mixed> $changes */
    protected function observation(User $actor, array $changes = [], string $address = '192.0.2.1', string $source = 'synthetic'): string
    {
        $run = app(Discovery::class)->start($actor, $address, 30000);
        $facts = array_replace(['model' => 'S21', 'mac_address' => '020000000001', 'serial_number' => 'synthetic-serial', 'controller_id' => 'synthetic-controller'], $changes);
        $id = (string) Str::ulid();
        $document = json_encode($facts, JSON_THROW_ON_ERROR);
        DB::table('discovery_candidates')->insert(['id' => $id, 'run_id' => $run, 'address' => $address, 'correlation_id' => (string) Str::uuid(), 'observation' => $document, 'artifact' => json_encode(['source_class' => $source, 'parser_version' => 'inventory-test-1.0', 'sha256' => hash('sha256', $document), 'ref' => 'inventory-test']), 'replay_time_ms' => 0, 'recorded_at' => now()]);

        DB::table('discovery_runs')->where('id', $run)->update(['state' => 'completed', 'processed' => 1, 'started_at' => now(), 'deadline_at' => now()->addSeconds(30), 'finished_at' => now()]);

        return $id;
    }

    /** @return array<string, mixed> */
    protected function identifiedMiner(User $actor): array
    {
        return app(MinerIdentity::class)->match($actor, $this->observation($actor));
    }
}
