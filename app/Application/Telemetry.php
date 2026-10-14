<?php

namespace App\Application;

use App\Domain\CanonicalJson;
use App\Domain\TelemetrySample;
use App\Domain\TestTiming;
use App\Domain\WorkflowFailure;
use App\Infrastructure\MinerAgent\ReplayTelemetry;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Telemetry
{
    /** @return array<string, mixed> */
    public function execute(\stdClass $action, \stdClass $run, int $remainingMs, Closure $cancelled): array
    {
        $existing = DB::table('telemetry_samples')->where('action_id', $action->id)->first();
        $capture = $existing === null ? app(ReplayTelemetry::class)->collect($run->id, $remainingMs, $cancelled) : null;
        if ($cancelled()) {
            throw new WorkflowFailure('cancelled', noEffect: true);
        }
        $id = $capture === null ? $existing->id : $this->store($action, $run, $capture);
        $sample = DB::table('telemetry_samples')->where('id', $id)->first();
        $document = $this->document($sample);
        $componentId = app(Components::class)->extract($id);
        $assessment = app(Evaluations::class)->assess($action, $run, 'sample', false);
        if ($assessment['outcome'] !== null) {
            return app(Evaluations::class)->transition($assessment);
        }
        if ($sample->ordering === 'duplicate') {
            return ['state' => null, 'reason' => 'stage_verified', 'outcome' => null, 'safety_state' => null, 'sample_id' => $id, 'sample_sha256' => $sample->content_hash, 'component_id' => $componentId];
        }
        $fields = $document['fields'];
        $facts = ['complete' => $document['complete'] && $sample->ordering === 'ordered' && $assessment['eligible']];
        foreach (['mining', 'paused', 'hashrate_ths', 'power_w'] as $name) {
            $facts[$name] = $fields[$name]['value'];
        }
        $timing = app(TimedTests::class)->record($run->id, $run->version, hash('sha256', $action->id), $sample->ordering === 'ordered' ? $sample->source_at_ms : now()->getTimestampMs(), $facts, ['ref' => 'telemetry-samples/'.$id, 'sha256' => $sample->content_hash]);

        $progress = app(TimedTests::class)->result($run, $timing);
        if ($progress['outcome'] !== null) {
            return app(Evaluations::class)->transition(app(Evaluations::class)->assess($action, $run, 'interval', false));
        }

        return $progress + ['sample_id' => $id, 'sample_sha256' => $sample->content_hash, 'component_id' => $componentId];
    }

    /** Internal synthetic replay captures only.
     * @param  array<string, mixed>  $capture
     */
    public function store(\stdClass $action, \stdClass $run, array $capture): string
    {
        if (($capture['source_class'] ?? null) !== 'synthetic' || ($capture['agent_version'] ?? null) !== ReplayTelemetry::VERSION || ! is_string($capture['raw'] ?? null) || strlen($capture['raw']) > 65536 || ! is_int($capture['observed_at_ms'] ?? null) || $capture['observed_at_ms'] < 0 || $capture['observed_at_ms'] > now()->getTimestampMs() || ! is_array($capture['provenance'] ?? null)) {
            throw new WorkflowFailure('malformed_result', noEffect: true);
        }
        $input = json_decode($action->input, true, flags: JSON_THROW_ON_ERROR);
        if ($action->operation !== 'sample' || ! is_int($input['sample_at_ms'] ?? null)) {
            throw new WorkflowFailure('malformed_result', noEffect: true);
        }

        return DB::transaction(function () use ($action, $run, $capture, $input): string {
            DB::table('identity_registry')->where('id', 1)->lockForUpdate()->first();
            $current = DB::table('workflow_runs')->where('id', $run->id)->lockForUpdate()->first();
            $claim = DB::table('workflow_actions')->where('id', $action->id)->lockForUpdate()->first();
            if ($current === null || $claim === null || $claim->state !== 'running' || $claim->attempt_token !== $action->attempt_token || $current->version !== $action->workflow_version || $current->outcome !== null || ! in_array($current->state, ['resuming', 'stabilizing', 'testing'], true) || Carbon::parse($claim->attempt_deadline_at)->lessThanOrEqualTo(now())) {
                throw new WorkflowFailure('stale');
            }
            $hash = hash('sha256', $capture['raw']);
            $existing = DB::table('telemetry_samples')->join('telemetry_artifacts', 'telemetry_artifacts.id', '=', 'telemetry_samples.artifact_id')->where('telemetry_samples.action_id', $action->id)->select('telemetry_samples.id', 'telemetry_artifacts.content_hash', 'telemetry_artifacts.source_at_ms')->first();
            if ($existing !== null) {
                if ($existing->content_hash !== $hash || $existing->source_at_ms !== $capture['observed_at_ms']) {
                    throw new WorkflowFailure('idempotency_conflict');
                }

                return $existing->id;
            }
            $policy = app(Profiles::class)->configuration($run->profile_version_id)['test_policy'];
            if (($policy['version'] ?? null) !== TestTiming::VERSION) {
                throw new WorkflowFailure('unsupported');
            }
            $sameTime = DB::table('telemetry_artifacts')->where('workflow_id', $run->id)->where('source_at_ms', $capture['observed_at_ms'])->first();
            $latestAt = DB::table('telemetry_samples')->where('workflow_id', $run->id)->max('source_at_ms');
            $ordering = $sameTime !== null ? ($sameTime->content_hash === $hash ? 'duplicate' : 'conflicting') : ($latestAt !== null && $capture['observed_at_ms'] < $latestAt ? 'out_of_order' : 'ordered');
            $document = TelemetrySample::parse($capture['raw']);
            $artifact = (string) Str::ulid();
            $id = (string) Str::ulid();
            $document += ['artifact_id' => $artifact, 'raw_sha256' => $hash, 'source_at_ms' => $capture['observed_at_ms'], 'collected_at_ms' => now()->getTimestampMs(), 'agent_version' => $capture['agent_version'], 'source_class' => $capture['source_class'], 'profile_version_id' => $run->profile_version_id, 'ordering' => $ordering];
            if (now()->getTimestampMs() - $capture['observed_at_ms'] > $policy['max_gap_seconds'] * 1000) {
                $document['complete'] = false;
                $document['warnings'][] = 'stale_source';
            }
            $encoded = CanonicalJson::encode($document);
            app(WorkflowLeases::class)->run($current->lease_claim_id, $current->mac_fence, $current->slot_fence, function () use ($artifact, $id, $run, $action, $input, $capture, $hash, $encoded, $ordering): void {
                DB::table('telemetry_artifacts')->insert(['id' => $artifact, 'workflow_id' => $run->id, 'action_id' => $action->id, 'source_class' => $capture['source_class'], 'agent_version' => $capture['agent_version'], 'source_at_ms' => $capture['observed_at_ms'], 'collected_at' => now(), 'raw' => $capture['raw'], 'content_hash' => $hash, 'provenance' => CanonicalJson::encode($capture['provenance'])]);
                DB::table('telemetry_samples')->insert(['id' => $id, 'workflow_id' => $run->id, 'action_id' => $action->id, 'workflow_version' => $run->version, 'profile_version_id' => $run->profile_version_id, 'artifact_id' => $artifact, 'source_at_ms' => $capture['observed_at_ms'], 'scheduled_at_ms' => $input['sample_at_ms'], 'schema_version' => TelemetrySample::VERSION, 'parser_version' => TelemetrySample::PARSER, 'ordering' => $ordering, 'document' => $encoded, 'content_hash' => hash('sha256', $encoded), 'recorded_at' => now()]);
            });

            return $id;
        });
    }

    /** @return array<string, mixed> */
    public function document(\stdClass $sample): array
    {
        $raw = DB::table('telemetry_artifacts')->where('id', $sample->artifact_id)->where('workflow_id', $sample->workflow_id)->first();
        if ($raw === null || ! hash_equals($sample->content_hash, hash('sha256', $sample->document)) || ! hash_equals($raw->content_hash, hash('sha256', $raw->raw))) {
            throw new WorkflowFailure('malformed_result');
        }
        $document = json_decode($sample->document, true, flags: JSON_THROW_ON_ERROR);
        if ($document['raw_sha256'] !== $raw->content_hash || $document['parser_version'] !== TelemetrySample::PARSER || $sample->parser_version !== TelemetrySample::PARSER) {
            throw new WorkflowFailure('unsupported');
        }

        return $document;
    }

    public function scheduleNext(string $id): void
    {
        DB::transaction(function () use ($id): void {
            DB::table('identity_registry')->where('id', 1)->lockForUpdate()->first();
            $run = DB::table('workflow_runs')->where('id', $id)->lockForUpdate()->first();
            if ($run === null || $run->outcome !== null || ! in_array($run->state, ['resuming', 'stabilizing', 'testing'], true)) {
                return;
            }
            $timing = DB::table('test_timing_events')->where('workflow_id', $id)->orderByDesc('sequence')->first();
            if ($timing !== null && app(TimedTests::class)->result($run, $timing->id)['state'] !== null) {
                app(TimedTests::class)->scheduleProgress($id);

                return;
            }
            if (DB::table('workflow_actions')->where('workflow_id', $id)->where('workflow_version', $run->version)->where('operation', 'sample')->whereIn('state', ['pending', 'running'])->exists()) {
                return;
            }
            $policy = app(Profiles::class)->configuration($run->profile_version_id)['test_policy'];
            if (($policy['version'] ?? null) !== TestTiming::VERSION) {
                return;
            }
            $last = DB::table('telemetry_samples')->where('workflow_id', $id)->orderByDesc('sequence')->first();
            $at = $last === null ? now()->getTimestampMs() : max($last->source_at_ms, Carbon::parse($last->recorded_at)->getTimestampMs()) + $policy['sample_seconds'] * 1000;
            // An expired sampling slot is evidence of a gap, never an infinite redispatch.
            if ($at + 120000 <= now()->getTimestampMs()) {
                $at = now()->getTimestampMs();
            }
            $key = hash('sha256', $id.':'.$run->version.':sample:'.$at);
            $previous = DB::table('workflow_actions')->where('workflow_id', $id)->where('idempotency_key', $key)->first();
            if ($previous !== null && in_array($previous->state, ['failed', 'cancelled'], true)) {
                $at = max($at + $policy['sample_seconds'] * 1000, now()->getTimestampMs());
                $key = hash('sha256', $id.':'.$run->version.':sample:'.$at);
            }
            app(WorkflowScheduler::class)->schedule($id, 'sample', ['sample_at_ms' => $at], $key, Carbon::createFromTimestampMs($at));
        });
    }
}
