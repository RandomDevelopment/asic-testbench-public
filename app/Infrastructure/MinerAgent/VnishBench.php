<?php

namespace App\Infrastructure\MinerAgent;

use App\Domain\CanonicalJson;
use App\Domain\DestinationAdmission;
use App\Domain\DestinationPolicy;
use App\Domain\DestinationPurpose;
use Closure;
use RuntimeException;

final class VnishBench
{
    private const WRITES = ['pools', 'sensors', 'restart', 'reboot', 'resume', 'pause'];

    public function __construct(private Closure $log, private ?Closure $transport = null) {}

    /** @param array<string,mixed> $command
     * @return array<string,mixed>
     */
    public function execute(array $command, string $password): array
    {
        $address = $command['address'] ?? null;
        $operation = $command['operation'] ?? null;
        $deadline = $command['deadline_ms'] ?? null;
        if (! is_string($address) || filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false ||
            ! is_int($deadline) || $deadline <= self::clock() || $deadline > self::clock() + 30000 ||
            ! in_array($operation, ['identify', 'sample', 'prepared', ...self::WRITES], true)) {
            throw new RuntimeException('invalid_command');
        }
        $read = fn (string $endpoint, ?string $token = null) => $this->request($address, $deadline, $endpoint, token: $token);
        try {
            $info = $read('info');
        } catch (RuntimeException $failure) {
            if ($operation !== 'identify' || ! in_array($failure->getMessage(), ['miner_request_rejected', 'miner_unavailable'], true) || $this->transport !== null) {
                throw $failure;
            }

            $other = $this->identifyOtherFirmware($address, $deadline);
            if ($other['family'] === null && $failure->getMessage() === 'miner_unavailable') {
                throw $failure;
            }

            return ['identity' => $other];
        }
        // Public /info can establish an unsupported model without an unlock.
        if (! $this->isCandidate($info)) {
            if ($operation !== 'identify') {
                throw new RuntimeException('identity_changed');
            }

            return ['identity' => VnishReadback::identity($address, $info, [])];
        }
        $identity = VnishReadback::identity($address, $info, $read('model'));
        if ($operation === 'identify') {
            return ['identity' => $identity];
        }
        if (CanonicalJson::encode($command['identity'] ?? null) !== CanonicalJson::encode($identity)) {
            throw new RuntimeException('identity_changed');
        }

        $pools = $this->pools($command['pools'] ?? [], $identity['mac'], $operation === 'pools' || $operation === 'prepared');
        $unlock = function () use ($address, $deadline, $password): string {
            if ($password === '') {
                throw new RuntimeException('agent_unconfigured');
            }
            $token = $this->request($address, $deadline, 'unlock', ['pw' => $password])['token'] ?? null;
            if (! is_string($token) || ! preg_match('~^[A-Za-z0-9._\~+/-]{1,2048}={0,2}$~D', $token)) {
                throw new RuntimeException('authentication_failed');
            }

            return $token;
        };
        $summary = function (bool $chips = false, ?string $token = null) use ($read, $info, $identity, $pools, $address, $deadline): array {
            $data = $read('summary', $token);
            $status = $read('status');
            if ($chips) {
                try {
                    $data['board_details'] = $read('boards');
                } catch (RuntimeException|\JsonException) {
                    // Some supported miners do not expose per-chip counts.
                }
            }

            $sample = VnishReadback::sample($data, $status, $info, $identity, $pools);
            if (($data['miner'] ?? null) === null && $sample['reported_state'] === 'stopped' && $this->transport === null) {
                try {
                    $fallback = (new S21Observation)->readHashrate($address, min($deadline, self::clock() + 3000),
                        fn ($action, $fields) => ($this->log)($action === 'error' ? 'response' : $action,
                            ['method' => 'TCP', 'endpoint' => 'cgminer:4028/summary'] + array_intersect_key($fields, array_flip(['bytes', 'elapsed_ms', 'error_type', 'error_code']))));
                    $sample['hashrate_ths'] = $fallback;
                    $sample['summary_state'] = $fallback === 0.0 ? 'stopped' : null;
                } catch (\Throwable) {
                    // Missing zero-hash evidence must leave stop verification unresolved.
                }
            }

            return $sample;
        };
        $requireSame = function () use ($read, $address, $identity): void {
            if (CanonicalJson::encode(VnishReadback::identity($address, $read('info'), $read('model'))) !== CanonicalJson::encode($identity)) {
                throw new RuntimeException('identity_changed');
            }
        };
        if ($operation === 'sample') {
            // VNish 1.3.6 masks pool usernames as ***** on unauthenticated /api/v1/summary.
            $sample = $summary($pools !== [], $pools !== [] ? $unlock() : null);
            if ($sample['reported_state'] === 'failure' && $sample['faults'] === [] && is_int($command['resume_at'] ?? null) && $this->transport === null) {
                $sample['faults'] = $this->minerLogFaults($address, $deadline, $command['resume_at']);
            }
            $requireSame();

            return ['sample' => $sample];
        }
        if (! is_int($command['mac_fence'] ?? null) || $command['mac_fence'] < 1 || ! is_int($command['slot_fence'] ?? null) ||
            $command['slot_fence'] < 1 || ! is_string($command['slot'] ?? null) || ! preg_match('/^[0-7][0-9A-HJKMNP-TV-Z]{25}$/D', $command['slot']) ||
            ! is_int($command['actor'] ?? null) || $command['actor'] < 1) {
            throw new RuntimeException('invalid_fences');
        }
        $token = $unlock();
        $settings = fn () => $this->request($address, $deadline, 'settings', token: $token);
        $write = function (string $endpoint, array $body = []) use ($address, $deadline, $token, $requireSame): array {
            $requireSame();

            return $this->request($address, $deadline, $endpoint, $body, $token, true);
        };
        $verifyPools = function (array $saved) use ($pools): void {
            if (! array_is_list($saved) || count($saved) !== 3) {
                throw new RuntimeException('pool_readback_mismatch');
            }
            foreach ($pools as $i => $pool) {
                if (VnishReadback::poolUrl($saved[$i]['url'] ?? null) !== VnishReadback::poolUrl($pool['url']) ||
                    ($saved[$i]['user'] ?? null) !== $pool['user']) {
                    throw new RuntimeException('pool_readback_mismatch');
                }
            }
        };

        if ($operation === 'pools') {
            if (count($pools) !== 3) {
                throw new RuntimeException('incomplete_pool_configuration');
            }
            $ordered = array_map(fn (int $i, array $pool) => $pool + ['order' => $i, 'id' => $i], array_keys($pools), $pools);
            $result = $write('settings', ['miner' => ['pools' => $ordered]]);
            $verifyPools($settings()['miner']['pools'] ?? []);
            $requireSame();

            return ['apply' => $this->apply($result)];
        }
        if ($operation === 'sensors' || $operation === 'prepared') {
            $saved = $settings();
            if ($operation === 'prepared') {
                $verifyPools($saved['miner']['pools'] ?? []);
            }
            if (! in_array($identity['version'], ['1.3.3', '1.3.6'], true)) {
                $requireSame();

                return ['apply' => null, 'misc_digest' => null];
            }
            $misc = $saved['miner']['misc'] ?? [];
            if (! is_array($misc) || ! is_bool($misc['ignore_broken_sensors'] ?? null)) {
                throw new RuntimeException('sensor_setting_unavailable');
            }
            $old = $misc['ignore_broken_sensors'];
            $misc['ignore_broken_sensors'] = true;
            $digest = hash('sha256', CanonicalJson::encode($misc));
            if ($operation === 'prepared') {
                if (! $old || $digest !== ($command['misc_digest'] ?? null)) {
                    throw new RuntimeException('sensor_readback_mismatch');
                }
                $requireSame();

                return ['apply' => null, 'misc_digest' => $digest];
            }
            if ($old) {
                $requireSame();

                return ['apply' => null, 'misc_digest' => $digest];
            }
            $result = $write('settings', ['miner' => ['misc' => $misc]]);
            $requireSame();

            return ['apply' => $this->apply($result), 'misc_digest' => $digest];
        }
        if ($operation === 'resume' || $operation === 'pause') {
            if ($operation === 'resume') {
                $before = $summary(false, $token);
                if ($before['reported_state'] === 'mining' && $before['summary_state'] === 'mining') {
                    $requireSame();

                    return ['already' => true, 'sample' => $before];
                }
            }
            // A telemetry failure is a reason to stop, so it cannot gate a verified target's stop command.
            $write($operation === 'resume' ? 'mining/start' : 'mining/stop');
            $after = $summary(false, $token);
            $requireSame();

            return ['already' => false, 'sample' => $after];
        }
        $write($operation === 'reboot' ? 'system/reboot' : 'mining/restart');

        return ['acknowledged' => true];
    }

