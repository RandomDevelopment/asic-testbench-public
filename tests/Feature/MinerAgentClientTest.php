<?php

namespace Tests\Feature;

use App\Infrastructure\MinerAgent\Client;
use App\Infrastructure\MinerAgent\Failure;
use App\Infrastructure\MinerAgent\ReplayAgent;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MinerAgentClientTest extends TestCase
{
    public function test_container_bound_client_uses_only_the_authenticated_read_contract(): void
    {
        $credential = bin2hex(random_bytes(24));
        config(['miner-agent.token' => $credential]);
        $agent = new ReplayAgent(base_path('tests/fixtures/s21/healthy-pass.json'), $credential, fn () => (int) floor(microtime(true) * 1000));
        Http::preventStrayRequests();
        Http::fake(['http://miner-agent:8081/v1/read' => function (Request $request) use ($agent) {
            return Http::response($agent->handle($request->body(), $request->header('Authorization')[0]), 200);
        }]);
        $client = app(Client::class);
        $response = $client->read('observation', 's21/healthy-pass', '12345678-1234-4234-8234-123456789abc');
        $this->assertSame('synthetic-mac-000', $response['data']['mac_address']);
        Http::assertSent(fn (Request $request) => $request->method() === 'POST' && $request->url() === 'http://miner-agent:8081/v1/read' && $request->hasHeader('Authorization', 'Bearer '.$credential));
        Http::assertSentCount(1);
        try {
            $client->read('pause', '192.0.2.40', '12345678-1234-4234-8234-123456789abc');
            $this->fail('Mutation dispatched');
        } catch (Failure $failure) {
            $this->assertSame('unsupported_operation', $failure->getMessage());
        }
        Http::assertSentCount(1);
    }

    public function test_unconfigured_authentication_fails_before_transport(): void
    {
        config(['miner-agent.token' => '']);
        Http::preventStrayRequests();
        Http::fake();
        try {
            app(Client::class)->read('health', null, '12345678-1234-4234-8234-123456789abc');
            $this->fail('Missing credential accepted');
        } catch (Failure $failure) {
            $this->assertSame('unauthenticated', $failure->getMessage());
        }
        Http::assertNothingSent();
    }
}
