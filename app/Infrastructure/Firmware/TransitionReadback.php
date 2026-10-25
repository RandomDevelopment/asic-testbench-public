<?php

namespace App\Infrastructure\Firmware;

use App\Domain\FirmwarePlan;
use App\Domain\TargetManifest;
use App\Domain\WorkflowFailure;
use Closure;
use Throwable;

final class TransitionReadback
{
    public const VERSION = 'firmware-readback-1.0';

    private Closure $clock;

    private Closure $wait;

    public function __construct(?Closure $clock = null, ?Closure $wait = null)
    {
        $this->clock = $clock ?? fn () => (int) floor(microtime(true) * 1000);
        $this->wait = $wait ?? fn (int $ms) => usleep($ms * 1000);
    }

    /** @param array<string, mixed> $expected
     * @param  array<string, mixed>  $artifact
     * @return array<string, mixed>
     */
    public function observe(Session $session, array $expected, array $artifact, Closure $cancelled, int $deadlineMs, ?Closure $record = null, ?Closure $verify = null): array
    {
        $begin = ($this->clock)();
        $deadlineMs = min($deadlineMs, $begin + 10000);
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $observed = null;
            $failure = null;
            $notBefore = ($this->clock)();
            $configurationCheck = false;
            try {
                $this->checkpoint($cancelled, $deadlineMs);
                $observed = $session->observe($deadlineMs, $cancelled);
                FirmwarePlan::evidence($observed['evidence'] ?? null);
                if (array_key_exists('observed_at_ms', $observed) && (! is_int($observed['observed_at_ms']) || $observed['observed_at_ms'] < $notBefore || $observed['observed_at_ms'] > ($this->clock)())) {
                    throw new WorkflowFailure('stale_data');
                }
                self::assertMatches($expected, $artifact, $observed);
                if ($verify !== null) {
                    $configurationCheck = true;
                    $verify($observed);
                }
                $this->checkpoint($cancelled, $deadlineMs);
            } catch (Throwable $error) {
                $code = in_array($error->getMessage(), WorkflowFailure::ACTION_CODES, true) ? $error->getMessage() : 'internal_error';
                $failure = new WorkflowFailure($code, previous: $error);
            }
            $failure = $this->currentFailure($failure, $cancelled, $deadlineMs);
            do {
                $code = $failure?->getMessage();
                $classification = $failure === null ? 'verified_success' : self::classification($failure->getMessage(), $observed);
                if ($classification === 'firmware_mismatch' && ($observed['firmware']['family'] ?? null) === 'stock' && $artifact['family'] !== 'stock') {
                    $classification = 'partial_transition';
                }
                if ($configurationCheck && $code === 'readback_mismatch') {
                    $classification = 'partial_transition';
                }
                if ($record !== null) {
                    $record(['schema_version' => self::VERSION, 'attempt' => $attempt, 'not_before_ms' => $notBefore, 'deadline_ms' => $deadlineMs, 'finished_at_ms' => ($this->clock)(), 'classification' => $classification, 'code' => $code, 'evidence' => $observed['evidence'] ?? null, 'recovery' => ['action' => $failure === null ? 'none' : 'manual_recovery', 'retryable' => false]]);
                }
                $failure = $this->currentFailure($failure, $cancelled, $deadlineMs);
                // A callback can append a new stop reason; retained earlier events stay immutable.
            } while ($failure?->getMessage() !== $code);
            if ($failure === null) {
                return $observed;
            }
            $retry = in_array($code, ['unreachable', 'transport_error'], true) || (($observed['boot_complete'] ?? null) === false && $classification === 'partial_transition');
            if (! $retry || $attempt === 5) {
                throw $failure;
            }
            ($this->wait)(min(100, max(0, $deadlineMs - ($this->clock)())));
        }
        throw new WorkflowFailure('timeout');
    }

    /** @param array<string, mixed> $expected
     * @param  array<string, mixed>  $artifact
     * @param  array<string, mixed>  $observation
     */
    public static function assertMatches(array $expected, array $artifact, array $observation): void
    {
        $identity = $observation['identity'] ?? [];
        if (! is_array($identity) || ! filter_var($identity['ip_address'] ?? null, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            throw new WorkflowFailure('target_mismatch');
        }
        TargetManifest::assertMatches(array_replace($expected, ['ip_address' => $identity['ip_address'], 'firmware_family' => $identity['firmware_family'] ?? null, 'firmware_version' => $identity['firmware_version'] ?? null]), $identity);
        self::assertReady($observation);
        foreach (['family', 'version', 'distributor', 'control_board', 'sha256'] as $field) {
            if (($observation['firmware'][$field] ?? null) !== $artifact[$field]) {
                throw new WorkflowFailure('readback_mismatch');
            }
        }
        FirmwarePlan::firmware($observation['firmware']);
        if (($identity['firmware_family'] ?? null) !== $artifact['family'] || ($identity['firmware_version'] ?? null) !== $artifact['version']) {
            throw new WorkflowFailure('readback_mismatch');
        }
    }

    /** @param array<string, mixed> $observation */
    public static function assertReady(array $observation): void
    {
        if (array_key_exists('boot_complete', $observation) && $observation['boot_complete'] !== true) {
            throw new WorkflowFailure('readback_mismatch');
        }
        if (array_key_exists('capabilities', $observation)) {
            $capabilities = $observation['capabilities'];
            if (! is_array($capabilities) || array_diff(array_keys($capabilities), ['pools', 'settings']) || ($capabilities['pools'] ?? null) !== true || ($capabilities['settings'] ?? null) !== true) {
                throw new WorkflowFailure('readback_mismatch');
            }
        }
    }

    /** @param array<string, mixed>|null $observed */
    public static function classification(string $code, ?array $observed = null): string
    {
        if ($code === 'readback_mismatch' && $observed !== null) {
            try {
                self::assertReady($observed);
            } catch (WorkflowFailure) {
                return 'partial_transition';
            }
        }

        return match ($code) {
            'target_mismatch', 'identity_conflict' => 'target_mismatch',
            'unreachable', 'timeout', 'transport_error', 'stale_data' => 'unreachable_unknown',
            'readback_mismatch' => 'firmware_mismatch',
            default => 'manual_recovery_required',
        };
    }

    private function currentFailure(?WorkflowFailure $failure, Closure $cancelled, int $deadlineMs): ?WorkflowFailure
    {
        if ($failure?->getMessage() === 'cancelled') {
            return $failure;
        }
        try {
            $this->checkpoint($cancelled, $deadlineMs);
        } catch (WorkflowFailure $stopped) {
            return $stopped;
        }

        return $failure;
    }

    private function checkpoint(Closure $cancelled, int $deadlineMs): void
    {
        if ($cancelled()) {
            throw new WorkflowFailure('cancelled');
        }
        if (($this->clock)() >= $deadlineMs) {
            throw new WorkflowFailure('timeout');
        }
    }
}
