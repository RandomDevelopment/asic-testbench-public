<?php

namespace App\Application;

use App\Domain\HistoryFacts;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class MinerHistory
{
    public function capture(string $decisionId, bool $backfill = false): void
    {
        DB::transaction(function () use ($decisionId, $backfill): void {
            $decision = DB::table('identity_decisions')->where('id', $decisionId)->lockForUpdate()->first();
            if ($decision === null || $decision->miner_id === null || DB::table('miner_observations')->where('decision_id', $decisionId)->exists()) {
                return;
            }
            $candidate = DB::table('discovery_candidates')->where('id', $decision->candidate_id)->first();
            $link = DB::table('miner_identity_links')->where('decision_id', $decisionId)->first();
            if ($candidate === null || $link === null) {
                throw new \RuntimeException('History requires accepted identity evidence.');
            }
            $facts = HistoryFacts::fromObservation(json_decode($candidate->observation, true, flags: JSON_THROW_ON_ERROR));
            $artifact = json_decode($candidate->artifact, true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($artifact) || ! in_array($artifact['source_class'] ?? null, ['synthetic', 'sanitized-capture'], true) || ! is_string($artifact['parser_version'] ?? null) || ! preg_match('/^[a-zA-Z0-9._-]{1,80}$/D', $artifact['parser_version']) || ! is_string($artifact['sha256'] ?? null) || ! preg_match('/^[a-f0-9]{64}$/D', $artifact['sha256'])) {
                throw new \RuntimeException('History requires safe versioned evidence.');
            }
            DB::table('miner_observations')->insert(['id' => (string) Str::ulid(), 'miner_id' => $decision->miner_id, 'chassis_id' => $link->chassis_id, 'controller_id' => $link->controller_id, 'decision_id' => $decisionId, 'bench_slot_id' => $backfill ? null : DB::table('bench_slots')->where('active_miner_id', $decision->miner_id)->value('id'), 'model' => $facts['model'], 'mac_address' => $facts['mac_address'], 'serial_number' => $facts['serial_number'], 'controller_identifier' => $facts['controller_id'], 'firmware_family' => $facts['firmware_family'], 'firmware_version' => $facts['firmware_version'], 'board_identifiers' => $facts['board_identifiers'] === null ? null : json_encode($facts['board_identifiers'], JSON_THROW_ON_ERROR), 'ip_address' => $candidate->address, 'source' => $artifact['source_class'], 'confidence' => $artifact['source_class'] === 'synthetic' ? 'replay' : 'observed', 'parser_version' => $artifact['parser_version'], 'schema_version' => HistoryFacts::VERSION, 'artifact' => $candidate->artifact, 'observed_at' => $candidate->recorded_at, 'recorded_at' => now()]);
        });
    }

    /** @return Collection<int, \stdClass> */
    public function timeline(string $minerId): Collection
    {
        return DB::table('miner_observations')->join('identity_decisions', 'identity_decisions.id', '=', 'miner_observations.decision_id')->where('miner_observations.miner_id', $minerId)->select('miner_observations.*')->orderBy('identity_decisions.sequence')->get();
    }

    /** @return list<array<string, mixed>> */
    public function identifiers(string $minerId): array
    {
        $timeline = $this->timeline($minerId);
        $current = $timeline->last();
        $facts = [];
        foreach ($timeline as $observation) {
            foreach (['mac_address', 'serial_number', 'model', 'controller_identifier', 'firmware_family', 'firmware_version', 'ip_address', 'board_identifiers'] as $field) {
                $value = $observation->{$field};
                if ($value === null) {
                    continue;
                }
                $key = $field.'|'.$value;
                if (! isset($facts[$key])) {
                    $facts[$key] = ['field' => $field, 'value' => $value, 'first_seen' => $observation->observed_at, 'last_seen' => $observation->observed_at, 'source' => $observation->source, 'confidence' => $observation->confidence, 'current' => $current !== null && $current->{$field} === $value];
                }
                $facts[$key]['first_seen'] = min($facts[$key]['first_seen'], $observation->observed_at);
                $facts[$key]['last_seen'] = max($facts[$key]['last_seen'], $observation->observed_at);
            }
        }

        return array_values($facts);
    }

    /** @return Collection<int, \stdClass> */
    public function conflicts(string $minerId): Collection
    {
        return DB::table('identity_decisions')->whereIn('outcome', ['ambiguous', 'conflicting'])->whereRaw('JSON_CONTAINS(candidates, JSON_QUOTE(?))', [$minerId])->whereNotExists(function ($query): void {
            $query->selectRaw('1')->from('identity_decisions as resolution')->whereColumn('resolution.supersedes_id', 'identity_decisions.id');
        })->get();
    }
}
