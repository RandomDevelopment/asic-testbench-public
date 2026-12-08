<?php

namespace App\Application;

use App\Domain\CanonicalJson;
use App\Domain\DiscoveryScope;
use App\Infrastructure\MinerAgent\MinerDiscovery;
use App\Infrastructure\MinerAgent\VnishReadback;
use App\Jobs\ScanBenchNetwork;
use App\Models\User;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use RuntimeException;
use stdClass;
use Throwable;

/** @phpstan-type ScanStatus array{run: string, at: ?int, deadline: ?int, miners: array<string, array<string, mixed>>, error: ?string} */
final class BenchDiscovery
{
    private const string UNAVAILABLE = 'The observation agent did not complete the scan. Check Appliance status or try again.';

    private const array ERRORS = [
        'network_unreachable' => 'The observation agent cannot reach the reviewed network. Check the bridged adapter or VLAN and the appliance routing.',
        'destination_denied' => 'The agent denied the reviewed range. Check the configured bench networks and site exclusions in Settings → Miner network.',
        'timeout' => 'The scan timed out. Try a smaller range or check the appliance network connection.',
        'network_not_connected' => 'The appliance has no connected IPv4 subnet covering the reviewed range. Check the bridged adapter or VLAN in the appliance network settings.',
        'network_status_unavailable' => 'The appliance network status is unavailable. Check the appliance console and its network connection.',
        'container_subnet_overlap' => 'The reviewed range overlaps an internal Docker network. Check the appliance network configuration.',
        'no_admitted_addresses' => 'The range has no eligible addresses. Check the reviewed network and agent exclusions in Settings → Miner network.',
        'range_too_large' => 'Review a range of 1,024 IPv4 addresses or fewer in Settings → Miner network.',
        'scan_timeout' => 'The scan timed out. Try a smaller range or check the appliance network connection.',
    ];

    public function disabled(?string $scope): ?string
    {
        return match (true) {
            ! config('development.live_enabled') => 'Live reads are off. Set TESTBENCH_LIVE_ENABLED=true and restart the application services to enable discovery.',
            $scope === null => 'Save a reviewed range in Settings → Miner network to enable discovery.',
            strlen((string) config('development.observation_token')) < 32 => 'Configure the observation agent token to enable discovery.',
            default => null,
        };
    }

    /** @return ScanStatus|null */
    public function latest(stdClass $control): ?array
    {
        $scan = Cache::get($this->key($control));
        if (($scan['deadline'] ?? null) !== null && $scan['deadline'] <= now()->timestamp) {
            return $this->result($scan['run'], [], 'The discovery worker did not finish in time. Check Appliance status or try again.', $scan['at']);
        }

        return $scan;
    }

    /** @return array<string, mixed>|null */
    public function selectedMiner(stdClass $control, string $address, ?string $run = null): ?array
    {
        $scan = $this->disabled($control->miner_scope) === null ? $this->latest($control) : null;
        if ($scan === null || ($run !== null && ($scan['deadline'] !== null || $scan['run'] !== $run))
            || ! ($scan['miners'][$address]['reachable'] ?? false)) {
            return null;
        }

        $miner = $scan['miners'][$address];
        if (! isset($miner['mac']) && ! isset($miner['serial'])) {
            return null;
        }

        return $miner + ['run' => $scan['run']];
    }

    /** @param array{address:string,mac:?string,serial:?string}|null $selection
     * @return array<string,mixed>|null
     */
    public function currentSelection(stdClass $control, string $address, ?array $selection): ?array
    {
        if ($selection === null || $selection['address'] !== $address) {
            return null;
        }
        $miner = $this->selectedMiner($control, $address);
        if ($miner === null || ($miner['mac'] ?? null) !== $selection['mac'] || ($miner['serial'] ?? null) !== $selection['serial']) {
            return null;
        }

        return $miner;
    }

    public function requestScan(User $actor, stdClass $control, bool $force): void
    {
        Gate::forUser($actor)->authorize('discovery');
        if ($this->disabled($control->miner_scope) !== null) {
            return;
        }
        Cache::lock('bench-discovery-state', 5)->get(function () use ($actor, $control, $force): void {
            $key = $this->key($control);
            $previous = $this->latest($control);
            $at = now()->timestamp;
            if (($previous['deadline'] ?? null) !== null || (! $force && ($previous['at'] ?? 0) > $at - 110)) {
                return;
            }
            $run = (string) Str::ulid();
            Cache::put($key, ['run' => $run, 'at' => $previous['at'] ?? null, 'deadline' => $at + 60,
                'miners' => $previous['miners'] ?? [], 'error' => null], now()->addMinutes(10));
            BenchLog::record($force ? 'rescan requested' : 'discovery requested', $run, ['operator_id' => $actor->getKey(), 'scope' => $control->miner_scope]);
            try {
                Queue::connection('database')->pushOn('discovery', new ScanBenchNetwork($key, $run));
            } catch (Throwable $failure) {
                BenchLog::record('discovery dispatch failed', $run, ['error_type' => $failure::class]);
                Cache::put($key, $this->result($run, [], 'Could not queue the discovery scan. Check Appliance status or try again.', $previous['at'] ?? null), now()->addMinutes(10));
            }
        });
    }

