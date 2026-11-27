<?php

namespace App\Providers;

use App\Http\Middleware\OperatorBenchReady;
use App\Infrastructure\MinerAgent\Client;
use App\Infrastructure\MinerAgent\Failure;
use App\Infrastructure\TestDatabaseGuard;
use App\Jobs\DiscoverAddress;
use App\Jobs\ExecuteWorkflowAction;
use App\Jobs\VerifyTerminalSafety;
use App\Models\User;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;
use RuntimeException;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(Client::class, fn () => new Client(
            function (string $body, string $authorization, int $timeoutMs): string {
                $buffer = Utils::streamFor('');
                $oversized = false;
                $sink = FnStream::decorate($buffer, ['write' => function (string $chunk) use ($buffer, &$oversized): int {
                    if ($buffer->tell() + strlen($chunk) > 65536) {
                        $oversized = true;
                        throw new Failure('malformed_result');
                    }

                    return $buffer->write($chunk);
                }]);
                try {
                    // Buffered transport keeps Guzzle's deadline active through the body.
                    $response = Http::withHeaders(['Authorization' => $authorization])
                        ->withoutRedirecting()
                        ->connectTimeout(min(1, $timeoutMs / 1000))
                        ->timeout($timeoutMs / 1000)
                        ->withOptions(['stream' => false, 'sink' => $sink, 'read_timeout' => $timeoutMs / 1000])
                        ->withBody($body, 'application/json')
                        ->post('http://miner-agent:8081/v1/read');

                    return $response->body();
                } catch (\Throwable $failure) {
                    if ($oversized) {
                        throw new Failure('malformed_result');
                    }
                    throw $failure;
                } finally {
                    $sink->close();
                }
            },
            (string) config('miner-agent.token'),
            fn () => (int) floor(microtime(true) * 1000),
        ));
    }

    public function boot(Application $app): void
    {
        Livewire::addPersistentMiddleware([OperatorBenchReady::class]);
        Queue::createPayloadUsing(function ($connection, $queue, $payload): array {
            $job = $payload['data']['command'] ?? null;

            return match (true) {
                $job instanceof DiscoverAddress => ['discovery_run_id' => $job->runId, 'discovery_lane' => $job->lane],
                $job instanceof ExecuteWorkflowAction => ['workflow_action_id' => $job->actionId, 'workflow_action_attempt' => $job->expectedAttempt],
                $job instanceof VerifyTerminalSafety => ['terminal_safety_id' => $job->workflowId, 'terminal_safety_attempt' => $job->expectedAttempt],
                default => [],
            };
        });
        Gate::define('administrative-configuration', fn (User $user) => $user->getAttribute('administrator'));
        foreach (['operator-facts', 'workflow-approval', 'report-correction', 'report-export', 'print-submit', 'discovery'] as $ability) {
            Gate::define($ability, fn (User $user) => $user->exists);
        }
        Gate::define('safety-mutation', fn (User $user) => false);
        Gate::define('replay-mutation', fn (User $user) => $user->exists);
        if ($app->environment('testing')) {
            if ($app->configurationIsCached() || config('database.default') !== 'mariadb') {
                throw new RuntimeException('Tests require uncached MariaDB configuration.');
            }
            $connection = config('database.connections.mariadb');
            TestDatabaseGuard::assertSafe($connection, (string) getenv('TEST_RUN_TOKEN'));
            config(['database.connections' => ['mariadb' => $connection]]);
        }
    }
}