    /** @return array<string,mixed> */
    private function identifyOtherFirmware(string $address, int $deadline): array
    {
        $identity = ['address' => $address, 'supported' => false, 'label' => null, 'family' => null, 'brand' => null, 'version' => null];
        foreach ([
            ['/cgi-bin/get_system_info.cgi', 'Bitmain stock', 80, null],
            ['/api/v1/version/', 'Braiins OS', 80, null],
            ['/api', 'LuxOS', 8080, ['command' => 'version']],
        ] as [$endpoint, $family, $port, $body]) {
            try {
                $data = $this->request($address, $deadline, $endpoint, $body, port: $port);
            } catch (RuntimeException|\JsonException) {
                continue;
            }
            $model = VnishReadback::identifier($data['minertype'] ?? $data['model'] ?? $data['VERSION'][0]['Type'] ?? null);
            $version = match ($family) {
                'Bitmain stock' => VnishReadback::identifier($data['system_kernel_version'] ?? $data['system_filesystem_version'] ?? null),
                'Braiins OS' => VnishReadback::identifier($data['firmware_version'] ?? $data['version'] ?? $data['bos']['version'] ?? null),
                'LuxOS' => strcasecmp((string) ($data['VERSION'][0]['Description'] ?? ''), 'LuxOS') === 0
                    ? VnishReadback::identifier($data['VERSION'][0]['LUXOS'] ?? $data['VERSION'][0]['CGMiner'] ?? null) : null,
            };
            if ($model !== null || $version !== null) {
                return array_replace($identity, ['label' => $model, 'family' => $family, 'version' => $version]);
            }
        }

        return $identity;
    }

