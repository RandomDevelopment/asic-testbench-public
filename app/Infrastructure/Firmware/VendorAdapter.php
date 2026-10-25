<?php

namespace App\Infrastructure\Firmware;

use App\Domain\CanonicalJson;
use App\Domain\FirmwarePlan;
use App\Domain\LeaseFailure;
use App\Domain\TargetManifest;
use App\Domain\WorkflowFailure;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use InvalidArgumentException;
use Throwable;

abstract class VendorAdapter
{
    public const SCHEMA = 'synthetic-vendor-adapter-1.0';

    protected const VENDOR = '';

    protected const OPERATION = '';

    public const VERSION = '';

    private Closure $clock;

    public function __construct(?Closure $clock = null)
    {
        $this->clock = $clock ?? fn () => (int) floor(microtime(true) * 1000);
    }

    /** @return array<string, mixed> */
    public function tool(): array
    {
        return ['schema_version' => self::SCHEMA, 'name' => static::VENDOR, 'version' => 'synthetic-tool-1.0',
            'source_class' => 'synthetic', 'origin_ref' => 'synthetic/'.static::VENDOR.'-tool',
            'sha256' => hash('sha256', static::VENDOR.'/synthetic-tool-1.0'), 'notices_ref' => 'synthetic/no-vendor-notices',
            'redistribution' => 'no-vendor-binary', 'models' => ['S21'], 'control_boards' => ['synthetic-board'],
            'operations' => [static::OPERATION], 'source_versions' => static::OPERATION === 'restore_stock'
                ? ['braiins' => ['synthetic-1.0']]
                : ['stock' => ['synthetic-1.0', 'synthetic-stock-1.0'], 'vnish' => ['synthetic-1.0']],
            'verification_method' => 'synthetic-identity-sha256', 'policy' => 'synthetic-only-1.0', 'reviewed_by' => 1, 'approved' => true];
    }

    /** @return array<string, mixed> */
    public function capabilities(): array
    {
        return ['schema_version' => self::SCHEMA, 'adapter_version' => static::VERSION, 'source_class' => 'synthetic',
            'operation' => static::OPERATION, 'tool' => $this->tool(), 'max_execution_ms' => 10000,
            'live_enabled' => false, 'hardware_validated' => false];
    }

