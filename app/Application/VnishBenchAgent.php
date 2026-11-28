<?php

namespace App\Application;

use App\Domain\CanonicalJson;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

class VnishBenchAgent
{
    /** @param array<string,mixed> $command
     * @return array<string,mixed>
     */
    public function exchange(string $run, array $command): array
    {
        $token = (string) config('development.observation_token');
        if (strlen($token) < 32) {
            throw new RuntimeException('agent_unconfigured');
        }
        $began = now()->getTimestampMs();
        $body = CanonicalJson::encode($command + ['deadline_ms' => (int) floor(microtime(true) * 1000) + 25000]);
        $signature = hash_hmac('sha256', "bench-v1\n".$run."\n".$body, $token);
        $operation = ['operation' => $command['operation'], 'address' => $command['address']];
        $this->event('agent request', $run, $operation);
        $stream = Utils::streamFor('');
        $sink = FnStream::decorate($stream, ['write' => function (string $chunk) use ($stream): int {
            if ($stream->tell() + strlen($chunk) > 65536) {
                throw new RuntimeException('agent_response_too_large');
            }

            return $stream->write($chunk);
        }]);
        try {
            $response = Http::withToken($token)->withoutRedirecting()->connectTimeout(1)->timeout(26)
                ->withOptions(['proxy' => '', 'sink' => $sink])->withHeaders(['X-Testbench-Run' => $run, 'X-Testbench-Signature' => $signature])
                ->withBody($body, 'application/json')->post('http://observation-agent:8082/v1/bench');
            $reply = $response->json();
            foreach (array_slice($reply['events'] ?? [], 0, 64) as $event) {
                if (! is_array($event) || ! in_array($event['miner_action'] ?? null, ['request', 'response'], true)) {
                    continue;
                }
                $this->event('miner '.$event['miner_action'], $run, array_intersect_key($event, array_flip(['endpoint', 'method', 'http_status', 'bytes', 'elapsed_ms'])) + ['agent_at' => $event['at'] ?? null]);
            }
            $error = $reply['error'] ?? null;
            $this->event('agent response', $run, $operation + ['http_status' => $response->status(), 'bytes' => strlen($response->body()),
                'elapsed_ms' => now()->getTimestampMs() - $began, 'error_code' => $error]);
            if (! $response->successful() || ! is_array($reply['data'] ?? null) || $error !== null) {
                throw new RuntimeException(is_string($error) && preg_match('/^[a-z_]{1,48}$/D', $error) ? $error : 'agent_response_invalid');
            }

            return $reply['data'];
        } catch (Throwable $failure) {
            $this->event('agent error', $run, $operation + ['error_type' => $failure::class]);

            throw $failure instanceof RuntimeException && preg_match('/^[a-z_]{1,48}$/D', $failure->getMessage())
                ? $failure : new RuntimeException('miner_unavailable');
        } finally {
            $sink->close();
        }
    }

    /** @param array<string,mixed> $detail */
    public function event(string $action, string $run, array $detail = []): void
    {
        BenchLog::record($action, $run, $detail);
        app(ApplianceEvidence::class)->record($run, 'bench_'.str_replace(' ', '_', $action), ['utc' => now()->utc()->toIso8601String()] + $detail);
    }
}
