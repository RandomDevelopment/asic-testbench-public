<?php

namespace App\Application;

use App\Domain\ChassisFactsData;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ChassisFacts
{
    /** @param array<string, mixed> $facts */
    public function record(User $actor, string $chassisId, array $facts, string $reason, ?string $expectedCurrent): string
    {
        Gate::forUser($actor)->authorize('operator-facts');
        try {
            ChassisFactsData::validate($facts);
        } catch (\InvalidArgumentException $failure) {
            throw ValidationException::withMessages(['facts' => $failure->getMessage()]);
        }
        if (trim($reason) === '' || mb_strlen($reason) > 1000) {
            throw ValidationException::withMessages(['factReason' => 'Record the physical evidence and reason for this entry or correction.']);
        }

        return DB::transaction(function () use ($actor, $chassisId, $facts, $reason, $expectedCurrent): string {
            abort_unless(DB::table('chassis')->where('id', $chassisId)->lockForUpdate()->first() !== null, 404);
            $current = $this->current($chassisId);
            if (($current->id ?? null) !== $expectedCurrent) {
                throw ValidationException::withMessages(['facts' => 'The chassis facts changed. Reload them before saving.']);
            }
            $id = (string) Str::ulid();
            DB::table('chassis_facts')->insert(['id' => $id, 'chassis_id' => $chassisId, 'facts' => json_encode($facts, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), 'schema_version' => ChassisFactsData::VERSION, 'source' => 'operator', 'verification_method' => 'operator-confirmation', 'actor_id' => $actor->getKey(), 'reason' => trim($reason), 'supersedes_id' => $expectedCurrent, 'recorded_at' => now()]);

            return $id;
        });
    }

    public function chassisForMiner(string $minerId): string
    {
        $chassis = DB::table('miner_identity_links')->where('miner_id', $minerId)->orderByDesc('sequence')->value('chassis_id');
        if (! is_string($chassis)) {
            throw ValidationException::withMessages(['historyMiner' => 'Choose a miner with a reviewed chassis identity.']);
        }

        return $chassis;
    }

    public function current(string $chassisId): ?\stdClass
    {
        return DB::table('chassis_facts')->where('chassis_id', $chassisId)->orderByDesc('sequence')->first();
    }

    /** @return Collection<int, \stdClass> */
    public function history(string $chassisId): Collection
    {
        return DB::table('chassis_facts')->join('users', 'users.id', '=', 'chassis_facts.actor_id')->where('chassis_id', $chassisId)->select('chassis_facts.*', 'users.name as actor_name')->orderBy('chassis_facts.sequence')->get();
    }
}
