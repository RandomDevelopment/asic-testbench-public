<?php

namespace App\Application;

use App\Domain\CanonicalJson;
use App\Domain\TestTiming;
use App\Domain\WorkflowFailure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class TimedTests
{
    /** Application evidence writers only. No browser endpoint accepts timing facts.
     * @param  array<string, mixed>  $facts
     * @param  array{ref: string, sha256: string}  $source
     */
    public function record(string $runId, int $version, string $key, int $atMs, array $facts, array $source, ?\stdClass $action = null): string
    {
        if (! preg_match('/^[a-f0-9]{64}$/D', $key) || ! preg_match('#^[a-zA-Z0-9._/-]{1,160}$#D', $source['ref']) || ! preg_match('/^[a-f0-9]{64}$/D', $source['sha256']) || array_diff(array_keys($facts), ['mining', 'paused', 'hashrate_ths', 'power_w', 'complete'])) {
            throw new WorkflowFailure('malformed_result', noEffect: true);
        }

        return DB::transaction(function () use ($runId, $version, $key, $atMs, $facts, $source, $action): string {
            DB::table('identity_registry')->where('id', 1)->lockForUpdate()->first();
            $run = DB::table('workflow_runs')->where('id', $runId)->lockForUpdate()->first();
            if ($run === null) {
                throw new WorkflowFailure('unavailable');
            }
            if ($action !== null) {
                $claim = DB::table('workflow_actions')->where('id', $action->id)->lockForUpdate()->first();
                if ($claim === null || $claim->workflow_id !== $runId || $claim->workflow_version !== $version || $claim->state !== 'running' || $claim->attempt_token !== $action->attempt_token || Carbon::parse($claim->attempt_deadline_at)->lessThanOrEqualTo(now()) || DB::table('workflow_action_cancellations')->where('action_id', $claim->id)->exists()) {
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
            $last = DB::table('test_timing_events')->where('workflow_id', $runId)->orderByDesc('sequence')->first();
            $state = $last === null ? TestTiming::initial($policy) : $this->document($last)['state'];
            $resumed = false;
            $resumeAt = null;
            $resumeProof = [];
            foreach (DB::table('target_manifests')->join('target_attempts', 'target_attempts.manifest_id', '=', 'target_manifests.id')->where('target_manifests.workflow_id', $runId)->where('target_attempts.state', 'verified')->select('target_manifests.id', 'target_manifests.document', 'target_attempts.finished_at')->get() as $manifest) {
                $document = json_decode($manifest->document, true, flags: JSON_THROW_ON_ERROR);
                if ($document['action'] === 'resume' && Carbon::parse($manifest->finished_at)->getTimestampMs() <= $atMs) {
                    $resumed = true;
                    $resumeAt = max($resumeAt ?? 0, Carbon::parse($manifest->finished_at)->getTimestampMs());
                    $resumeProof[] = $manifest->id;
                }
            }
            $fresh = $atMs >= 0 && $atMs <= now()->getTimestampMs() && now()->getTimestampMs() - $atMs <= $policy['max_gap_seconds'] * 1000;
            $thresholds = $policy['thresholds'];
            $healthy = $fresh && ($facts['complete'] ?? null) === true && ($facts['mining'] ?? null) === true && ($facts['paused'] ?? null) === false;
            foreach (['hashrate_ths' => 'min_hashrate_ths', 'power_w' => 'min_power_w'] as $field => $threshold) {
                $value = $facts[$field] ?? null;
                $healthy = $healthy && (is_int($value) || is_float($value)) && is_finite((float) $value) && $value >= $thresholds[$threshold];
            }
            if ($state['startup_at_ms'] === null && $resumeAt !== null) {
                $state['startup_at_ms'] = $resumeAt;
            }
            $next = TestTiming::observe($policy, $state, $atMs, $resumed, $healthy);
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

        return json_decode($row->document, true, flags: JSON_THROW_ON_ERROR);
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
            if ($run === null || $latest === null || $run->outcome !== null || ! in_array($run->state, ['resuming', 'stabilizing', 'testing'], true) || $this->result($run, $latest->id)['state'] === null) {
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
}