    /** @param array<string,mixed> $sample */
    public static function stopped(array $sample): bool
    {
        return $sample['reported_state'] === 'stopped' && $sample['summary_state'] === 'stopped' &&
            $sample['hashrate_ths'] !== null && (float) $sample['hashrate_ths'] === 0.0 &&
            ($sample['power_w'] === null || (float) $sample['power_w'] === 0.0) &&
            array_all($sample['boards'], fn (array $board) => ! $board['active'] && ($board['hashrate_ths'] === null || (float) $board['hashrate_ths'] === 0.0));
    }

    /** @param array<string,mixed> $info */
    private function isCandidate(array $info): bool
    {
        return strtolower((string) ($info['fw_name'] ?? '')) === 'vnish' &&
            strtolower((string) ($info['build_name'] ?? '')) === 'megaminer' &&
            VnishReadback::model($info['model'] ?? null) !== null;
    }

    /** @return list<array{url:string,user:string,pass:string}> */
    private function pools(mixed $configuration, string $mac, bool $withSecrets): array
    {
        if (! is_array($configuration) || ! array_is_list($configuration) || ! in_array(count($configuration), [0, 3], true)) {
            throw new RuntimeException('invalid_pool_configuration');
        }
        $pools = [];
        $suffix = str_replace(':', '', $mac);
        foreach ($configuration as $pool) {
            $url = VnishReadback::poolUrl($pool['url'] ?? null);
            $user = $pool['user'] ?? null;
            $ref = $pool['secret_reference'] ?? null;
            if ($url === null || ! is_string($user) || ! preg_match('/^[A-Za-z0-9._-]{12,128}$/D', $user) || ! str_ends_with($user, $suffix) ||
                ($ref !== null && (! is_string($ref) || ! preg_match('/^pool:[A-Za-z0-9._-]{1,100}$/D', $ref)))) {
                throw new RuntimeException('invalid_pool_configuration');
            }
            $secrets = $withSecrets && $ref !== null ? json_decode((string) getenv('VNISH_POOL_SECRETS'), true) : [];
            $secret = $ref === null || ! $withSecrets ? 'x' : ($secrets[$ref] ?? null);
            if (! is_string($secret) || $secret === '' || strlen($secret) > 255) {
                throw new RuntimeException('pool_credential_unavailable');
            }
            $pools[] = ['url' => str_starts_with($url, 'stratum+tcp://') ? substr($url, 14) : $url, 'user' => $user, 'pass' => $secret];
        }

        return $pools;
    }

    /** @param array<string,mixed> $response */
    private function apply(array $response): ?string
    {
        if (! is_bool($response['restart_required'] ?? null) || ! is_bool($response['reboot_required'] ?? null)) {
            throw new RuntimeException('settings_acknowledgement_invalid');
        }

        return $response['reboot_required'] ? 'reboot' : ($response['restart_required'] ? 'restart' : null);
    }

