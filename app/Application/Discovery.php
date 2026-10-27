<?php

namespace App\Application;

use App\Domain\DiscoveryScope;
use App\Infrastructure\MinerAgent\Contract;
use App\Infrastructure\MinerAgent\Failure;
use App\Infrastructure\MinerAgent\ReplayDiscovery;
use App\Jobs\DiscoverAddress;
use App\Models\User;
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
    public function __construct(private ReplayDiscovery $backend) {}

    public function start(User $actor, string $scope, int $timeoutMs): string
    {
        Gate::forUser($actor)->authorize('discovery');
        try {
            $validated = new DiscoveryScope($scope, $timeoutMs);
        } catch (InvalidArgumentException $failure) {
            throw ValidationException::withMessages(['scope' => $failure->getMessage()]);
        }
        $id = (string) Str::ulid();
        DB::transaction(function () use ($actor, $scope, $timeoutMs, $validated, $id): void {
            app(Maintenance::class)->assertAvailable();
            if (DB::table('discovery_registry')->where('id', 1)->lockForUpdate()->first() === null) {
                throw new \RuntimeException('Discovery registry is unavailable.');
            }
            $overlap = DB::table('discovery_runs')->whereIn('state', ['pending', 'running'])->where(function ($query) use ($validated): void {
                foreach ($validated->addresses as $address) {
                    $query->orWhereJsonContains('addresses', $address);
                }
            })->lockForUpdate()->first() !== null;
            if ($overlap) {
                throw ValidationException::withMessages(['scope' => 'An overlapping discovery scan is already active.']);
            }
            DB::table('discovery_runs')->insert(['id' => $id, 'scope' => $scope, 'addresses' => json_encode($validated->addresses, JSON_THROW_ON_ERROR), 'timeout_ms' => $timeoutMs, 'state' => 'pending', 'contract_version' => Contract::VERSION, 'agent_version' => Contract::AGENT_VERSION, 'parser_version' => Contract::artifact()['parser_version'], 'requested_by' => $actor->getKey(), 'requested_at' => now()->format('Y-m-d H:i:s.v')]);
            DB::afterCommit(fn () => $this->enqueue($id));
        });

        return $id;
    }

    public function enqueue(string $id, ?string $currentJob = null): void
    {
        DB::transaction(function () use ($id, $currentJob): void {
            $run = DB::table('discovery_runs')->where('id', $id)->lockForUpdate()->first();
            if ($run === null || ! in_array($run->state, ['pending', 'running'], true)) {
                return;
            }
            $queue = Queue::connection();
            if ($queue instanceof DatabaseQueue) {
                if ($queue->getDatabase() !== DB::connection()) {
                    throw new \RuntimeException('Discovery requires the application database queue connection.');
                }
                $jobs = $queue->getDatabase()->table((string) config('queue.connections.'.config('queue.default').'.table', 'jobs'))->where('payload->discovery_run_id', $id);
                if ($currentJob !== null) {
                    $jobs->where('id', '!=', $currentJob);
                }
                if (! $jobs->exists()) {
                    Queue::push((new DiscoverAddress($id))->beforeCommit());
                }
            } else {
                DiscoverAddress::dispatch($id)->afterCommit();
            }
        });
    }

    public function cancel(User $actor, string $id): void
    {
        Gate::forUser($actor)->authorize('discovery');
        DB::transaction(function () use ($actor, $id): void {
            $run = DB::table('discovery_runs')->where('id', $id)->lockForUpdate()->first();
            abort_unless($run !== null, 404);
            if (in_array($run->state, ['pending', 'running'], true)) {
                DB::table('discovery_runs')->where('id', $id)->update(['state' => 'cancelled', 'cancelled_by' => $actor->getKey(), 'cancelled_at' => now()->format('Y-m-d H:i:s.v'), 'finished_at' => now()->format('Y-m-d H:i:s.v')]);
            }
        });
    }

    public function fail(string $id): void
    {
        DB::transaction(function () use ($id): void {
            $run = DB::table('discovery_runs')->where('id', $id)->lockForUpdate()->first();
            if ($run !== null && in_array($run->state, ['pending', 'running'], true)) {
                DB::table('discovery_runs')->where('id', $id)->update(['state' => 'failed', 'failure_code' => 'internal_error', 'finished_at' => now()->format('Y-m-d H:i:s.v')]);
            }
        });
    }

    public function advance(string $id, ?string $currentJob = null): void
    {
        DB::transaction(function () use ($id): void {
            $run = DB::table('discovery_runs')->where('id', $id)->lockForUpdate()->first();
            if ($run !== null && in_array($run->state, ['pending', 'running'], true)) {
                if ($run->contract_version !== Contract::VERSION || $run->agent_version !== Contract::AGENT_VERSION || $run->parser_version !== Contract::artifact()['parser_version']) {
                    DB::table('discovery_runs')->where('id', $id)->update(['state' => 'failed', 'failure_code' => 'incompatible_version', 'finished_at' => now()->format('Y-m-d H:i:s.v')]);

                    return;
                }
                if ($run->started_at === null) {
                    $started = now();
                    DB::table('discovery_runs')->where('id', $id)->update(['started_at' => $started->format('Y-m-d H:i:s.v'), 'deadline_at' => $started->copy()->addMilliseconds($run->timeout_ms)->format('Y-m-d H:i:s.v'), 'state' => 'running']);
                }
            }
        });
        $more = DB::transaction(function () use ($id): bool {
            $run = DB::table('discovery_runs')->where('id', $id)->lockForUpdate()->first();
            if ($run === null || ! in_array($run->state, ['pending', 'running'], true)) {
                return false;
            }
            $addresses = json_decode($run->addresses, true, flags: JSON_THROW_ON_ERROR);
            $scope = new DiscoveryScope($run->scope, $run->timeout_ms);
            if ($addresses !== $scope->addresses || $run->processed < 0 || $run->processed >= count($addresses)) {
                DB::table('discovery_runs')->where('id', $id)->update(['state' => 'failed', 'failure_code' => 'internal_error', 'finished_at' => now()->format('Y-m-d H:i:s.v')]);

                return false;
            }
            $deadline = Carbon::parse($run->deadline_at);
            if (now()->greaterThanOrEqualTo($deadline)) {
                DB::table('discovery_runs')->where('id', $id)->update(['state' => 'timed_out', 'finished_at' => now()->format('Y-m-d H:i:s.v')]);

                return false;
            }
            $address = $addresses[$run->processed];
            $correlation = (string) Str::uuid();
            $timeout = max(1, min(5000, (int) now()->diffInMilliseconds($deadline)));
            try {
                $response = $this->backend->read($address, $correlation, $timeout, fn () => false);
                if ($response !== null) {
                    $request = ['operation' => 'observation', 'correlation_id' => $correlation, 'replay_time_ms' => 366000, 'max_age_ms' => 30000];
                    $result = Contract::response(json_encode($response, JSON_THROW_ON_ERROR), $request);
                    DB::table('discovery_candidates')->insert(['id' => (string) Str::ulid(), 'run_id' => $id, 'address' => $address, 'correlation_id' => $correlation, 'observation' => Contract::canonicalJson($result['data']), 'artifact' => Contract::canonicalJson($result['artifact']), 'replay_time_ms' => $result['observed_at_ms'], 'recorded_at' => now()->format('Y-m-d H:i:s.v')]);
                }
            } catch (Failure $failure) {
                DB::table('discovery_errors')->insert(['id' => (string) Str::ulid(), 'run_id' => $id, 'address' => $address, 'correlation_id' => $correlation, 'code' => in_array($failure->getMessage(), Contract::ERRORS, true) ? $failure->getMessage() : 'malformed_result', 'recorded_at' => now()->format('Y-m-d H:i:s.v')]);
            }
            $processed = $run->processed + 1;
            $finishedAt = Carbon::now();
            $state = $finishedAt->greaterThanOrEqualTo($deadline) ? 'timed_out' : ($processed === count($addresses) ? 'completed' : 'running');
            DB::table('discovery_runs')->where('id', $id)->update(['processed' => $processed, 'state' => $state, 'finished_at' => $state === 'running' ? null : $finishedAt->format('Y-m-d H:i:s.v')]);

            return $state === 'running';
        });
        if ($more) {
            DB::afterCommit(fn () => $this->enqueue($id, $currentJob));
        }
    }
}
