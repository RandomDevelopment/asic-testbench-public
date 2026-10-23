<?php

namespace App\Infrastructure\Firmware;

use App\Domain\CanonicalJson;
use App\Domain\FirmwarePlan;
use App\Domain\LeaseFailure;
use App\Domain\TargetManifest;
use App\Domain\WorkflowFailure;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Throwable;

class FakeDriver implements Driver
{
    private Closure $clock;

    private Closure $configurationHash;

    public function __construct(?Closure $clock = null, ?Closure $configurationHash = null)
    {
        $this->clock = $clock ?? fn () => (int) floor(microtime(true) * 1000);
        $this->configurationHash = $configurationHash ?? FirmwarePlan::configHash(...);
    }

    public function capabilities(): array
    {
        return FirmwarePlan::capabilities();
    }

    public function plan(array $request): array
    {
        return FirmwarePlan::build($request);
    }

    public function validate(array $manifest, array $plan): void
    {
        TargetManifest::validate($manifest);
        FirmwarePlan::validate($plan);
        $request = $plan['request'];
        if ($manifest['action'] !== 'firmware' || CanonicalJson::encode($manifest['destination']) !== CanonicalJson::encode(FirmwarePlan::destination($request['destination'])) || $manifest['expected']['model'] !== $request['model'] || $manifest['expected']['firmware_family'] !== $request['source']['family'] || $manifest['expected']['firmware_version'] !== $request['source']['version']) {
            throw new WorkflowFailure('invalid_destination');
        }
    }

    public function dryRun(array $plan): array
    {
        FirmwarePlan::validate($plan);

        $stages = array_map(fn (string $stage) => ['schema_version' => FirmwarePlan::VERSION, 'stage' => $stage, 'state' => 'planned', 'started_at_ms' => 0, 'finished_at_ms' => 0, 'evidence' => null], $plan['stages']);

        return $this->result('planned', null, true, $stages, [], 'dry-run');
    }

    public function execute(array $manifest, array $plan, Session $session, Closure $cancelled, int $deadlineMs): array
    {
        $effect = false;
        $stages = $evidence = [];
        try {
            $this->validate($manifest, $plan);
            $deadlineMs = min($deadlineMs, $manifest['expires_at_ms'], ($this->clock)() + 10000);
            $expected = $manifest['expected'];
            $firmware = null;
            foreach ($plan['stages'] as $stage) {
                $started = ($this->clock)();
                $this->checkpoint($deadlineMs, $cancelled);
                $session->guard();
                $before = in_array($stage, ['rediscover_stock', 'rediscover_destination'], true)
                    ? $this->readback($session, $expected, $plan['request'][$stage === 'rediscover_stock' ? 'intermediate' : 'destination'], $cancelled, $deadlineMs)
                    : $session->observe($deadlineMs, $cancelled);
                FirmwarePlan::firmware($before['firmware']);
                $this->identity($expected, $before['identity']);
                FirmwarePlan::evidence($before['evidence']);
                if ($firmware !== null) {
                    $this->firmware($firmware, $before);
                } elseif ($before['firmware']['control_board'] !== $plan['request']['control_board'] || $before['firmware']['distributor'] !== 'synthetic' || $before['firmware']['family'] !== $expected['firmware_family'] || $before['firmware']['version'] !== $expected['firmware_version']) {
                    throw new WorkflowFailure('target_mismatch');
                }
                if (in_array($stage, FirmwarePlan::MUTATIONS, true)) {
                    TransitionReadback::assertReady($before);
                    $this->checkpoint($deadlineMs, $cancelled);
                    $priorEffect = $effect;
                    $effect = true;
                    try {
                        $session->apply($stage, $plan, $before, $deadlineMs, $cancelled);
                    } catch (WorkflowFailure $failure) {
                        if ($failure->noEffect) {
                            $effect = $priorEffect;
                        }
                        throw $failure;
                    }
                    if (in_array($stage, ['restore_stock', 'install_destination'], true)) {
                        $firmware = $plan['request'][$stage === 'restore_stock' ? 'intermediate' : 'destination'];
                        $expected['firmware_family'] = $firmware['family'];
                        $expected['firmware_version'] = $firmware['version'];
                    }
                }
                $this->checkpoint($deadlineMs, $cancelled);
                if ($stage === 'verify_configuration') {
                    $this->verify($manifest, $plan, $before);
                }
                $event = ['schema_version' => FirmwarePlan::VERSION, 'stage' => $stage, 'state' => in_array($stage, FirmwarePlan::MUTATIONS, true) ? 'applied' : 'verified', 'started_at_ms' => $started, 'finished_at_ms' => ($this->clock)(), 'evidence' => $before['evidence']];
                $session->record($event);
                $stages[] = $event;
                $evidence[] = $before['evidence'];
            }
            $this->checkpoint($deadlineMs, $cancelled);

            return $this->result('verified', null, ! $effect, $stages, $evidence);
        } catch (Throwable $failure) {
            if ($session instanceof AuditSession) {
                $session->recordAudit(['schema_version' => FirmwarePlan::VERSION, 'stage' => $stage ?? null, 'state' => $effect ? 'unknown' : 'blocked', 'code' => $this->code($failure), 'started_at_ms' => $started ?? ($this->clock)(), 'finished_at_ms' => ($this->clock)(), 'no_effect' => ! $effect], 'firmware_stage_failure');
            }

            return $this->result($effect ? 'unknown' : 'blocked', $this->code($failure), ! $effect, $stages, $evidence);
        }
    }