    /** @param array<string, mixed> $manifest
     * @param  array<string, mixed>  $plan
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>|null  $tool
     * @return array<string, mixed>
     */
    public function plan(array $manifest, array $plan, array $before, ?array $tool = null): array
    {
        (new FakeDriver)->validate($manifest, $plan);
        $tool ??= $this->tool();
        if (CanonicalJson::encode($tool) !== CanonicalJson::encode($this->tool())) {
            throw new WorkflowFailure('invalid_destination', noEffect: true);
        }
        self::keys($before, ['identity', 'firmware', 'pools_hash', 'settings_hash', 'evidence']);
        FirmwarePlan::firmware($before['firmware']);
        FirmwarePlan::evidence($before['evidence']);
        $request = $plan['request'];
        $restore = static::OPERATION === 'restore_stock';
        if ($restore && $request['source']['family'] !== 'braiins') {
            throw new WorkflowFailure('unsupported', noEffect: true);
        }
        $intermediate = ! $restore && $request['source']['family'] === 'braiins';
        $source = $intermediate
            ? array_intersect_key($request['intermediate'], array_flip(['family', 'version', 'distributor', 'control_board', 'sha256']))
            : ['family' => $request['source']['family'], 'version' => $request['source']['version'], 'distributor' => 'synthetic', 'control_board' => 'synthetic-board', 'sha256' => null];
        $expected = array_replace($manifest['expected'], ['firmware_family' => $source['family'], 'firmware_version' => $source['version']]);
        if (! is_array($before['identity'])) {
            throw new WorkflowFailure('target_mismatch', noEffect: true);
        }
        if ($intermediate) {
            if (! filter_var($before['identity']['ip_address'] ?? null, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                throw new WorkflowFailure('target_mismatch', noEffect: true);
            }
            $expected['ip_address'] = $before['identity']['ip_address'];
        }
        TargetManifest::assertMatches($expected, $before['identity']);
        if (CanonicalJson::encode($source) !== CanonicalJson::encode($before['firmware']) || ! isset($tool['source_versions'][$source['family']]) || ! in_array($source['version'], $tool['source_versions'][$source['family']], true)) {
            throw new WorkflowFailure('target_mismatch', noEffect: true);
        }
        $artifact = $request[$restore ? 'intermediate' : 'destination'];
        FirmwarePlan::artifact($artifact);

        // This data contract deliberately specifies no executable, shell text or vendor CLI flags.
        return ['schema_version' => self::SCHEMA, 'adapter_version' => static::VERSION, 'source_class' => 'synthetic',
            'operation' => static::OPERATION, 'execution_key' => $manifest['idempotency_key'].'/'.static::OPERATION,
            'manifest_id' => $manifest['id'], 'plan_hash' => $manifest['payload_hash'], 'target' => $expected,
            'source' => $source, 'artifact' => $artifact, 'tool' => $tool];
    }

    /** @param array<string, mixed> $manifest
     * @param  array<string, mixed>  $plan
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>|null  $tool
     * @return array<string, mixed>
     */
    public function execute(array $manifest, array $plan, array $before, VendorReplay $transport, Closure $guard, Closure $cancelled, int $deadlineMs, ?array $tool = null): array
    {
        $started = ($this->clock)();
        $dispatched = false;
        $artifacts = $stages = [];
        $readback = null;
        $elapsed = 0;
        try {
            $invocation = $this->plan($manifest, $plan, $before, $tool);
            if ($manifest['created_at_ms'] > $started || $manifest['expires_at_ms'] <= $started) {
                throw new WorkflowFailure('expired', noEffect: true);
            }
            $deadlineMs = min($deadlineMs, $manifest['expires_at_ms'], $started + 10000);
            $this->checkpoint($deadlineMs, $cancelled);
            $guard();
            $this->checkpoint($deadlineMs, $cancelled);
            // The session caller owns durable duplicate suppression and the atomic paired lease guard.
            $dispatched = true;
            $reply = $transport->exchange($invocation, $deadlineMs, $cancelled);
            $artifacts = $this->artifacts($reply);
            $this->checkpoint($deadlineMs, $cancelled);
            $this->parse($reply, $invocation);
            $elapsed = $reply['elapsed_ms'];
            if ($started + $elapsed >= $deadlineMs) {
                throw new WorkflowFailure('timeout');
            }
            foreach ($reply['completed_stages'] as $stage) {
                $stages[] = ['stage' => $stage, 'state' => 'unknown', 'started_at_ms' => $started, 'finished_at_ms' => $started + $elapsed];
            }
            $guard();
            $this->checkpoint($deadlineMs, $cancelled);
            if ($reply['outcome'] !== 'success') {
                throw new WorkflowFailure(match ($reply['outcome']) {
                    'failure' => 'transport_error', 'interrupted' => 'interrupted', 'timeout' => 'timeout', default => 'unknown'
                });
            }
            $readback = $reply['readback'];
            $this->verify($invocation, $readback, $reply['completed_stages']);
            foreach ($stages as $index => &$stage) {
                $stage['state'] = $index === 0 ? 'applied' : 'verified';
            }
            unset($stage);
            $this->checkpoint($deadlineMs, $cancelled);

            return $this->result('verified', null, false, $started, $elapsed, $stages, $artifacts, $readback);
        } catch (Throwable $failure) {
            $code = $this->code($failure);

            return $this->result($dispatched ? 'unknown' : 'blocked', $code, ! $dispatched, $started, $elapsed, $stages, $artifacts, null);
        }
    }

    private function checkpoint(int $deadlineMs, Closure $cancelled): void
    {
        if ($cancelled()) {
            throw new WorkflowFailure('cancelled');
        }
        if (($this->clock)() >= $deadlineMs) {
            throw new WorkflowFailure('timeout');
        }
    }

    /** @param array<string, mixed> $reply
     * @param  array<string, mixed>  $invocation
     */
    private function parse(array $reply, array $invocation): void
    {
        self::keys($reply, ['schema_version', 'source_class', 'execution_key', 'invocation_sha256', 'outcome', 'exit_code', 'elapsed_ms', 'completed_stages', 'stdout', 'stderr', 'readback']);
        if ($reply['schema_version'] !== VendorReplay::VERSION || $reply['source_class'] !== 'synthetic' || $reply['execution_key'] !== $invocation['execution_key'] || $reply['invocation_sha256'] !== hash('sha256', CanonicalJson::encode($invocation)) || ! in_array($reply['outcome'], ['success', 'failure', 'interrupted', 'timeout', 'ambiguous'], true) || ! is_int($reply['elapsed_ms']) || $reply['elapsed_ms'] < 0 || $reply['elapsed_ms'] > 10000 || ! is_array($reply['completed_stages']) || ! array_is_list($reply['completed_stages']) || count($reply['completed_stages']) > 4) {
            throw new WorkflowFailure('malformed_result');
        }
        $exit = match ($reply['outcome']) {
            'success' => 0, 'failure' => 1, default => null
        };
        if ($reply['exit_code'] !== $exit || ($reply['outcome'] === 'success' ? ! is_array($reply['readback']) : $reply['readback'] !== null)) {
            throw new WorkflowFailure('malformed_result');
        }
        foreach ($reply['completed_stages'] as $stage) {
            if (! in_array($stage, [static::OPERATION, 'reboot', 'rediscover', 'verify'], true)) {
                throw new WorkflowFailure('malformed_result');
            }
        }
    }

    /** @param array<string, mixed> $invocation
     * @param  array<string, mixed>  $readback
     * @param  list<string>  $stages
     */
    private function verify(array $invocation, array $readback, array $stages): void
    {
        self::keys($readback, ['identity', 'firmware']);
        if ($stages !== [static::OPERATION, 'reboot', 'rediscover', 'verify']) {
            throw new WorkflowFailure('readback_mismatch');
        }
        if (! is_array($readback['identity']) || ! filter_var($readback['identity']['ip_address'] ?? null, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            throw new WorkflowFailure('target_mismatch');
        }
        self::keys($readback['identity'], array_keys($invocation['target']));
        $artifact = $invocation['artifact'];
        $expected = array_replace($invocation['target'], ['ip_address' => $readback['identity']['ip_address'], 'firmware_family' => $artifact['family'], 'firmware_version' => $artifact['version']]);
        try {
            TargetManifest::assertMatches($expected, $readback['identity']);
        } catch (InvalidArgumentException $failure) {
            throw new WorkflowFailure('malformed_result', previous: $failure);
        }
        try {
            FirmwarePlan::firmware($readback['firmware']);
        } catch (WorkflowFailure $failure) {
            throw new WorkflowFailure('malformed_result', previous: $failure);
        }
        if (CanonicalJson::encode($readback['firmware']) !== CanonicalJson::encode(array_intersect_key($artifact, array_flip(['family', 'version', 'distributor', 'control_board', 'sha256'])))) {
            throw new WorkflowFailure('readback_mismatch');
        }
    }

    /** @param array<string, mixed> $reply
     * @return list<array<string, mixed>>
     */
    private function artifacts(array $reply): array
    {
        $artifacts = [];
        foreach (['stdout', 'stderr'] as $stream) {
            if (! is_string($reply[$stream] ?? null) || strlen($reply[$stream]) > 65536) {
                throw new WorkflowFailure('malformed_result');
            }
            // Until reviewed captures exist, retain only the exact public synthetic stream vocabulary.
            $content = in_array($reply[$stream], ['', 'synthetic: success', 'synthetic: failure', 'synthetic: interrupted', 'synthetic: timeout', 'synthetic: ambiguous'], true) ? $reply[$stream] : '[redacted]';
            $artifacts[] = ['stream' => $stream, 'content' => $content, 'sha256' => hash('sha256', $content),
                'source_class' => 'synthetic', 'parser_version' => static::VERSION, 'redaction_policy' => 'synthetic-stream-allowlist-1.0'];
        }

        return $artifacts;
    }

    /** @param list<string> $keys */
    private static function keys(mixed $document, array $keys): void
    {
        if (! is_array($document) || array_diff(array_keys($document), $keys) || array_diff($keys, array_keys($document))) {
            throw new WorkflowFailure('malformed_result');
        }
    }

    private function code(Throwable $failure): string
    {
        for ($cause = $failure; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof LeaseFailure) {
                return 'stale_lease';
            }
            if ($cause instanceof AuthorizationException) {
                return 'unauthorized';
            }
        }

        return $failure instanceof WorkflowFailure && in_array($failure->getMessage(), WorkflowFailure::ACTION_CODES, true) ? $failure->getMessage() : 'internal_error';
    }

    /** @param list<array<string, mixed>> $stages
     * @param  list<array<string, mixed>>  $artifacts
     * @param  array<string, mixed>|null  $readback
     * @return array<string, mixed>
     */
    private function result(string $state, ?string $code, bool $noEffect, int $started, int $elapsed, array $stages, array $artifacts, ?array $readback): array
    {
        $recovery = match (true) {
            $state === 'verified' => 'none', $noEffect => 'replan',
            in_array($code, ['transport_error', 'readback_mismatch', 'target_mismatch', 'malformed_result'], true) => 'manual_recovery',
            default => 'reconcile'
        };

        return ['schema_version' => self::SCHEMA, 'adapter_version' => static::VERSION, 'source_class' => 'synthetic',
            'state' => $state, 'code' => $code, 'no_effect' => $noEffect, 'recovery' => ['action' => $recovery, 'retryable' => false],
            'started_at_ms' => $started, 'finished_at_ms' => max($started + $elapsed, ($this->clock)()),
            'stages' => $stages, 'artifacts' => $artifacts, 'readback' => $readback];
    }
}
