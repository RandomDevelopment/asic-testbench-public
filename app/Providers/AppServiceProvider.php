<?php

namespace App\Providers;

use App\Infrastructure\MinerAgent\Client;
use App\Infrastructure\MinerAgent\Failure;
use App\Infrastructure\TestDatabaseGuard;
use App\Models\User;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(Client::class, fn () => new Client(
            function (string $body, string $authorization, int $timeoutMs): string {
                $deadline = hrtime(true) + $timeoutMs * 1000000;
                $response = Http::withHeaders(['Authorization' => $authorization])
                    ->withoutRedirecting()
                    ->connectTimeout(min(1, $timeoutMs / 1000))
                    ->timeout($timeoutMs / 1000)
                    ->withOptions(['stream' => true, 'read_timeout' => $timeoutMs / 1000])
                    ->withBody($body, 'application/json')
                    ->post('http://miner-agent:8081/v1/read');
                $stream = $response->toPsrResponse()->getBody();
                $json = '';
                try {
                    while (! $stream->eof() && strlen($json) <= 65536) {
                        if (hrtime(true) >= $deadline) {
                            throw new Failure('timeout');
                        }
                        $chunk = $stream->read(min(8192, 65537 - strlen($json)));
                        if ($chunk === '') {
                            throw new Failure('transport_error');
                        }
                        $json .= $chunk;
                    }
                } finally {
                    $stream->close();
                }

                return $json;
            },
            (string) config('miner-agent.token'),
            fn () => (int) floor(microtime(true) * 1000),
        ));
    }

    public function boot(Application $app): void
    {
        Gate::define('administrative-configuration', fn (User $user) => $user->getAttribute('administrator'));
        foreach (['operator-facts', 'workflow-approval', 'report-correction'] as $ability) {
            Gate::define($ability, fn (User $user) => $user->exists);
        }
        Gate::define('safety-mutation', fn (User $user) => false);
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
