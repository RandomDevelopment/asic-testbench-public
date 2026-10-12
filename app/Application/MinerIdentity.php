<?php

namespace App\Application;

use App\Domain\IdentityMatcher;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class MinerIdentity
{
    /** @return array<string, mixed> */
    public function match(User $actor, string $candidateId): array
    {
        Gate::forUser($actor)->authorize('operator-facts');

        return DB::transaction(function () use ($actor, $candidateId): array {
            $this->lockRegistry();
            $previousDecision = DB::table('identity_decisions')->where('candidate_id', $candidateId)->orderByDesc('sequence')->first();
            if ($previousDecision !== null && (! in_array($previousDecision->outcome, ['ambiguous', 'conflicting'], true) || ! $this->identityChangedSince($previousDecision->sequence))) {
                return (array) $previousDecision;
            }
            $candidate = DB::table('discovery_candidates')->where('id', $candidateId)->first();
            abort_unless($candidate !== null, 404);
            $facts = IdentityMatcher::normalize(json_decode($candidate->observation, true, flags: JSON_THROW_ON_ERROR));
            $known = [];
            $currentLinks = $this->currentLinks();
            foreach ($currentLinks as $link) {
                $known[] = ['id' => $link->miner_id, 'facts' => json_decode($link->facts, true, flags: JSON_THROW_ON_ERROR)];
            }
            $result = IdentityMatcher::decide($facts, $known);
            $matchedLink = $result['outcome'] === 'matched' ? $currentLinks->firstWhere('miner_id', $result['candidates'][0]) : null;
            $currentFacts = $matchedLink === null ? [] : json_decode($matchedLink->facts, true, flags: JSON_THROW_ON_ERROR);
            $historicalIds = [];
            $historicalControllerHit = false;
            $history = DB::table('miner_identity_links')->orderBy('sequence')->get();
            $owners = $history->keyBy('controller_id');
            foreach ($history as $link) {
                $previous = json_decode($link->facts, true, flags: JSON_THROW_ON_ERROR);
                foreach (['mac_address', 'serial_number', 'controller_id'] as $field) {
                    if ($facts[$field] !== null && $facts[$field] === ($previous[$field] ?? null)) {
                        $historicalIds[] = $owners[$link->controller_id]->miner_id;
                        $historicalControllerHit = $historicalControllerHit || ($matchedLink !== null && $link->controller_id !== $matchedLink->controller_id && $facts[$field] !== ($currentFacts[$field] ?? null));
                    }
                }
            }
            $historicalIds = array_values(array_unique($historicalIds));
            if ($historicalControllerHit || array_diff($historicalIds, $result['candidates']) !== []) {
                $candidates = array_values(array_unique(array_merge($result['candidates'], $historicalIds)));
                sort($candidates);
                $result = ['outcome' => count($candidates) > 1 ? 'conflicting' : 'ambiguous', 'reason' => 'Identifiers also match retained component history. Operator review is required.', 'candidates' => $candidates];
            }
            $minerId = $result['outcome'] === 'matched' ? $result['candidates'][0] : null;
            if ($result['outcome'] === 'new') {
                $minerId = $this->newMiner($facts);
            }

            return $this->record($actor, $candidateId, $minerId, $facts, $result['outcome'], $result['reason'], $result['candidates'], $previousDecision->id ?? null);
        });
    }

    /** @return array<string, mixed> */
    public function resolve(User $actor, string $decisionId, ?string $minerId, string $reason, string $resolutionType): array
    {
        Gate::forUser($actor)->authorize('operator-facts');
        if (trim($reason) === '' || mb_strlen($reason) > 1000) {
            throw ValidationException::withMessages(['reason' => 'Explain the physical evidence used to resolve this identity.']);
        }

        if (! in_array($resolutionType, ['correction', 'replacement', 'transfer', 'separate'], true) || ($minerId === null && ! in_array($resolutionType, ['separate', 'transfer'], true)) || ($minerId !== null && $resolutionType === 'separate')) {
            throw ValidationException::withMessages(['resolutionType' => 'Corrections and replacements require an existing miner. A retained-controller transfer can use a new or existing miner; a separate physical miner requires a new record.']);
        }

        return DB::transaction(function () use ($actor, $decisionId, $minerId, $reason, $resolutionType): array {
            $this->lockRegistry();
            $decision = DB::table('identity_decisions')->where('id', $decisionId)->first();
            abort_unless($decision !== null, 404);
            $latest = DB::table('identity_decisions')->where('candidate_id', $decision->candidate_id)->orderByDesc('sequence')->value('id');
            if ($latest !== $decisionId || ! in_array($decision->outcome, ['ambiguous', 'conflicting'], true)) {
                throw ValidationException::withMessages(['decision' => 'Reload the current unresolved decision before resolving it.']);
            }
            if ($this->identityChangedSince($decision->sequence)) {
                throw ValidationException::withMessages(['decision' => 'Miner identities changed. Review this candidate again before resolving it.']);
            }
            $candidate = DB::table('discovery_candidates')->where('id', $decision->candidate_id)->first();
            $facts = IdentityMatcher::normalize(json_decode($candidate->observation, true, flags: JSON_THROW_ON_ERROR));
            if ($minerId !== null && ! DB::table('miners')->where('id', $minerId)->exists()) {
                throw ValidationException::withMessages(['miner' => 'Choose an existing miner or create a new record.']);
            }
            $outcome = $minerId === null ? 'new' : 'matched';
            $minerId ??= $this->newMiner($facts);

            return $this->record($actor, $decision->candidate_id, $minerId, $facts, $outcome, 'Operator resolution: '.trim($reason), json_decode($decision->candidates, true), $decisionId, $resolutionType);
        });
    }

    /** @return Collection<int, \stdClass> */
    public function currentLinks(): Collection
    {
        return DB::table('miner_identity_links as current')->whereNotExists(function ($query): void {
            $query->selectRaw('1')->from('miner_identity_links as newer')->whereColumn('newer.miner_id', 'current.miner_id')->whereColumn('newer.sequence', '>', 'current.sequence');
        })->whereNotExists(function ($query): void {
            $query->selectRaw('1')->from('miner_identity_links as transferred')->whereColumn('transferred.controller_id', 'current.controller_id')->whereColumn('transferred.miner_id', '!=', 'current.miner_id')->whereColumn('transferred.sequence', '>', 'current.sequence');
        })->orderBy('current.miner_id')->get();
    }

    private function identityChangedSince(int $sequence): bool
    {
        return DB::table('identity_decisions')->whereNotNull('miner_id')->where('sequence', '>', $sequence)->exists();
    }

    private function lockRegistry(): void
    {
        if (DB::table('identity_registry')->where('id', 1)->lockForUpdate()->first() === null) {
            throw new \RuntimeException('Identity registry is unavailable.');
        }
    }

    /** @param array<string, string|null> $facts */
    private function newMiner(array $facts): string
    {
        $id = (string) Str::ulid();
        DB::table('miners')->insert(['id' => $id, 'model' => $facts['model'], 'source' => IdentityMatcher::VERSION, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    /** @param array<string, string|null> $facts
     * @param  list<string>  $candidates
     * @return array<string, mixed>
     */
    private function record(User $actor, string $candidateId, ?string $minerId, array $facts, string $outcome, string $reason, array $candidates, ?string $supersedes = null, ?string $resolutionType = null): array
    {
        $id = (string) Str::ulid();
        DB::table('identity_decisions')->insert(['id' => $id, 'candidate_id' => $candidateId, 'miner_id' => $minerId, 'outcome' => $outcome, 'rules_version' => IdentityMatcher::VERSION, 'reason' => $reason, 'candidates' => json_encode($candidates, JSON_THROW_ON_ERROR), 'supersedes_id' => $supersedes, 'resolution_type' => $resolutionType, 'actor_id' => $actor->getKey(), 'created_at' => now()]);
        if ($minerId !== null) {
            $retained = DB::table('miner_identity_links')->where('miner_id', $minerId)->orderByDesc('sequence')->first();
            $chassis = $retained->chassis_id ?? $this->component('chassis');
            $previous = $this->currentLinks()->firstWhere('miner_id', $minerId);
            $oldFacts = $previous === null ? ['model' => DB::table('miners')->where('id', $minerId)->value('model')] : json_decode($previous->facts, true, flags: JSON_THROW_ON_ERROR);
            $controller = $previous->controller_id ?? null;
            if ($resolutionType === 'transfer') {
                $historical = collect();
                foreach (['mac_address', 'serial_number', 'controller_id'] as $field) {
                    if ($facts[$field] !== null) {
                        $historical = $historical->merge(DB::table('miner_identity_links')->whereRaw("JSON_TYPE(JSON_EXTRACT(facts, '$.$field')) = 'STRING' AND JSON_UNQUOTE(JSON_EXTRACT(facts, '$.$field')) = ?", [$facts[$field]])->distinct()->pluck('controller_id'));
                    }
                }
                $historical = $historical->unique();
                if ($historical->count() !== 1) {
                    throw ValidationException::withMessages(['resolutionType' => 'A transfer must identify exactly one retained controller. Correct the evidence or choose a new controller.']);
                }
                $controller = $historical->first();
            } elseif ($resolutionType === 'replacement' || $previous === null) {
                $controller = $this->component('controllers');
            }
            if (in_array($resolutionType, ['replacement', 'transfer'], true)) {
                foreach (['mac_address', 'serial_number', 'controller_id'] as $field) {
                    unset($oldFacts[$field]);
                }
            }
            foreach ($facts as $field => $value) {
                $facts[$field] = $value ?? ($oldFacts[$field] ?? null);
            }
            DB::table('miners')->where('id', $minerId)->update(['model' => $facts['model'], 'updated_at' => now()]);
            DB::table('miner_identity_links')->insert(['id' => (string) Str::ulid(), 'miner_id' => $minerId, 'chassis_id' => $chassis, 'controller_id' => $controller, 'decision_id' => $id, 'facts' => json_encode($facts, JSON_THROW_ON_ERROR), 'effective_from' => now()]);
            app(MinerHistory::class)->capture($id);
        }

        return (array) DB::table('identity_decisions')->where('id', $id)->first();
    }

    private function component(string $table): string
    {
        $id = (string) Str::ulid();
        DB::table($table)->insert(['id' => $id, 'created_at' => now()]);

        return $id;
    }
}
