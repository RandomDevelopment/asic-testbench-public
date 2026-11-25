<?php

namespace App\Application;

use App\Domain\DiscoveryScope;
use App\Infrastructure\MinerAgent\Contract;
use App\Infrastructure\MinerAgent\Failure;
use App\Infrastructure\MinerAgent\ReplayDiscovery;
use App\Jobs\DiscoverAddress;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class Discovery
{
    public const CONCURRENCY = 4;

    private const ACTIVE = ['pending', 'running'];

    public function __construct(private ReplayDiscovery $backend) {}

    public function start(User $actor, string $scope, int $timeoutMs): string
    {
        Gate::forUser($actor)->authorize('discovery');
        try {
            $validated = new DiscoveryScope(trim($scope), $timeoutMs);
        } catch (InvalidArgumentException $failure) {
            throw ValidationException::withMessages(['scope' => $failure->getMessage()]);
        }

        return DB::transaction(function () use ($actor, $validated): string {
            $this->lockRegistry();
            $this->rejectOverlap($validated);

            return $this->createRun($actor, $validated);
        }, 3);
    }

    public function resume(User $actor, string $id): string
    {
        Gate::forUser($actor)->authorize('discovery');

        return DB::transaction(function () use ($actor, $id): string {
            $this->lockRegistry();
            $run = $this->run($id)->first();
            abort_unless($run !== null, 404);
            $scope = $this->storedScope($run);
            if ($run->state !== 'timed_out' || $scope === null || ! $this->compatible($run) || $run->processed >= $scope->count) {
                throw ValidationException::withMessages(['resume' => 'This discovery run has no compatible unchecked remainder.']);
            }
            $continuation = DB::table('discovery_runs')->where('resumed_from', $id)->value('id');
            if ($continuation !== null) {
                return $continuation;
            }
            $unchecked = $this->unchecked($run, $scope);
            if ($unchecked === []) {
                throw ValidationException::withMessages(['resume' => 'The saved discovery remainder is invalid.']);
            }
            $this->rejectOverlap($scope, 'resume');

            return $this->createRun($actor, $scope, $run, $unchecked);
        }, 3);
    }

    /** @return list<array{start: string, end: string}> */
    public function remainingRanges(object $run): array
    {
        $scope = $this->storedScope($run);
        if ($run->state !== 'timed_out' || $scope === null) {
            return [];
        }

        return array_map(fn ($range) => [
            'start' => $scope->addressAt($range['next_offset']),
            'end' => $scope->addressAt($range['end_offset'] - 1),
        ], $this->unchecked($run, $scope));
    }

    public function enqueue(string $id, ?string $currentJob = null): void
    {
        $cancelling = DB::transaction(function () use ($id, $currentJob): bool {
            $run = $this->run($id)->lockForUpdate()->first();
            if ($run === null || ! in_array($run->state, self::ACTIVE, true)) {
                return false;
            }
            if ($run->cancelled_at !== null) {
                return true;
            }
            $scope = $this->storedScope($run);
            if ($scope === null || $run->processed >= $scope->count) {
                $this->run($id)->update(['state' => 'failed', 'failure_code' => 'internal_error', 'finished_at' => $this->timestamp()]);

                return false;
            }
            $this->initializeLanes($run, $scope);
            $lanes = $this->lanes($id)->whereColumn('next_offset', '<', 'end_offset')->pluck('lane');
            $queue = Queue::connection();
            if ($queue instanceof DatabaseQueue) {
                if ($queue->getDatabase() !== DB::connection()) {
                    throw new \RuntimeException('Discovery requires the application database queue connection.');
                }
                $jobs = $queue->getDatabase()->table((string) config('queue.connections.'.config('queue.default').'.table', 'jobs'))->where('payload->discovery_run_id', $id);
                if ($currentJob !== null) {
                    $jobs->where('id', '!=', $currentJob);
                }
                $queued = $jobs->pluck('payload')->map(fn ($payload) => json_decode($payload, true)['discovery_lane'] ?? null);
                foreach ($lanes->diff($queued) as $lane) {
                    $job = (new DiscoverAddress($id, $lane))->beforeCommit();
                    Queue::push($job, queue: $job->queue);
                }
            } else {
                DiscoverAddress::dispatch($id)->afterCommit();
            }

            return false;
        }, 3);
        if ($cancelling) {
            $this->finish($id, 'cancelled');
        }
    }

    public function cancel(User $actor, string $id): void
    {
        Gate::forUser($actor)->authorize('discovery');
        DB::transaction(function () use ($actor, $id): void {
            $run = $this->run($id)->lockForUpdate()->first();
            abort_unless($run !== null, 404);
            if (in_array($run->state, self::ACTIVE, true) && $run->cancelled_at === null) {
                $this->run($id)->update(['cancelled_by' => $actor->getKey(), 'cancelled_at' => $this->timestamp()]);
            }
        }, 3);
        $this->finish($id, 'cancelled');
    }

    public function fail(string $id): void
    {
        $this->finish($id, 'failed', ['failure_code' => 'internal_error']);
    }

    public function advance(string $id, ?int $lane = null, int $limit = 1): void
    {
        $work = DB::transaction(function () use ($id): ?array {
            $run = $this->run($id)->lockForUpdate()->first();
            if ($run === null || ! in_array($run->state, self::ACTIVE, true)) {
                return null;
            }
            if ($run->cancelled_at !== null) {
                return [$run, null];
            }
            if (! $this->compatible($run)) {
                $this->run($id)->update(['state' => 'failed', 'failure_code' => 'incompatible_version', 'finished_at' => $this->timestamp()]);

                return null;
            }
            $scope = $this->storedScope($run);
            if ($scope === null || $run->processed >= $scope->count) {
                $this->run($id)->update(['state' => 'failed', 'failure_code' => 'internal_error', 'finished_at' => $this->timestamp()]);

                return null;
            }
            $this->initializeLanes($run, $scope);
            if ($run->started_at === null) {
                $started = now();
                $run->deadline_at = $started->copy()->addMilliseconds($run->timeout_ms)->format('Y-m-d H:i:s.v');
                $this->run($id)->update(['started_at' => $started->format('Y-m-d H:i:s.v'), 'deadline_at' => $run->deadline_at, 'state' => 'running']);
            }

            return [$run, $scope];
        }, 3);
        if ($work === null) {
            return;
        }
        [$run, $scope] = $work;
        if ($scope === null) {
            $this->finish($id, 'cancelled');

            return;
        }
        $deadline = Carbon::parse($run->deadline_at);
        $lane ??= $this->lanes($id)->whereColumn('next_offset', '<', 'end_offset')->orderBy('lane')->value('lane');
        $sliceEnd = hrtime(true) + 3_000_000_000;
        for ($probe = 0; $probe < $limit && hrtime(true) < $sliceEnd && now()->lessThan($deadline); $probe++) {
            if (! $this->probe($id, $lane, $scope, $deadline)) {
                break;
            }
        }
        if (now()->greaterThanOrEqualTo($deadline)) {
            $this->finish($id, 'timed_out');
        }
    }

    private function probe(string $id, ?int $lane, DiscoveryScope $scope, Carbon $deadline): bool
    {
        return DB::transaction(function () use ($id, $lane, $scope, $deadline): bool {
            $cursor = $this->lanes($id)->where('lane', $lane)->lockForUpdate()->first();
            if ($cursor === null || $cursor->next_offset < 0 || $cursor->end_offset > $scope->count || $cursor->next_offset > $cursor->end_offset) {
                throw new \RuntimeException('Invalid discovery lane.');
            }
            $run = $this->run($id)->first(['state', 'cancelled_at']);
            if ($cursor->next_offset === $cursor->end_offset || $run === null || $run->cancelled_at !== null
                || ! in_array($run->state, self::ACTIVE, true) || now()->greaterThanOrEqualTo($deadline)) {
                return false;
            }
            $address = $scope->addressAt($cursor->next_offset);
            $correlation = (string) Str::uuid();
            $timeout = max(1, min(5000, (int) now()->diffInMilliseconds($deadline)));
            $result = $error = null;
            try {
                $response = $this->backend->read($address, $correlation, $timeout, fn () => false);
                if ($response !== null) {
                    $request = ['operation' => 'observation', 'correlation_id' => $correlation, 'replay_time_ms' => 366000, 'max_age_ms' => 30000];
                    $result = Contract::response(json_encode($response, JSON_THROW_ON_ERROR), $request);
                }
            } catch (Failure $failure) {
                $error = in_array($failure->getMessage(), Contract::ERRORS, true) ? $failure->getMessage() : 'malformed_result';
            }

            // Take the run lock before writing evidence. The lane lock protects the cursor during the read.
            $current = $this->run($id)->lockForUpdate()->first(['processed', 'cancelled_at']);
            $processed = $current->processed + 1;
            $evidence = ['id' => (string) Str::ulid(), 'run_id' => $id, 'address' => $address, 'correlation_id' => $correlation, 'recorded_at' => $this->timestamp()];
            if ($result !== null) {
                DB::table('discovery_candidates')->insert($evidence + ['observation' => Contract::canonicalJson($result['data']), 'artifact' => Contract::canonicalJson($result['artifact']), 'replay_time_ms' => $result['observed_at_ms']]);
            } elseif ($error !== null) {
                DB::table('discovery_errors')->insert($evidence + ['code' => $error]);
            }
            $this->lanes($id)->where('lane', $lane)->increment('next_offset');
            $updates = ['processed' => $processed];
            if ($processed === $scope->count && $current->cancelled_at === null) {
                $finished = Carbon::now();
                $updates += ['state' => $finished->greaterThanOrEqualTo($deadline) ? 'timed_out' : 'completed', 'finished_at' => $finished->format('Y-m-d H:i:s.v')];
            }
            $this->run($id)->update($updates);

            return $cursor->next_offset + 1 < $cursor->end_offset;
        });
    }

    private function lockRegistry(): void
    {
        app(Maintenance::class)->assertAvailable();
        if (DB::table('discovery_registry')->where('id', 1)->lockForUpdate()->first() === null) {
            throw new \RuntimeException('Discovery registry is unavailable.');
        }
    }

    private function rejectOverlap(DiscoveryScope $scope, string $field = 'scope'): void
    {
        $active = DB::table('discovery_runs')->whereIn('state', self::ACTIVE)->lockForUpdate()->get();
        foreach ($active as $run) {
            if ($scope->overlaps(new DiscoveryScope($run->scope, $run->timeout_ms))) {
                throw ValidationException::withMessages([$field => 'An overlapping discovery scan is already active.']);
            }
        }
    }

    /** @param list<array{next_offset: int, end_offset: int}> $unchecked */
    private function createRun(User $actor, DiscoveryScope $scope, ?object $parent = null, array $unchecked = []): string
    {
        $id = (string) Str::ulid();
        $previouslyFound = $parent === null ? 0 : $parent->previously_found + DB::table('discovery_candidates')->where('run_id', $parent->id)->count();
        DB::table('discovery_runs')->insert([
            'id' => $id, 'scope' => $scope->input, 'addresses' => json_encode($scope->bounds(), JSON_THROW_ON_ERROR),
            'timeout_ms' => $scope->timeoutMs, 'state' => 'pending', 'processed' => $parent->processed ?? 0,
            'resumed_from' => $parent->id ?? null, 'previously_found' => $previouslyFound,
            'contract_version' => Contract::VERSION, 'agent_version' => Contract::AGENT_VERSION,
            'parser_version' => Contract::artifact()['parser_version'], 'requested_by' => $actor->getKey(), 'requested_at' => $this->timestamp(),
        ]);
        $this->insertLanes($id, $unchecked === [] ? $this->partition(0, $scope->count) : $unchecked);
        DB::afterCommit(fn () => $this->enqueue($id));

        return $id;
    }

    private function initializeLanes(object $run, DiscoveryScope $scope): void
    {
        if (! $this->lanes($run->id)->exists()) {
            $this->insertLanes($run->id, $this->partition($run->processed, $scope->count));
        }
    }

    /** @return list<array{next_offset: int, end_offset: int}> */
    private function partition(int $start, int $end): array
    {
        $size = (int) ceil(($end - $start) / self::CONCURRENCY);
        $lanes = [];
        for ($next = $start; $next < $end; $next += $size) {
            $lanes[] = ['next_offset' => $next, 'end_offset' => min($end, $next + $size)];
        }

        return $lanes;
    }

    /** @param list<array{next_offset: int, end_offset: int}> $lanes */
    private function insertLanes(string $id, array $lanes): void
    {
        foreach ($lanes as $lane => &$cursor) {
            $cursor += ['run_id' => $id, 'lane' => $lane];
        }
        DB::table('discovery_lanes')->insert($lanes);
    }

    /** @return list<array{next_offset: int, end_offset: int}> */
    private function unchecked(object $run, DiscoveryScope $scope): array
    {
        $lanes = $this->lanes($run->id)->orderBy('lane')->get();
        if ($lanes->isEmpty()) {
            return $this->partition($run->processed, $scope->count);
        }
        $unchecked = [];
        $remaining = $end = 0;
        foreach ($lanes as $lane) {
            if ($lane->next_offset < $end || $lane->next_offset > $lane->end_offset || $lane->end_offset > $scope->count) {
                return [];
            }
            if ($lane->next_offset < $lane->end_offset) {
                $unchecked[] = ['next_offset' => $lane->next_offset, 'end_offset' => $lane->end_offset];
                $remaining += $lane->end_offset - $lane->next_offset;
            }
            $end = $lane->end_offset;
        }

        return $remaining === $scope->count - $run->processed ? $unchecked : [];
    }

    private function storedScope(object $run): ?DiscoveryScope
    {
        try {
            $scope = new DiscoveryScope($run->scope, $run->timeout_ms);
        } catch (InvalidArgumentException) {
            return null;
        }
        $saved = json_decode($run->addresses, true);

        return is_array($saved) && $scope->matches($saved) && $run->processed >= 0 && $run->processed <= $scope->count ? $scope : null;
    }

    private function compatible(object $run): bool
    {
        return $run->contract_version === Contract::VERSION && $run->agent_version === Contract::AGENT_VERSION
            && $run->parser_version === Contract::artifact()['parser_version'];
    }

    /** @param array<string, mixed> $updates */
    private function finish(string $id, string $state, array $updates = []): void
    {
        DB::transaction(function () use ($id, $state, $updates): void {
            // Drain admitted probes before releasing the scope or freezing its remainder.
            $this->lanes($id)->orderBy('lane')->lockForUpdate()->get();
            $run = $this->run($id)->lockForUpdate()->first();
            if ($run !== null && in_array($run->state, self::ACTIVE, true)) {
                if ($run->cancelled_at !== null) {
                    $updates = [];
                    $state = 'cancelled';
                }
                $this->run($id)->update($updates + ['state' => $state, 'finished_at' => $this->timestamp()]);
            }
        }, 3);
    }

    private function run(string $id): Builder
    {
        return DB::table('discovery_runs')->where('id', $id);
    }

    private function lanes(string $id): Builder
    {
        return DB::table('discovery_lanes')->where('run_id', $id);
    }

    private function timestamp(): string
    {
        return now()->format('Y-m-d H:i:s.v');
    }
}
