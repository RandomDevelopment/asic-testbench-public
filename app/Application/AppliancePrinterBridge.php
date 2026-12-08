<?php

namespace App\Application;

use App\Domain\DestinationPolicy;
use App\Domain\DestinationPurpose;
use App\Infrastructure\Printing\DirectIpp;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use stdClass;
use Throwable;

class AppliancePrinterBridge
{
    private const int MAX_BYTES = 4096;

    private const int MAX_STATUS_BYTES = 32768;

    private const int MAX_QUEUES = 16;

    public function available(): bool
    {
        $path = $this->queuePath();

        return config('development.appliance_mode') === true
            && $path !== ''
            && is_file($path)
            && ! is_link($path)
            && is_writable($path);
    }

    /** @return array{state: string, queue: ?string, target_uri: ?string, queues: array<int|string, array{state: string, target_uri: ?string, error: ?string}>, updated_at: ?int, error: ?string} */
    public function status(): array
    {
        $empty = [
            'state' => 'unconfigured',
            'queue' => null,
            'target_uri' => null,
            'queues' => [],
            'updated_at' => null,
            'error' => null,
        ];
        if (! $this->available()) {
            return $empty;
        }
        $queuedMap = $this->extractQueuedMap($this->readJsonObject($this->queuePath()));
        $status = $this->readJsonObject((string) config('appliance.printer_bridge_status', ''), self::MAX_STATUS_BYTES);
        $statusQueues = $this->extractStatusQueues($status);
        $topState = $status !== null && is_string($status->state ?? null) ? $status->state : 'unconfigured';
        $topError = $status !== null && is_string($status->error ?? null) ? $status->error : null;
        $updatedAt = $status !== null && is_int($status->updated_at ?? null) ? $status->updated_at : null;

        if ($queuedMap === []) {
            if ($topState === 'error') {
                return [
                    'state' => 'error',
                    'queue' => null,
                    'target_uri' => null,
                    'queues' => $statusQueues,
                    'updated_at' => $updatedAt,
                    'error' => $topError,
                ];
            }

            return $empty;
        }

        $queues = [];
        $hasError = false;
        $hasPending = false;
        $policyPending = $topState === 'pending_policy';
        $firstError = $topState === 'error' ? $topError : null;
        if ($topState === 'error' && $statusQueues === []) {
            $hasError = true;
        }

        foreach ($queuedMap as $rawQueue => $targetUri) {
            $queue = (string) $rawQueue;
            $host = $statusQueues[$queue] ?? null;
            if ($host !== null && $host['target_uri'] === $targetUri && $host['state'] === 'ready') {
                $queues[$queue] = $host;
            } elseif ($host !== null && ($host['state'] === 'error' || ($host['target_uri'] !== null && $host['target_uri'] !== $targetUri))) {
                $entryError = $host['error'] ?? ($host['target_uri'] !== $targetUri ? 'immutable_queue_target_conflict' : $topError);
                $queues[$queue] = ['state' => 'error', 'target_uri' => $targetUri, 'error' => $entryError];
                $hasError = true;
                $firstError ??= $entryError;
            } elseif ($topState === 'error' && $statusQueues === []) {
                $queues[$queue] = ['state' => 'error', 'target_uri' => $targetUri, 'error' => $topError];
            } else {
                $queues[$queue] = ['state' => $policyPending ? 'pending_policy' : 'pending', 'target_uri' => $targetUri, 'error' => null];
                $hasPending = true;
            }
        }

        $primaryQueue = (string) (array_key_exists('HP_DeskJet_2700', $queues) ? 'HP_DeskJet_2700' : array_key_first($queues));
        $state = $hasError ? 'error' : ($hasPending ? ($policyPending ? 'pending_policy' : 'pending') : 'ready');

        return [
            'state' => $state,
            'queue' => $primaryQueue,
            'target_uri' => $queues[$primaryQueue]['target_uri'] ?? null,
            'queues' => $queues,
            'updated_at' => $hasPending && ! $policyPending ? null : $updatedAt,
            'error' => $hasError ? $firstError : null,
        ];
    }

