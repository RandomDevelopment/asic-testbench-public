<?php

namespace Tests\Feature;

use App\Infrastructure\MinerAgent\Client;
use App\Infrastructure\MinerAgent\Failure;
use App\Infrastructure\MinerAgent\ReplayAgent;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\RequestInterface;
use Tests\TestCase;

class MinerAgentClientTest extends TestCase
{
    public function test_container_bound_client_uses_only_the_authenticated_read_contract(): void
    {
        $credential = bin2hex(random_bytes(24));
        config(['miner-agent.token' => $credential]);
        $agent = new ReplayAgent(base_path('tests/fixtures/s21/healthy-pass.json'), $credential, fn () => (int) floor(microtime(true) * 1000));
        $requests = new \stdClass;
        $requests->count = 0;
        Http::globalMiddleware(fn () => function (RequestInterface $request, array $options) use ($agent, $credential, $requests) {
            $requests->count++;
            $this->assertSame('POST', $request->getMethod());
            $this->assertSame('http://miner-agent:8081/v1/read', (string) $request->getUri());
            $this->assertSame('Bearer '.$credential, $request->getHeaderLine('Authorization'));
            $this->assertFalse($options['stream']);
            $this->assertSame(5, $options['timeout']);
            $this->assertFalse($options['allow_redirects']);
            $sink = $options['sink'];
            $sink->write($agent->handle((string) $request->getBody(), $request->getHeaderLine('Authorization')));
            $sink->rewind();

            return Create::promiseFor(new Response(200, [], $sink));
        });
        $client = app(Client::class);
        $response = $client->read('observation', 's21/healthy-pass', '12345678-1234-4234-8234-123456789abc');
        $this->assertSame('synthetic-mac-000', $response['data']['mac_address']);
        $this->assertSame(1, $requests->count);
        try {
            $client->read('pause', '192.0.2.40', '12345678-1234-4234-8234-123456789abc');
            $this->fail('Mutation dispatched');
        } catch (Failure $failure) {
            $this->assertSame('unsupported_operation', $failure->getMessage());
        }
        $this->assertSame(1, $requests->count);
    }

    public function test_transport_rejects_oversized_body_before_buffering_it(): void
    {
        config(['miner-agent.token' => str_repeat('x', 32)]);
        Http::globalMiddleware(fn () => function (RequestInterface $request, array $options) {
            $sink = $options['sink'];
            $sink->write(str_repeat(' ', 65536));
            $this->assertSame(65536, $sink->getSize());
            try {
                $sink->write('x');
                $this->fail('Oversized response buffered');
            } catch (Failure $failure) {
                $this->assertSame(65536, $sink->getSize());

                // Guzzle wraps sink exceptions. The client must still classify the result.
                throw new \RuntimeException('private transport detail', previous: $failure);
            }
        });
        try {
            app(Client::class)->read('health', null, '12345678-1234-4234-8234-123456789abc');
            $this->fail('Oversized response accepted');
        } catch (Failure $failure) {
            $this->assertSame('malformed_result', $failure->getMessage());
            $this->assertNull($failure->getPrevious());
        }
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
