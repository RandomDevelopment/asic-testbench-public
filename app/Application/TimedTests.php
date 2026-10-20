<?php

namespace App\Application;

use App\Domain\CanonicalJson;
use App\Domain\TelemetrySample;
use App\Domain\TestTiming;
use App\Domain\WorkflowFailure;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class TimedTests
{
    /** Application evidence writers only. No browser endpoint accepts timing facts.
     * @param  array<string, mixed>  $facts
     * @param  array<string, mixed>  $source
     */
    public function record(string $runId, int $version, string $key, int $atMs, array $facts, array $source, ?\stdClass $action = null): string
    {
        if (! is_string($source['ref'] ?? null) || ! is_string($source['sha256'] ?? null) || ! preg_match('/^[a-f0-9]{64}$/D', $key) || ! preg_match('#^[a-zA-Z0-9._/-]{1,160}$#D', $source['ref']) || ! preg_match('/^[a-f0-9]{64}$/D', $source['sha256']) || array_diff(array_keys($facts), ['mining', 'paused', 'hashrate_ths', 'power_w', 'complete', 'accepted_shares'])) {
            throw new WorkflowFailure('malformed_result', noEffect: true);
        }

        if ($atMs < 0 || $atMs > now()->getTimestampMs()) {
            throw new WorkflowFailure('conflicting_timing_evidence', noEffect: true);
        }

        return DB::transaction(function () use ($runId, $version, $key, $atMs, $facts, $source, $action): string {
            DB::table('identity_registry')->where('id', 1)->lockForUpdate()->first();
            $run = DB::table('workflow_runs')->where('id', $runId)->lockForUpdate()->first();
            if ($run === null) {
                throw new WorkflowFailure('unavailable');
            }
            if ($action !== null) {
                $claim = DB::table('workflow_actions')->where('id', $action->id)->lockForUpdate()->first();
                $claimInput = $claim === null ? [] : json_decode($claim->input, true, flags: JSON_THROW_ON_ERROR);
                if ($claim === null || $claim->operation !== 'sample' || ! is_int($claimInput['sample_at_ms'] ?? null) || $claim->workflow_id !== $runId || $claim->workflow_version !== $version || $claim->state !== 'running' || $claim->attempt_token !== $action->attempt_token || Carbon::parse($claim->attempt_deadline_at)->lessThanOrEqualTo(now()) || DB::table('workflow_action_cancellations')->where('action_id', $claim->id)->exists()) {
                    throw new WorkflowFailure('stale');
                }
            }
            $input = ['at_ms' => $atMs, 'facts' => $facts, 'source' => $source];
            $previous = DB::table('test_timing_events')->where('workflow_id', $runId)->where('idempotency_key', $key)->first();
            if ($previous !== null) {
                $saved = $this->document($previous);
                if (CanonicalJson::encode($saved['input']) !== CanonicalJson::encode($input) || $previous->workflow_version !== $version) {
                    throw new WorkflowFailure('idempotency_conflict');
                }

                return $previous->id;
            }
            if ($run->version !== $version || $run->outcome !== null || ! in_array($run->state, ['resuming', 'stabilizing', 'testing'], true)) {
                throw new WorkflowFailure('stale');
            }
            $policy = app(Profiles::class)->configuration($run->profile_version_id)['test_policy'];
            if (($policy['version'] ?? null) !== TestTiming::VERSION) {
                throw new WorkflowFailure('unsupported');
            }
            if (DB::table('target_attempts')->join('target_manifests', 'target_manifests.id', '=', 'target_attempts.manifest_id')->where('target_manifests.workflow_id', $runId)->whereIn('target_attempts.state', ['running', 'unknown'])->exists()) {
                throw new WorkflowFailure('unresolved_outcome', noEffect: true);
            }
            $entry = DB::table('workflow_events')->where('workflow_id', $runId)->where('accepted', true)->where('to_state', 'resuming')->orderByDesc('sequence')->first();
            $last = DB::table('test_timing_events')->where('workflow_id', $runId)->orderByDesc('sequence')->first();
            $state = $last === null ? TestTiming::initial($policy) : $this->document($last)['state'];
            $resume = $entry === null ? ['at_ms' => null, 'ids' => []] : $this->resumeProof($runId, $entry->version, $atMs);
            $resumed = $resume['at_ms'] !== null;
            $resumeProof = $resume['ids'];
            $state['startup_at_ms'] ??= $resume['at_ms'];
            if ($action !== null) {
                $sampleId = str_starts_with($source['ref'], 'telemetry-samples/') ? substr($source['ref'], strlen('telemetry-samples/')) : '';
                $sample = DB::table('telemetry_samples')->where('id', $sampleId)->where('action_id', $action->id)->where('workflow_id', $runId)->first();
                $sampleDocument = $sample === null ? [] : json_decode($sample->document, true, flags: JSON_THROW_ON_ERROR);
                $expectedAt = $sample === null ? null : ($sample->ordering === 'ordered' ? $sample->source_at_ms : ($sampleDocument['collected_at_ms'] ?? null));
                if ($sample === null || $sample->content_hash !== $source['sha256'] || $expectedAt !== $atMs || $sample->scheduled_at_ms !== $claimInput['sample_at_ms']) {
                    throw new WorkflowFailure('stale');
                }
            }
            $duplicate = null;
            foreach (DB::table('test_timing_events')->where('workflow_id', $runId)->where('source_at_ms', $atMs)->whereNull('document->input->kind')->orderByDesc('sequence')->cursor() as $sameTime) {
                if (CanonicalJson::encode($this->document($sameTime)['input']) !== CanonicalJson::encode($input)) {
                    throw new WorkflowFailure('conflicting_timing_evidence', noEffect: true);
                }
                $duplicate ??= $sameTime->id;
            }
            if ($duplicate !== null) {
                return $duplicate;
            }
            $thresholds = $policy['thresholds'];
            $healthy = ($facts['complete'] ?? null) === true && ($facts['mining'] ?? null) === true && ($facts['paused'] ?? null) === false;
            foreach (['hashrate_ths' => 'min_hashrate_ths', 'power_w' => 'min_power_w'] as $field => $threshold) {
                $value = $facts[$field] ?? null;
                $healthy = $healthy && (is_int($value) || is_float($value)) && is_finite((float) $value) && ($state['started_at_ms'] === null ? $value >= $thresholds[$threshold] : $value > 0);
            }
            if (str_starts_with($source['ref'], 'telemetry-samples/') && array_key_exists('component', $source)) {
                app(Components::class)->recorded(substr($source['ref'], strlen('telemetry-samples/')), $source);
            }
            $acceptedShares = $facts['accepted_shares'] ?? null;
            $previousShares = $state['accepted_shares'] ?? null;
            if ($policy['shares_must_increase']) {
                $healthy = $healthy && is_int($acceptedShares) && $acceptedShares >= 0 && ($previousShares === null || $acceptedShares > $previousShares);
            }
            try {
                $next = TestTiming::observe($policy, $state, $atMs, $resumed, $healthy);
            } catch (\InvalidArgumentException $failure) {
                throw new WorkflowFailure('conflicting_timing_evidence', noEffect: true, previous: $failure);
            }
            $next['accepted_shares'] = is_int($acceptedShares) && $acceptedShares >= 0 ? $acceptedShares : null;
            if (($facts['paused'] ?? null) === true && $next['status'] === 'waiting') {
                $next['resume_after_ms'] = $atMs;
                $next['startup_at_ms'] = null;
            }
            $id = (string) Str::ulid();
            $document = CanonicalJson::encode(['timing_version' => TestTiming::VERSION, 'profile_version_id' => $run->profile_version_id, 'policy' => $policy, 'input' => $input, 'resume_verified' => $resumed, 'resume_manifest_ids' => $resumeProof, 'healthy' => $healthy, 'state' => $next]);
            app(WorkflowLeases::class)->run($run->lease_claim_id, $run->mac_fence, $run->slot_fence, function () use ($id, $run, $key, $atMs, $document): void {
                DB::table('test_timing_events')->insert(['id' => $id, 'workflow_id' => $run->id, 'workflow_version' => $run->version, 'profile_version_id' => $run->profile_version_id, 'idempotency_key' => $key, 'source_at_ms' => $atMs, 'document' => $document, 'content_hash' => hash('sha256', $document), 'recorded_at' => now()]);
            });

            return $id;
        });
    }

    /** @return array<string, mixed> */
    public function document(\stdClass $row): array
    {
        if (! hash_equals($row->content_hash, hash('sha256', $row->document))) {
            throw new WorkflowFailure('malformed_result');
        }

        try {
            return json_decode($row->document, true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException $failure) {
            throw new WorkflowFailure('malformed_result', previous: $failure);
        }
    }

    /** @return array<string, mixed> */
    public function result(\stdClass $run, string $id): array
    {
        $row = DB::table('test_timing_events')->where('id', $id)->where('workflow_id', $run->id)->where('workflow_version', '<=', $run->version)->first();
        $latest = DB::table('test_timing_events')->where('workflow_id', $run->id)->orderByDesc('sequence')->value('id');
        if ($row === null || $latest !== $id || $row->profile_version_id !== $run->profile_version_id || $run->outcome !== null || ! in_array($run->state, ['resuming', 'stabilizing', 'testing'], true)) {
            throw new WorkflowFailure('stale');
        }
        $status = $this->document($row)['state']['status'];
        $to = match (true) {
            $status === 'contaminated' || $status === 'startup_timeout' => 'finalizing',
            $run->state === 'resuming' && $status !== 'waiting' => 'stabilizing',
            $run->state === 'stabilizing' && in_array($status, ['testing', 'complete'], true) => 'testing',
            $run->state === 'testing' && $status === 'complete' => 'evaluation',
            default => null,
        };

        return ['state' => $to, 'reason' => $status === 'contaminated' ? 'continuity_lost' : ($status === 'startup_timeout' ? 'timeout' : 'stage_verified'), 'outcome' => $status === 'contaminated' ? 'CONTAMINATED' : ($status === 'startup_timeout' ? 'BLOCKED' : null), 'safety_state' => null, 'timing_id' => $row->id, 'timing_sha256' => $row->content_hash];
    }

    public function scheduleProgress(string $id): void
    {
        DB::transaction(function () use ($id): void {
            DB::table('identity_registry')->where('id', 1)->lockForUpdate()->first();
            $run = DB::table('workflow_runs')->where('id', $id)->lockForUpdate()->first();
            $latest = DB::table('test_timing_events')->where('workflow_id', $id)->orderByDesc('sequence')->first();
            if ($run === null || $run->outcome !== null || ! in_array($run->state, ['resuming', 'stabilizing', 'testing'], true)) {
                return;
            }
            if ($latest === null || $this->result($run, $latest->id)['state'] === null) {
                $policy = app(Profiles::class)->configuration($run->profile_version_id)['test_policy'];
                if (($policy['version'] ?? null) !== TestTiming::VERSION) {
                    $snapshot = json_decode($run->target_snapshot, true, flags: JSON_THROW_ON_ERROR);
                    $lease = app(WorkflowLeases::class)->acquire(User::query()->findOrFail($run->actor_id), $run->miner_id, $run->slot_id, $snapshot['identity']['mac_address'], $id, 60);
                    DB::table('workflow_runs')->where('id', $id)->update(['lease_claim_id' => $lease['id'], 'mac_fence' => $lease['mac_fence'], 'slot_fence' => $lease['slot_fence']]);
                    $profile = DB::table('profile_versions')->where('id', $run->profile_version_id)->first();
                    app(Workflows::class)->advance($id, $run->version, 'finalizing', 'internal_error', (string) Str::uuid(), [['ref' => 'profile-versions/'.$profile->id, 'sha256' => $profile->content_hash]], 'BLOCKED', (string) Str::uuid());

                    return;
                }
                $entry = DB::table('workflow_events')->where('workflow_id', $id)->where('accepted', true)->where('to_state', 'resuming')->orderByDesc('sequence')->first();
                if ($entry === null) {
                    return;
                }
                $state = $latest === null ? TestTiming::initial($policy) : $this->document($latest)['state'];
                $state['startup_at_ms'] ??= $this->resumeProof($id, $entry->version, now()->getTimestampMs())['at_ms'];
                $deadlines = [];
                if ($state['started_at_ms'] === null && $state['startup_at_ms'] !== null) {
                    $deadlines[] = $state['startup_at_ms'] + $policy['startup_timeout_seconds'] * 1000;
                }
                if ($state['last_at_ms'] !== null && $state['stabilizing_at_ms'] !== null) {
                    $deadlines[] = $state['last_at_ms'] + $policy['max_gap_seconds'] * 1000 + 1;
                }
                if ($deadlines === [] && ($state['resume_after_ms'] ?? null) !== null) {
                    // Reuse one recovery read per window instead of immediately redispatching.
                    $deadlines[] = intdiv(now()->getTimestampMs(), 30000) * 30000;
                }
                if ($deadlines !== []) {
                    $at = min($deadlines);
                    $failed = DB::table('workflow_actions')->where('workflow_id', $id)->where('workflow_version', $run->version)->where('operation', 'read')->where('input->sample_at_ms', $at)->whereIn('state', ['failed', 'cancelled'])->count();
                    $key = hash('sha256', $id.':'.$run->version.':watchdog:'.($latest->id ?? 'initial').':'.$at.':'.$failed);
                    $existing = DB::table('workflow_actions')->where('workflow_id', $id)->where('idempotency_key', $key)->first();
                    $due = $existing === null ? Carbon::createFromTimestampMs(max($at, now()->getTimestampMs())) : Carbon::parse($existing->due_at);
                    app(WorkflowScheduler::class)->schedule($id, 'read', ['sample_at_ms' => $at], $key, $due);
                }

                return;
            }
            $prefix = $id.':'.$run->version.':timing:'.$latest->id;
            $failed = DB::table('workflow_actions')->where('workflow_id', $id)->where('workflow_version', $run->version)->where('operation', 'read')->where('input->artifact_id', $latest->id)->whereIn('state', ['failed', 'cancelled'])->count();
            $key = hash('sha256', $prefix.':'.$failed);
            $existing = DB::table('workflow_actions')->where('workflow_id', $id)->where('idempotency_key', $key)->first();
            $due = $existing === null ? Carbon::now() : Carbon::parse($existing->due_at);
            app(WorkflowScheduler::class)->schedule($id, 'read', ['artifact_id' => $latest->id], $key, $due);
        });
    }

    public function watchdog(\stdClass $action, \stdClass $run): ?string
    {
        return DB::transaction(function () use ($action, $run): ?string {
            DB::table('identity_registry')->where('id', 1)->lockForUpdate()->first();
            $current = DB::table('workflow_runs')->where('id', $run->id)->lockForUpdate()->first();
            $claim = DB::table('workflow_actions')->where('id', $action->id)->lockForUpdate()->first();
            if ($current === null || $claim === null || $current->version !== $action->workflow_version || $current->outcome !== null || ! in_array($claim->operation, ['read', 'sample'], true) || $claim->state !== 'running' || $claim->attempt_token !== $action->attempt_token || Carbon::parse($claim->attempt_deadline_at)->lessThanOrEqualTo(now())) {
                throw new WorkflowFailure('stale');
            }
            $previous = DB::table('test_timing_events')->where('workflow_id', $run->id)->where('idempotency_key', hash('sha256', $action->id))->first();
            if ($previous !== null) {
                return $previous->id;
            }
            $policy = app(Profiles::class)->configuration($run->profile_version_id)['test_policy'];
            $latest = DB::table('test_timing_events')->where('workflow_id', $run->id)->orderByDesc('sequence')->first();
            $entry = DB::table('workflow_events')->where('workflow_id', $run->id)->where('accepted', true)->where('to_state', 'resuming')->orderByDesc('sequence')->first();
            if (($policy['version'] ?? null) !== TestTiming::VERSION || $entry === null) {
                throw new WorkflowFailure('unsupported');
            }
            $before = $latest === null ? TestTiming::initial($policy) : $this->document($latest)['state'];
            $resume = $this->resumeProof($run->id, $entry->version, now()->getTimestampMs());
            $before['startup_at_ms'] ??= $resume['at_ms'];
            $after = TestTiming::watchdog($policy, $before, now()->getTimestampMs());
            if ($after === $before) {
                return null;
            }
            $source = null;
            if ($action->operation === 'sample') {
                $sample = DB::table('telemetry_samples')->where('action_id', $action->id)->where('workflow_id', $run->id)->where('parser_version', TelemetrySample::PARSER)->where('schema_version', TelemetrySample::VERSION)->first();
                if ($sample === null) {
                    throw new WorkflowFailure('malformed_result');
                }
                $componentId = app(Components::class)->extract($sample->id, $action);
                $source = ['ref' => 'telemetry-samples/'.$sample->id, 'sha256' => $sample->content_hash, 'component' => ['ref' => 'component-evidence/'.$componentId, 'sha256' => DB::table('component_evidence')->where('id', $componentId)->value('content_hash')]];
            }
            if (Carbon::parse($action->attempt_deadline_at)->lessThanOrEqualTo(now())) {
                throw new WorkflowFailure('timeout', noEffect: true);
            }
            $id = (string) Str::ulid();
            $document = CanonicalJson::encode(['timing_version' => TestTiming::VERSION, 'profile_version_id' => $run->profile_version_id, 'policy' => $policy, 'input' => ['source' => $source, 'kind' => 'watchdog', 'checked_at_ms' => now()->getTimestampMs(), 'action_id' => $action->id, 'prior_id' => $latest?->id, 'prior_sha256' => $latest?->content_hash], 'resume_verified' => $resume['at_ms'] !== null, 'resume_manifest_ids' => $resume['ids'], 'healthy' => false, 'state' => $after]);
            app(WorkflowLeases::class)->run($current->lease_claim_id, $current->mac_fence, $current->slot_fence, function () use ($id, $run, $action, $document): void {
                DB::table('test_timing_events')->insert(['id' => $id, 'workflow_id' => $run->id, 'workflow_version' => $run->version, 'profile_version_id' => $run->profile_version_id, 'idempotency_key' => hash('sha256', $action->id), 'source_at_ms' => now()->getTimestampMs(), 'document' => $document, 'content_hash' => hash('sha256', $document), 'recorded_at' => now()->format('Y-m-d H:i:s.v')]);
            });

            return $id;
        });
    }

    /** @return array{at_ms: int|null, ids: list<string>} */
    private function resumeProof(string $id, int $version, int $atMs): array
    {
        $at = null;
        $ids = [];
        $run = DB::table('workflow_runs')->where('id', $id)->first();
        $latest = DB::table('test_timing_events')->where('workflow_id', $id)->orderByDesc('sequence')->first();
        $floor = $latest === null ? null : ($this->document($latest)['state']['resume_after_ms'] ?? null);
        foreach (DB::table('target_manifests')->join('target_attempts', 'target_attempts.manifest_id', '=', 'target_manifests.id')->where('target_manifests.workflow_id', $id)->where('target_attempts.state', 'verified')->select('target_manifests.id', 'target_manifests.document', 'target_attempts.finished_at')->get() as $manifest) {
            $document = json_decode($manifest->document, true, flags: JSON_THROW_ON_ERROR);
            $postflight = DB::table('target_evidence')->where('manifest_id', $manifest->id)->where('phase', 'postflight')->first();
            $readback = $postflight === null ? null : json_decode($postflight->document, true, flags: JSON_THROW_ON_ERROR)['runtime_status'] ?? null;
            if ($postflight === null || ! hash_equals($postflight->content_hash, hash('sha256', $postflight->document)) || ! is_array($readback) || ! is_int($readback['observed_at_ms'] ?? null) || ($readback['data']['mining'] ?? null) !== true || ($readback['data']['paused'] ?? null) !== false) {
                continue;
            }
            $finished = $readback['observed_at_ms'];
            if (($floor === null ? $document['workflow_version'] === $version : ($document['workflow_version'] >= $version && $document['workflow_version'] <= $run->version && $finished > $floor)) && $document['action'] === 'resume' && $finished <= $atMs) {
                $at = min($at ?? $finished, $finished);
                $ids[] = $manifest->id;
            }
        }

        return ['at_ms' => $at, 'ids' => $ids];
    }
}