    public function reconcile(array $manifest, array $plan, Session $session, Closure $cancelled, int $deadlineMs): array
    {
        try {
            $this->validate($manifest, $plan);
            $deadlineMs = min($deadlineMs, ($this->clock)() + 10000);
            $this->checkpoint($deadlineMs, $cancelled);
            $observed = $this->readback($session, $manifest['expected'], $plan['request']['destination'], $cancelled, $deadlineMs, fn (array $read) => $this->verify($manifest, $plan, $read));
            $this->checkpoint($deadlineMs, $cancelled);

            return $this->result('verified', null, true, [], [$observed['evidence']]);
        } catch (Throwable $failure) {
            return $this->result('unknown', $this->code($failure), true, [], [], recovery: 'manual_recovery');
        }
    }

    public function verify(array $manifest, array $plan, array $observation): void
    {
        $this->validate($manifest, $plan);
        TransitionReadback::assertMatches($manifest['expected'], $plan['request']['destination'], $observation);
        FirmwarePlan::evidence($observation['evidence']);
        if (($observation['pools_hash'] ?? null) !== ($this->configurationHash)($plan['request']['configuration']['pools']) || ($observation['settings_hash'] ?? null) !== ($this->configurationHash)($plan['request']['configuration']['settings'])) {
            throw new WorkflowFailure('readback_mismatch');
        }
    }

    /** @param array<string, mixed> $expected
     * @param  array<string, mixed>  $artifact
     * @return array<string, mixed>
     */
    private function readback(Session $session, array $expected, array $artifact, Closure $cancelled, int $deadlineMs, ?Closure $verify = null): array
    {
        return (new TransitionReadback($this->clock))->observe($session, $expected, $artifact, $cancelled, $deadlineMs,
            $session instanceof AuditSession ? fn (array $event) => $session->recordAudit($event, 'firmware_readback') : null, $verify);
    }

    /** @param array<string, mixed> $expected
     * @param  array<string, mixed>  $observed
     */
    private function identity(array $expected, array $observed): void
    {
        if (! filter_var($observed['ip_address'] ?? null, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            throw new WorkflowFailure('target_mismatch');
        }
        // Rediscovery can change location only when every retained identity field matches.
        TargetManifest::assertMatches(array_replace($expected, ['ip_address' => $observed['ip_address']]), $observed);
    }

    /** @param array<string, mixed> $artifact
     * @param  array<string, mixed>  $observation
     */
    private function firmware(array $artifact, array $observation): void
    {
        foreach (['family', 'version', 'distributor', 'control_board', 'sha256'] as $field) {
            if (($observation['firmware'][$field] ?? null) !== $artifact[$field]) {
                throw new WorkflowFailure('readback_mismatch');
            }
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

    private function code(Throwable $failure): string
    {
        $cause = $failure;
        while ($cause !== null) {
            if ($cause instanceof LeaseFailure) {
                return 'stale_lease';
            }
            if ($cause instanceof AuthorizationException) {
                return 'unauthorized';
            }
            $cause = $cause->getPrevious();
        }

        return in_array($failure->getMessage(), array_merge(WorkflowFailure::ACTION_CODES, ['interrupted']), true) ? $failure->getMessage() : 'internal_error';
    }

    /** @param list<array<string, mixed>> $stages
     * @param  list<array<string, mixed>>  $evidence
     * @return array<string, mixed>
     */
    private function result(string $state, ?string $code, bool $noEffect, array $stages, array $evidence, string $mode = 'synthetic', ?string $recovery = null): array
    {
        $result = ['schema_version' => FirmwarePlan::VERSION, 'driver_version' => FirmwarePlan::DRIVER, 'mode' => $mode, 'state' => $state, 'code' => $code, 'no_effect' => $noEffect, 'recovery' => ['action' => $recovery ?? match ($state) {
            'blocked' => 'replan', 'unknown' => 'reconcile', default => 'none'
        }, 'retryable' => false], 'stages' => $stages, 'evidence' => $evidence];
        FirmwarePlan::result($result);

        return $result;
    }
}