    /** @param array<string,mixed>|null $body
     * @return array<string,mixed>
     */
    private function request(string $address, int $deadline, string $endpoint, ?array $body = null, ?string $token = null, bool $write = false, int $port = 80): array
    {
        $method = $body === null ? 'GET' : 'POST';
        $started = self::clock();
        $path = str_starts_with($endpoint, '/') ? $endpoint : '/api/v1/'.$endpoint;
        $operation = ['method' => $method, 'endpoint' => $path];
        ($this->log)('request', $operation);
        $status = 0;
        $bytes = 0;
        try {
            if ($this->transport !== null) {
                return ($this->transport)($endpoint, $body, $token);
            }
            $purpose = $write ? DestinationPurpose::MinerMutation : DestinationPurpose::MinerRead;
            $url = 'http://'.$address.':'.$port.$path;
            $admission = $this->admission($address, $path, $purpose, $started, $deadline, $port);
            $curl = curl_init($url);
            $response = '';
            $remaining = $admission->remainingMs(self::clock());
            $headers = $token === null ? [] : ['Authorization: Bearer '.$token];
            if ($body !== null) {
                $headers[] = 'Content-Type: application/json';
                curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode((object) $body, JSON_THROW_ON_ERROR));
            }
            curl_setopt_array($curl, [
                CURLOPT_PROXY => '', CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS_STR => 'http',
                CURLOPT_CONNECTTIMEOUT_MS => min(1000, $remaining), CURLOPT_TIMEOUT_MS => $remaining,
                CURLOPT_HTTPHEADER => $headers, CURLOPT_WRITEFUNCTION => static function (\CurlHandle $curl, string $chunk) use (&$response, $admission): int {
                    if (strlen($response) + strlen($chunk) > $admission->maxResponseBytes) {
                        return 0;
                    }
                    $response .= $chunk;

                    return strlen($chunk);
                },
            ]);
            $success = curl_exec($curl);
            $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            $bytes = strlen($response);
            if ($success === false) {
                throw new RuntimeException('miner_unavailable');
            }
            $admission->assertPeer(curl_getinfo($curl, CURLINFO_PRIMARY_IP), curl_getinfo($curl, CURLINFO_PRIMARY_PORT), self::clock());
            if ($status < 200 || $status >= 300) {
                throw new RuntimeException($endpoint === 'unlock' ? 'authentication_failed' : 'miner_request_rejected');
            }
            $admission->assertResponse($status, $bytes, self::clock());
            if ($write && $response === '') {
                return [];
            }
            $result = CanonicalJson::decode($response);
            if (! is_array($result)) {
                throw new RuntimeException('miner_response_invalid');
            }

            return $result;
        } finally {
            ($this->log)('response', $operation + ['http_status' => $status, 'bytes' => $bytes, 'elapsed_ms' => self::clock() - $started]);
        }
    }

    /** @return list<string> */
    private function minerLogFaults(string $address, int $deadline, int $resumeAt): array
    {
        $path = '/api/v1/logs-ws/miner';
        $started = self::clock();
        ($this->log)('request', ['method' => 'GET', 'endpoint' => $path]);
        $body = '';
        $status = 0;
        try {
            $admission = $this->admission($address, $path, DestinationPurpose::MinerRead, $started, $deadline);
            $curl = curl_init('ws://'.$address.':80'.$path);
            curl_setopt_array($curl, [
                CURLOPT_PROXY => '', CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS_STR => 'ws',
                CURLOPT_CONNECTTIMEOUT_MS => 700, CURLOPT_TIMEOUT_MS => min(1800, $admission->remainingMs(self::clock())),
                CURLOPT_WRITEFUNCTION => static function (\CurlHandle $curl, string $chunk) use (&$body): int {
                    if (strlen($body) + strlen($chunk) > 131072) {
                        return 0;
                    }
                    $body .= $chunk."\n";

                    return strlen($chunk);
                },
            ]);
            curl_exec($curl);
            $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            if ($status !== 101 || $body === '') {
                return [];
            }
            $admission->assertPeer(curl_getinfo($curl, CURLINFO_PRIMARY_IP), curl_getinfo($curl, CURLINFO_PRIMARY_PORT), self::clock());

            return VnishReadback::logFaults($body, $resumeAt, time());
        } catch (\Throwable) {
            return [];
        } finally {
            ($this->log)('response', ['method' => 'GET', 'endpoint' => $path, 'http_status' => $status, 'bytes' => strlen($body), 'elapsed_ms' => self::clock() - $started]);
        }
    }

    private function admission(string $address, string $path, DestinationPurpose $purpose, int $now, int $deadline, int $port = 80): DestinationAdmission
    {
        $network = (string) getenv('VNISH_BENCH_NETWORK');
        $excluded = array_values(array_filter(array_map('trim', explode(',', (string) getenv('VNISH_BENCH_DENIED_NETWORKS')))));
        if ($network === '' || $excluded === []) {
            throw new RuntimeException('agent_network_unconfigured');
        }

        return (new DestinationPolicy([['purpose' => $purpose, 'host' => $address, 'networks' => [$network],
            'scheme' => 'http', 'port' => $port, 'timeout_ms' => 3500, 'max_response_bytes' => 262144]], $excluded))
            ->admit($purpose, 'http://'.$address.':'.$port.$path, [$address], $now, $deadline);
    }

    private static function clock(): int
    {
        return (int) floor(microtime(true) * 1000);
    }
}