    public function stagesDiscoveredUri(string $uri): bool
    {
        $host = parse_url($uri, PHP_URL_HOST);

        return $this->available()
            && filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
            && $host !== config('appliance.printer_bridge_gateway');
    }

    public function stageDiscovered(User $actor, string $displayName, string $targetUri): string
    {
        $queue = 'lan_'.substr(hash('sha256', $targetUri), 0, 60);

        return $this->configure($actor, $displayName, $queue, $targetUri, stage: true);
    }

    public function configure(User $actor, string $displayName, string $queue, string $targetUri, bool $stage = false): string
    {
        Gate::forUser($actor)->authorize('administrative-configuration');
        abort_unless($this->available(), 404);
        if (! $stage && ! DirectIpp::enabled()) {
            throw ValidationException::withMessages(['bridgeTargetUri' => 'Live printing and reviewed network exclusions must be enabled before configuring the CUPS bridge.']);
        }

        $validated = Validator::make([
            'bridgeName' => trim($displayName),
            'bridgeQueue' => trim($queue),
            'bridgeTargetUri' => trim($targetUri),
        ], [
            'bridgeName' => 'required|string|max:255',
            'bridgeQueue' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{1,64}$/D'],
            'bridgeTargetUri' => 'required|string|max:1024',
        ])->validate();

        $this->validateTargetUri($validated['bridgeTargetUri']);

        $queueName = $validated['bridgeQueue'];
        $cleanTarget = $validated['bridgeTargetUri'];
        $gateway = (string) config('appliance.printer_bridge_gateway', '172.30.88.1');
        $cupsUri = 'ipp://'.$gateway.':631/printers/'.$queueName;

        return DB::transaction(fn (): string => $this->withQueueLock(function (array $queues) use ($actor, $validated, $queueName, $cleanTarget, $cupsUri): array {
            $statusQueues = $this->extractStatusQueues($this->readJsonObject((string) config('appliance.printer_bridge_status', ''), self::MAX_STATUS_BYTES));
            $lowerQueue = strtolower($queueName);
            $sameBinding = false;

            foreach ($queues as $existingName => $existingTarget) {
                $existingKey = (string) $existingName;
                if (strtolower($existingKey) === $lowerQueue) {
                    if ($existingTarget !== $cleanTarget || $existingKey !== $queueName) {
                        throw ValidationException::withMessages([
                            'bridgeQueue' => 'Queue names are immutable once assigned to a printer target. Choose a new queue name for a different LAN printer URI.',
                        ]);
                    }
                    $sameBinding = true;
                }
            }

            foreach ($statusQueues as $statusName => $statusEntry) {
                $statusKey = (string) $statusName;
                if (strtolower($statusKey) === $lowerQueue
                    && (($statusEntry['target_uri'] !== null && $statusEntry['target_uri'] !== $cleanTarget) || $statusKey !== $queueName)) {
                    throw ValidationException::withMessages([
                        'bridgeQueue' => 'Queue names are immutable once assigned to a printer target. Choose a new queue name for a different LAN printer URI.',
                    ]);
                }
            }

            $lowerCupsUri = strtolower($cupsUri);
            $uriExists = DB::table('printers')->pluck('uri')->contains(
                static fn (mixed $uri): bool => is_string($uri) && strtolower($uri) === $lowerCupsUri
            );
            if (! $sameBinding && $uriExists) {
                throw ValidationException::withMessages([
                    'bridgeQueue' => 'That local CUPS queue URI is already registered to an existing printer configuration. Choose a new queue name.',
                ]);
            }

            if (! $sameBinding && count($queues) >= self::MAX_QUEUES) {
                throw ValidationException::withMessages([
                    'bridgeQueue' => 'At most 16 local CUPS bridge queues can be configured.',
                ]);
            }

            $queues[$queueName] = $cleanTarget;
            ksort($queues, SORT_STRING);
            $encoded = json_encode(['queues' => (object) $queues], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n";
            if (strlen($encoded) > self::MAX_BYTES) {
                throw ValidationException::withMessages(['bridgeQueue' => 'Printer bridge configuration exceeds the 4 KiB size limit.']);
            }

            $printerId = null;
            if ($sameBinding) {
                $existingId = DB::table('printers')
                    ->where('backend', 'direct_ipp')
                    ->where('name', $validated['bridgeName'])
                    ->where('uri', $cupsUri)
                    ->whereNull('credential_ref')
                    ->value('id');
                if (is_string($existingId) && $existingId !== '') {
                    $printerId = $existingId;
                }
            }
            $printerId ??= app(Printing::class)->configure($actor, [
                'name' => $validated['bridgeName'],
                'backend' => 'direct_ipp',
                'uri' => $cupsUri,
                'credential_ref' => null,
                'replay_scenario' => 'ready',
            ]);

            return ['encoded' => $encoded, 'result' => $printerId];
        }));
    }

    private function validateTargetUri(string $uri): void
    {
        if (preg_match('#\A(ipp|ipps)://([0-9]{1,3}(?:\.[0-9]{1,3}){3}):([1-9][0-9]{0,4})(/[A-Za-z0-9._~/-]{0,511})?\z#D', $uri, $parts) !== 1) {
            throw ValidationException::withMessages(['bridgeTargetUri' => 'Enter a literal IPv4 ipp:// or ipps:// URI with explicit port and path.']);
        }
        $address = $parts[2];
        $port = (int) $parts[3];
        $path = $parts[4] ?? '';
        if ($path === '' || in_array('..', explode('/', $path), true)
            || filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false
            || inet_ntop((string) inet_pton($address)) !== $address) {
            throw ValidationException::withMessages(['bridgeTargetUri' => 'Enter a literal IPv4 ipp:// or ipps:// URI with explicit port and path.']);
        }
        try {
            $configuredDeniedNetworks = config('printing.denied_networks', []);
            $deniedNetworks = array_values(array_unique([
                ...array_values(array_filter(is_array($configuredDeniedNetworks) ? $configuredDeniedNetworks : [], is_string(...))),
                '172.30.88.0/24',
            ]));
            $configuredDeniedHosts = config('printing.denied_hosts', []);
            $deniedHosts = array_values(array_filter(is_array($configuredDeniedHosts) ? $configuredDeniedHosts : [], is_string(...)));
            $policy = new DestinationPolicy([[
                'purpose' => DestinationPurpose::Printing,
                'host' => $address,
                'networks' => [$address.'/32'],
                'scheme' => $parts[1],
                'port' => $port,
                'timeout_ms' => 5000,
                'max_response_bytes' => 65536,
            ]], $deniedNetworks, $deniedHosts);
            $policy->admit(DestinationPurpose::Printing, $uri, [$address], 0, 5000);
        } catch (Throwable) {
            throw ValidationException::withMessages(['bridgeTargetUri' => 'Enter an allowed LAN IPv4 IPP-Everywhere printer URI outside denied networks and bridge subnets.']);
        }
    }

    private function queuePath(): string
    {
        return (string) config('appliance.printer_bridge', '');
    }

    /** @return array<int|string, string> */
    private function extractQueuedMap(?stdClass $decoded): array
    {
        if ($decoded === null) {
            return [];
        }
        $rawQueues = $decoded->queues ?? null;
        if (! $rawQueues instanceof stdClass) {
            return [];
        }
        $queues = [];
        foreach (get_object_vars($rawQueues) as $name => $uri) {
            $key = (string) $name;
            if ($key !== '' && is_string($uri) && $uri !== '') {
                $queues[$key] = $uri;
            }
        }

        return $queues;
    }

    /** @return array<int|string, array{state: string, target_uri: ?string, error: ?string}> */
    private function extractStatusQueues(?stdClass $status): array
    {
        if ($status === null) {
            return [];
        }
        $result = [];
        $rawQueues = $status->queues ?? null;
        if ($rawQueues instanceof stdClass) {
            foreach (get_object_vars($rawQueues) as $name => $entry) {
                $key = (string) $name;
                if ($key === '' || ! $entry instanceof stdClass) {
                    continue;
                }
                $result[$key] = [
                    'state' => is_string($entry->state ?? null) ? $entry->state : 'unconfigured',
                    'target_uri' => is_string($entry->target_uri ?? null) ? $entry->target_uri : null,
                    'error' => is_string($entry->error ?? null) ? $entry->error : null,
                ];
            }
        }
        $legacyName = $status->queue ?? null;
        if (is_string($legacyName) && $legacyName !== '' && ! isset($result[$legacyName])) {
            $result[$legacyName] = [
                'state' => is_string($status->state ?? null) ? $status->state : 'unconfigured',
                'target_uri' => is_string($status->target_uri ?? null) ? $status->target_uri : null,
                'error' => is_string($status->error ?? null) ? $status->error : null,
            ];
        }

        return $result;
    }

    private function readJsonObject(string $path, int $maxBytes = self::MAX_BYTES): ?stdClass
    {
        if ($path === '') {
            return null;
        }
        $meta = @lstat($path);
        if ($meta === false || ($meta['mode'] & 0170000) !== 0100000 || $meta['size'] > $maxBytes) {
            return null;
        }
        $stream = @fopen($path, 'rb');
        if ($stream === false) {
            return null;
        }
        try {
            if (! flock($stream, LOCK_SH)) {
                return null;
            }
            $handleMeta = fstat($stream);
            if ($handleMeta === false || $handleMeta['dev'] !== $meta['dev'] || $handleMeta['ino'] !== $meta['ino']
                || ($handleMeta['mode'] & 0170000) !== 0100000) {
                return null;
            }
            $raw = stream_get_contents($stream, $maxBytes + 1);
            if (! is_string($raw) || strlen($raw) > $maxBytes) {
                return null;
            }
            $decoded = json_decode($raw, false);

            return $decoded instanceof stdClass ? $decoded : null;
        } finally {
            fclose($stream);
        }
    }

    /** @param callable(array<int|string, string>): array{encoded: string, result: string} $callback */
    private function withQueueLock(callable $callback): string
    {
        $path = $this->queuePath();
        $meta = @lstat($path);
        if ($meta === false || ($meta['mode'] & 0170000) !== 0100000 || $meta['size'] > self::MAX_BYTES) {
            throw new RuntimeException('Could not verify printer bridge configuration file.');
        }
        $stream = @fopen($path, 'r+');
        if ($stream === false) {
            throw new RuntimeException('Could not open printer bridge configuration.');
        }
        try {
            if (! flock($stream, LOCK_EX)) {
                throw new RuntimeException('Could not lock printer bridge configuration.');
            }
            $handleMeta = fstat($stream);
            if ($handleMeta === false || $handleMeta['dev'] !== $meta['dev'] || $handleMeta['ino'] !== $meta['ino']
                || ($handleMeta['mode'] & 0170000) !== 0100000) {
                throw new RuntimeException('Printer bridge configuration file changed unexpectedly.');
            }
            $raw = stream_get_contents($stream, self::MAX_BYTES + 1);
            if (! is_string($raw) || strlen($raw) > self::MAX_BYTES) {
                throw new RuntimeException('Printer bridge configuration exceeds size limit.');
            }
            $decoded = trim($raw) === '' ? null : json_decode($raw, false);
            $current = $decoded instanceof stdClass ? $this->extractQueuedMap($decoded) : [];
            $outcome = $callback($current);
            $encoded = $outcome['encoded'];
            if (! rewind($stream) || ! ftruncate($stream, 0) || fwrite($stream, $encoded) !== strlen($encoded)
                || ! fflush($stream) || ! fsync($stream)) {
                throw new RuntimeException('Could not save printer bridge configuration.');
            }

            return $outcome['result'];
        } finally {
            fclose($stream);
        }
    }
}