    public function perform(stdClass $control, string $key, string $run): void
    {
        $previous = $this->latest($control);
        if ($key !== $this->key($control) || $this->disabled($control->miner_scope) !== null
            || ($previous['run'] ?? null) !== $run || ($previous['deadline'] ?? 0) < now()->timestamp + 24) {
            return;
        }
        $started = hrtime(true);
        $miners = [];
        $error = null;
        $lock = Cache::lock('bench-discovery-probes', 30);
        if (! $lock->get()) {
            $error = 'Another discovery scan is still running. Try again when it finishes.';
        } else {
            try {
                $scope = new DiscoveryScope($control->miner_scope, 1000);
                $miners = $this->exchange($run, $scope);
                $macs = array_column($miners, 'mac');
                foreach ($previous['miners'] as $address => $miner) {
                    if ($miner['reachable'] && ! isset($miners[$address]) && ($miner['mac'] === null || ! in_array($miner['mac'], $macs, true))) {
                        $miners[$address] = array_replace($miner, ['reachable' => false]);
                    }
                }
                uksort($miners, static fn (string $first, string $second): int => ip2long($first) <=> ip2long($second));
            } catch (Throwable $failure) {
                $error = self::ERRORS[$failure->getMessage()] ?? self::UNAVAILABLE;
                BenchLog::record('discovery failed', $run, ['error_code' => array_key_exists($failure->getMessage(), self::ERRORS) ? $failure->getMessage() : 'agent_failed']);
            } finally {
                $lock->release();
            }
        }
        Cache::lock('bench-discovery-state', 5)->block(2, function () use ($control, $key, $run, $miners, $error): void {
            $current = $this->latest($control);
            if (($current['run'] ?? null) === $run && ($current['deadline'] ?? null) !== null) {
                Cache::put($key, $this->result($run, $miners, $error, now()->timestamp), now()->addMinutes(10));
            }
        });
        BenchLog::record('discovery finished', $run, ['matches' => count(array_filter($miners, static fn (array $miner): bool => $miner['reachable'])),
            'failed' => $error !== null, 'elapsed_ms' => intdiv(hrtime(true) - $started, 1000000)]);
    }

    /** @param array<string, array<string, mixed>> $miners
     * @return ScanStatus
     */
    private function result(string $run, array $miners, ?string $error, ?int $at): array
    {
        return ['run' => $run, 'at' => $at, 'deadline' => null, 'miners' => $miners, 'error' => $error];
    }

    /** @return array<string, array<string, mixed>> */
    private function exchange(string $run, DiscoveryScope $scope): array
    {
        if ($scope->count > MinerDiscovery::MAX_ADDRESSES) {
            throw new RuntimeException('range_too_large');
        }
        $body = CanonicalJson::encode(['scope' => $scope->input]);
        $token = (string) config('development.observation_token');
        $stream = Utils::streamFor('');
        $sink = FnStream::decorate($stream, ['write' => static function (string $chunk) use ($stream): int {
            if ($stream->tell() + strlen($chunk) > 4194304) {
                throw new RuntimeException;
            }

            return $stream->write($chunk);
        }]);
        try {
            $response = Http::withToken($token)->withoutRedirecting()->connectTimeout(1)->timeout(21)
                ->withOptions(['proxy' => '', 'sink' => $sink])
                ->withHeaders(['X-Testbench-Run' => $run, 'X-Testbench-Signature' => hash_hmac('sha256', "discover-v1\n".$run."\n".$body, $token)])
                ->withBody($body, 'application/json')->post('http://observation-agent:8082/v1/discover');
            $result = $response->json();
            $rows = $result['miners'] ?? null;
            $error = $result['error'] ?? null;
            if (! $response->successful() || ! is_array($rows) || ! array_is_list($rows) || count($rows) > $scope->count || $error !== null) {
                throw new RuntimeException(is_string($error) && isset(self::ERRORS[$error]) ? $error : 'invalid_agent_response');
            }
            if (($result['mode'] ?? null) !== 'live' || ! is_bool($result['truncated'] ?? null)) {
                throw new RuntimeException('invalid_agent_response');
            }
            if ($result['truncated']) {
                throw new RuntimeException('scan_timeout');
            }
            $miners = [];
            foreach ($rows as $row) {
                $address = $row['address'] ?? null;
                if (($row['reachable'] ?? null) !== true || ! is_string($address) || filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false
                    || ! $scope->overlaps(new DiscoveryScope($address, 1000))) {
                    throw new RuntimeException('invalid_agent_response');
                }
                $miner = ['address' => $address, 'reachable' => true];
                foreach (['mac', 'model', 'firmware', 'version', 'hostname'] as $field) {
                    $value = $row[$field] ?? null;
                    $miner[$field] = is_string($value) && strlen($value) <= 80 ? $value : null;
                }
                if (($row['firmware_family'] ?? null) === 'stock') {
                    $miner['firmware'] = 'Stock';
                }
                $miner['serial'] = VnishReadback::serial($row['serial'] ?? null);
                if ($miner['mac'] !== null) {
                    $miner['mac'] = strtoupper($miner['mac']);
                }
                if ($miner['model'] === null || $miner['firmware'] === null || isset($miners[$address])) {
                    throw new RuntimeException('invalid_agent_response');
                }
                $miners[$address] = $miner;
            }

            return $miners;
        } finally {
            $sink->close();
        }
    }

    private function key(stdClass $control): string
    {
        return 'bench-discovery:'.hash('sha256', $control->settings_revision.'|'.$control->miner_scope);
    }
}
