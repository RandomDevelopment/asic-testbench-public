<?php

namespace App\Application;

use App\Domain\CanonicalJson;
use App\Domain\TargetManifest;
use App\Domain\TelemetrySample;
use App\Domain\TestTiming;
use App\Domain\WorkflowFailure;
use App\Infrastructure\Firmware\ReplayFirmware;
use App\Infrastructure\MinerAgent\ReplayTelemetry;
use App\Models\User;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

class Telemetry
{
    /** @return array<string, mixed> */
    public function execute(\stdClass $action, \stdClass $run, int $remainingMs, Closure $cancelled): array
    {
        $committed = DB::table('test_timing_events')->where('workflow_id', $run->id)->where('idempotency_key', hash('sha256', $action->id))->first();
        if ($committed !== null) {
            $evidence = $this->committedEvidence($action, $committed);

            $progress = app(TimedTests::class)->result($run, $committed->id);
            if ($progress['outcome'] !== null) {
                $progress = app(Evaluations::class)->transition(app(Evaluations::class)->assess($action, $run, 'recovery', true));
            }

            return $progress + $evidence;
        }
        $existing = DB::table('telemetry_samples')->where('action_id', $action->id)->where('parser_version', TelemetrySample::PARSER)->where('schema_version', TelemetrySample::VERSION)->first();
        $raw = $existing === null ? DB::table('telemetry_artifacts')->where('action_id', $action->id)->first() : null;
        $capture = $existing === null ? ($raw === null ? app(ReplayTelemetry::class)->collect($run->id, $remainingMs, $cancelled) : ['raw' => $raw->raw, 'observed_at_ms' => $raw->source_at_ms, 'agent_version' => $raw->agent_version, 'source_class' => $raw->source_class, 'provenance' => json_decode($raw->provenance, true, flags: JSON_THROW_ON_ERROR)]) : null;
        if ($cancelled()) {
            throw new WorkflowFailure('cancelled', noEffect: true);
        }
        $id = $capture === null ? $existing->id : $this->store($action, $run, $capture);
        $sample = DB::table('telemetry_samples')->where('id', $id)->first();
        $document = $this->document($sample);
        $componentId = app(Components::class)->extract($id, $action);
        if ($sample->ordering === 'duplicate') {
            $watchdog = app(TimedTests::class)->watchdog($action, $run);

            $progress = $watchdog === null ? ['state' => null, 'reason' => 'stage_verified', 'outcome' => null, 'safety_state' => null] : app(TimedTests::class)->result($run, $watchdog);
            if ($progress['outcome'] !== null) {
                $progress = app(Evaluations::class)->transition(app(Evaluations::class)->assess($action, $run, 'watchdog', true));
            }

            return $progress + ['sample_id' => $id, 'sample_sha256' => $sample->content_hash, 'component_id' => $componentId, 'component_sha256' => DB::table('component_evidence')->where('id', $componentId)->value('content_hash')];
        }
        $assessment = app(Evaluations::class)->assess($action, $run, 'sample', false);
        if ($assessment['outcome'] !== null) {
            return app(Evaluations::class)->transition($assessment) + ['sample_id' => $id, 'sample_sha256' => $sample->content_hash, 'component_id' => $componentId, 'component_sha256' => DB::table('component_evidence')->where('id', $componentId)->value('content_hash')];
        }

        $fields = $document['fields'];
        $facts = ['complete' => $sample->ordering === 'ordered' && $assessment['eligible']];
        foreach (['mining', 'paused', 'hashrate_ths', 'power_w'] as $name) {
            $facts[$name] = $fields[$name]['value'];
        }
        $facts['accepted_shares'] = $fields['shares']['state'] === 'present' ? $fields['shares']['value']['accepted'] : null;
        $timing = app(TimedTests::class)->record($run->id, $run->version, hash('sha256', $action->id), $sample->ordering === 'ordered' ? $sample->source_at_ms : $document['collected_at_ms'], $facts, ['ref' => 'telemetry-samples/'.$id, 'sha256' => $sample->content_hash, 'component' => ['ref' => 'component-evidence/'.$componentId, 'sha256' => DB::table('component_evidence')->where('id', $componentId)->value('content_hash')]], $action);

        $progress = app(TimedTests::class)->result($run, $timing);
        if ($progress['outcome'] !== null) {
            return app(Evaluations::class)->transition(app(Evaluations::class)->assess($action, $run, 'interval', false)) + ['sample_id' => $id, 'sample_sha256' => $sample->content_hash, 'component_id' => $componentId, 'component_sha256' => DB::table('component_evidence')->where('id', $componentId)->value('content_hash')];
        }

        return $progress + ['sample_id' => $id, 'sample_sha256' => $sample->content_hash, 'component_id' => $componentId, 'component_sha256' => DB::table('component_evidence')->where('id', $componentId)->value('content_hash')];
    }

    /** @return array<string, mixed> */
    public function committedEvidence(\stdClass $action, \stdClass $timing): array
    {
        if ($timing->workflow_id !== $action->workflow_id || $timing->workflow_version !== $action->workflow_version || $timing->idempotency_key !== hash('sha256', $action->id)) {
            throw new WorkflowFailure('malformed_result');
        }
        $document = app(TimedTests::class)->document($timing);
        $input = $document['input'] ?? null;
        if (! is_array($input)) {
            throw new WorkflowFailure('malformed_result');
        }
        if (array_key_exists('kind', $input)) {
            $required = ['kind', 'action_id', 'checked_at_ms', 'prior_id', 'prior_sha256'];
            if (array_diff($required, array_keys($input)) !== [] || array_diff(array_keys($input), [...$required, 'source']) !== [] || $input['kind'] !== 'watchdog' || $input['action_id'] !== $action->id || ! is_int($input['checked_at_ms']) || $input['checked_at_ms'] < 0) {
                throw new WorkflowFailure('malformed_result');
            }
            if (! (($input['prior_id'] === null && $input['prior_sha256'] === null) || (is_string($input['prior_id']) && $input['prior_id'] !== '' && is_string($input['prior_sha256']) && preg_match('/^[a-f0-9]{64}$/D', $input['prior_sha256'])))) {
                throw new WorkflowFailure('malformed_result');
            }
        } else {
            $required = ['complete', 'mining', 'paused', 'hashrate_ths', 'power_w'];
            if (count($input) !== 3 || array_diff(array_keys($input), ['at_ms', 'facts', 'source']) !== [] || ! is_int($input['at_ms'] ?? null) || $input['at_ms'] < 0 || ! is_array($input['facts'] ?? null) || array_diff($required, array_keys($input['facts'])) !== [] || array_diff(array_keys($input['facts']), [...$required, 'accepted_shares']) !== []) {
                throw new WorkflowFailure('malformed_result');
            }
            foreach ($input['facts'] as $field => $value) {
                $valid = match ($field) {
                    'complete' => is_bool($value),
                    'mining', 'paused' => $value === null || is_bool($value),
                    'accepted_shares' => $value === null || (is_int($value) && $value >= 0),
                    default => $value === null || ((is_int($value) || is_float($value)) && is_finite((float) $value) && $value >= 0),
                };
                if (! $valid) {
                    throw new WorkflowFailure('malformed_result');
                }
            }
        }
        $source = $input['source'] ?? null;
        if ($source === null) {
            if (($input['kind'] ?? null) !== 'watchdog') {
                throw new WorkflowFailure('malformed_result');
            }

            return $action->operation === 'sample' ? ['legacy_sample_source_missing' => true] : [];
        }
        if (! is_array($source) || ! is_string($source['ref'] ?? null) || ! str_starts_with($source['ref'], 'telemetry-samples/')) {
            throw new WorkflowFailure('malformed_result');
        }
        $sample = DB::table('telemetry_samples')->where('id', substr($source['ref'], strlen('telemetry-samples/')))->where('action_id', $action->id)->where('workflow_id', $action->workflow_id)->first();
        if ($sample === null || $source['ref'] !== 'telemetry-samples/'.$sample->id || $sample->content_hash !== ($source['sha256'] ?? null) || $sample->profile_version_id !== $timing->profile_version_id) {
            throw new WorkflowFailure('malformed_result');
        }
        $this->document($sample);
        $evidence = ['sample_id' => $sample->id, 'sample_sha256' => $sample->content_hash];
        if (! array_key_exists('component', $source)) {
            // Pre-component timing remains immutable; recovery cannot invent its interpretation.
            return $evidence + ['legacy_component_reference_missing' => true];
        }

        return $evidence + ['component_id' => app(Components::class)->recorded($sample->id, $source), 'component_sha256' => $source['component']['sha256']];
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

        return DB::transaction(function () use ($action, $run, $capture): string {
            DB::table('identity_registry')->where('id', 1)->lockForUpdate()->first();
            $current = DB::table('workflow_runs')->where('id', $run->id)->lockForUpdate()->first();
            $claim = DB::table('workflow_actions')->where('id', $action->id)->lockForUpdate()->first();
            if ($current === null || $claim === null || $claim->state !== 'running' || $claim->attempt_token !== $action->attempt_token || $current->version !== $action->workflow_version || $current->outcome !== null || ! in_array($current->state, ['resuming', 'stabilizing', 'testing'], true) || Carbon::parse($claim->attempt_deadline_at)->lessThanOrEqualTo(now())) {
                throw new WorkflowFailure('stale');
            }
            $hash = hash('sha256', $capture['raw']);
            $existing = DB::table('telemetry_samples')->join('telemetry_artifacts', 'telemetry_artifacts.id', '=', 'telemetry_samples.artifact_id')->where('telemetry_samples.action_id', $action->id)->where('telemetry_samples.parser_version', TelemetrySample::PARSER)->where('telemetry_samples.schema_version', TelemetrySample::VERSION)->select('telemetry_samples.id', 'telemetry_artifacts.content_hash', 'telemetry_artifacts.source_at_ms')->first();
            if ($existing !== null) {
                if ($existing->content_hash !== $hash || $existing->source_at_ms !== $capture['observed_at_ms']) {
                    throw new WorkflowFailure('idempotency_conflict');
                }

                return $existing->id;
            }
            $retainedRaw = DB::table('telemetry_artifacts')->where('action_id', $action->id)->first();
            if ($retainedRaw !== null && ($retainedRaw->content_hash !== $hash || $retainedRaw->source_at_ms !== $capture['observed_at_ms'])) {
                throw new WorkflowFailure('idempotency_conflict');
            }
            $policy = app(Profiles::class)->configuration($run->profile_version_id)['test_policy'];
            if (($policy['version'] ?? null) !== TestTiming::VERSION) {
                throw new WorkflowFailure('unsupported');
            }
            $sameTimeHashes = DB::table('telemetry_artifacts')->where('workflow_id', $run->id)->where('source_at_ms', $capture['observed_at_ms'])->when($retainedRaw !== null, fn ($query) => $query->where('id', '!=', $retainedRaw->id))->pluck('content_hash')->all();
            $latestAt = DB::table('telemetry_samples')->where('workflow_id', $run->id)->max('source_at_ms');
            $ordering = $sameTimeHashes !== [] ? (array_diff($sameTimeHashes, [$hash]) === [] ? 'duplicate' : 'conflicting') : ($latestAt !== null && $capture['observed_at_ms'] < $latestAt ? 'out_of_order' : 'ordered');
            if ($retainedRaw !== null) {
                $ordering = DB::table('telemetry_samples')->where('artifact_id', $retainedRaw->id)->orderBy('sequence')->value('ordering') ?? $ordering;
            }
            $artifact = $retainedRaw->id ?? (string) Str::ulid();

            return app(WorkflowLeases::class)->run($current->lease_claim_id, $current->mac_fence, $current->slot_fence, function () use ($artifact, $run, $action, $capture, $hash, $ordering, $retainedRaw): string {
                if ($retainedRaw === null) {
                    DB::table('telemetry_artifacts')->insert(['id' => $artifact, 'workflow_id' => $run->id, 'action_id' => $action->id, 'source_class' => $capture['source_class'], 'agent_version' => $capture['agent_version'], 'source_at_ms' => $capture['observed_at_ms'], 'collected_at' => now()->format('Y-m-d H:i:s.v'), 'raw' => $capture['raw'], 'content_hash' => $hash, 'provenance' => CanonicalJson::encode($capture['provenance'])]);
                }
                $raw = DB::table('telemetry_artifacts')->where('id', $artifact)->first();

                return $this->interpret($raw, $action, $run, $ordering);
            });
        });
    }

    private function interpret(\stdClass $raw, \stdClass $action, \stdClass $run, string $ordering, ?int $actorId = null): string
    {
        if (! hash_equals($raw->content_hash, hash('sha256', $raw->raw))) {
            throw new WorkflowFailure('malformed_result');
        }
        $existing = DB::table('telemetry_samples')->where('artifact_id', $raw->id)->where('parser_version', TelemetrySample::PARSER)->where('schema_version', TelemetrySample::VERSION)->first();
        if ($existing !== null) {
            if ($existing->parser_version !== TelemetrySample::PARSER || $existing->schema_version !== TelemetrySample::VERSION) {
                throw new WorkflowFailure('unsupported');
            }
            $this->document($existing);

            return $existing->id;
        }
        $configuration = app(Profiles::class)->configuration($run->profile_version_id);
        $policy = $configuration['test_policy'];
        $capture = ['raw' => $raw->raw, 'observed_at_ms' => $raw->source_at_ms, 'agent_version' => $raw->agent_version, 'source_class' => $raw->source_class, 'provenance' => json_decode($raw->provenance, true, flags: JSON_THROW_ON_ERROR)];
        $input = json_decode($action->input, true, flags: JSON_THROW_ON_ERROR);
        $hash = $raw->content_hash;
        $collectedAt = Carbon::parse($raw->collected_at);
        $document = TelemetrySample::parse($capture['raw']);
        $artifact = $raw->id;
        $id = (string) Str::ulid();
        $document += ['artifact_id' => $artifact, 'raw_sha256' => $hash, 'source_at_ms' => $capture['observed_at_ms'], 'collected_at_ms' => $collectedAt->getTimestampMs(), 'agent_version' => $capture['agent_version'], 'source_class' => $capture['source_class'], 'profile_version_id' => $run->profile_version_id, 'ordering' => $ordering];
        if ($collectedAt->getTimestampMs() - $capture['observed_at_ms'] > $policy['max_gap_seconds'] * 1000) {
            $document['complete'] = false;
            $document['warnings'][] = 'stale_source';
        }
        foreach (['fixture_api_version', 'runtime_api_version', 'observation_api_version', 'observation_artifact', 'runtime_artifact'] as $required) {
            if (! array_key_exists($required, $capture['provenance'])) {
                $document['complete'] = false;
                $document['warnings'][] = 'missing_provenance:'.$required;
            }
        }
        foreach (['fixture_api_version' => 'synthetic-vnish-status-v1', 'runtime_api_version' => '1.1', 'observation_api_version' => '1.1'] as $required => $expected) {
            if (($capture['provenance'][$required] ?? null) !== $expected) {
                $document['complete'] = false;
                $document['warnings'][] = 'unsupported_provenance:'.$required;
            }
        }
        foreach (['runtime_artifact' => 'runtime_status', 'observation_artifact' => 'observation'] as $required => $operation) {
            $reference = $capture['provenance'][$required] ?? null;
            $read = is_array($reference) && is_string($reference['ref'] ?? null) && preg_match('#^target-read-artifacts/([0-7][0-9A-HJKMNP-TV-Z]{25})$#D', $reference['ref'], $match)
                ? DB::table('target_read_artifacts')->where('id', $match[1])->where('workflow_id', $run->id)->where('operation', $operation)->first() : null;
            if ($read === null || $read->content_hash !== ($reference['sha256'] ?? null) || ! hash_equals($read->content_hash, hash('sha256', $read->document))) {
                $document['complete'] = false;
                $document['warnings'][] = 'unsupported_provenance:'.$required;
            }
        }
        $reference = $capture['provenance']['observation_artifact'] ?? null;
        $read = is_array($reference) && is_string($reference['ref'] ?? null) ? DB::table('target_read_artifacts')->where('id', substr($reference['ref'], strlen('target-read-artifacts/')))->where('workflow_id', $run->id)->where('operation', 'observation')->first() : null;
        $identity = $read === null ? null : json_decode($read->document, true, flags: JSON_THROW_ON_ERROR);
        $document['target_identity'] = $identity;
        if ($identity !== null) {
            $snapshot = json_decode($run->target_snapshot, true, flags: JSON_THROW_ON_ERROR);
            try {
                $approved = app(ReplayFirmware::class)->currentExpected($run, $snapshot['identity'] + ['ip_address' => $identity['ip_address'], 'firmware_family' => $snapshot['firmware_family'], 'firmware_version' => $snapshot['firmware_version']]);
                $firmwareMatches = $identity['firmware_family'] === $approved['firmware_family'] && $identity['firmware_version'] === $approved['firmware_version'];
            } catch (WorkflowFailure) {
                $firmwareMatches = false;
            }
            if (! $firmwareMatches) {
                $document['complete'] = false;
                $document['warnings'][] = 'firmware_conflict';
            }
            $pools = $document['fields']['pools'];
            if ($configuration['pools'] !== []) {
                $document['complete'] = false;
                $document['warnings'][] = 'configuration_binding_missing';
            } elseif ($pools['state'] !== 'present' || TargetManifest::payloadHash($pools['value'], (string) config('app.key')) !== ($identity['pools_hash'] ?? null) || ($identity['pools_hash'] ?? null) !== TargetManifest::payloadHash([], (string) config('app.key'))) {
                $document['complete'] = false;
                $document['warnings'][] = 'pool_configuration_conflict';
            }
            $expected = $snapshot['identity'] + ['ip_address' => $identity['ip_address'], 'firmware_family' => $identity['firmware_family'], 'firmware_version' => $identity['firmware_version']];
            try {
                TargetManifest::assertMatches($expected, $identity);
            } catch (WorkflowFailure) {
                $document['complete'] = false;
                $document['warnings'][] = 'identity_conflict';
            }
        } else {
            $document['complete'] = false;
            $document['warnings'][] = 'identity_unverified';
        }
        $document['interpreted_by'] = $actorId;
        $encoded = CanonicalJson::encode($document);
        DB::table('telemetry_samples')->insert(['id' => $id, 'workflow_id' => $run->id, 'action_id' => $action->id, 'workflow_version' => $action->workflow_version, 'profile_version_id' => $run->profile_version_id, 'artifact_id' => $raw->id, 'source_at_ms' => $raw->source_at_ms, 'scheduled_at_ms' => $input['sample_at_ms'], 'schema_version' => TelemetrySample::VERSION, 'parser_version' => TelemetrySample::PARSER, 'ordering' => $ordering, 'document' => $encoded, 'content_hash' => hash('sha256', $encoded), 'recorded_at' => now()->format('Y-m-d H:i:s.v')]);

        return $id;
    }

    public function reparse(User $actor, string $artifactId): string
    {
        Gate::forUser($actor)->authorize('administrative-configuration');

        return DB::transaction(function () use ($actor, $artifactId): string {
            $raw = DB::table('telemetry_artifacts')->where('id', $artifactId)->lockForUpdate()->first();
            if ($raw === null) {
                throw new WorkflowFailure('unavailable');
            }
            $run = DB::table('workflow_runs')->where('id', $raw->workflow_id)->first();
            $action = DB::table('workflow_actions')->where('id', $raw->action_id)->first();
            $old = DB::table('telemetry_samples')->where('artifact_id', $artifactId)->orderBy('sequence')->first();
            if ($run === null || $action === null || $old === null) {
                throw new WorkflowFailure('malformed_result');
            }

            $id = $this->interpret($raw, $action, $run, $old->ordering, $actor->getKey());
            app(Components::class)->extract($id);

            return $id;
        });
    }

    /** @return array<string, mixed> */
    public function document(\stdClass $sample): array
    {
        $raw = DB::table('telemetry_artifacts')->where('id', $sample->artifact_id)->where('workflow_id', $sample->workflow_id)->first();
        $action = DB::table('workflow_actions')->where('id', $sample->action_id)->first();

        return $this->documentFromRows($sample, $raw, $action);
    }

    /** @return array<string, mixed> */
    public function documentFromRows(\stdClass $sample, ?\stdClass $raw, ?\stdClass $action): array
    {
        if ($action === null || $action->id !== $sample->action_id || $action->workflow_id !== $sample->workflow_id || $action->operation !== 'sample' || $action->workflow_version !== $sample->workflow_version || $raw === null || $raw->id !== $sample->artifact_id || $raw->workflow_id !== $sample->workflow_id || $sample->action_id !== $raw->action_id || $sample->source_at_ms !== $raw->source_at_ms || ! hash_equals($sample->content_hash, hash('sha256', $sample->document)) || ! hash_equals($raw->content_hash, hash('sha256', $raw->raw))) {
            throw new WorkflowFailure('malformed_result');
        }
        try {
            $document = CanonicalJson::decode($sample->document);
        } catch (\JsonException $failure) {
            throw new WorkflowFailure('malformed_result', previous: $failure);
        }
        if (! is_array($document) || ! is_array($document['fields'] ?? null) || ! is_array($document['warnings'] ?? null) || ! array_is_list($document['warnings']) || array_filter($document['warnings'], fn ($warning) => ! is_string($warning)) || ! is_bool($document['complete'] ?? null) || ! is_int($document['collected_at_ms'] ?? null) || ! is_string($document['source_class'] ?? null) || ! is_string($document['agent_version'] ?? null)) {
            throw new WorkflowFailure('malformed_result');
        }
        foreach ($document['fields'] as $name => $field) {
            if (! is_string($name) || ! is_array($field) || ! is_string($field['state'] ?? null) || ! array_key_exists('value', $field) || ! array_key_exists('unit', $field) || ($field['unit'] !== null && ! is_string($field['unit']))) {
                throw new WorkflowFailure('malformed_result');
            }
        }
        foreach (['source_at_ms' => $raw->source_at_ms, 'collected_at_ms' => Carbon::parse($raw->collected_at)->getTimestampMs(), 'agent_version' => $raw->agent_version, 'source_class' => $raw->source_class] as $field => $expected) {
            if (($document[$field] ?? null) !== $expected) {
                throw new WorkflowFailure('malformed_result');
            }
        }
        if (($document['raw_sha256'] ?? null) !== $raw->content_hash || ($document['parser_version'] ?? null) !== $sample->parser_version || ($document['schema_version'] ?? null) !== $sample->schema_version) {
            throw new WorkflowFailure('unsupported');
        }
        if ($sample->parser_version === TelemetrySample::PARSER) {
            if ($sample->schema_version !== TelemetrySample::VERSION) {
                throw new WorkflowFailure('unsupported');
            }
            $expected = TelemetrySample::parse($raw->raw);
            if (CanonicalJson::encode($document['fields']) !== CanonicalJson::encode($expected['fields'])) {
                throw new WorkflowFailure('malformed_result');
            }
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
            if (DB::table('workflow_actions')->where('workflow_id', $id)->where('workflow_version', $run->version)->where('operation', 'sample')->where('state', 'failed')->exists()) {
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
            $last = DB::table('telemetry_artifacts')->where('workflow_id', $id)->orderByDesc('collected_at')->orderByDesc('id')->first();
            $at = $last === null ? now()->getTimestampMs() : max($last->source_at_ms, Carbon::parse($last->collected_at)->getTimestampMs()) + $policy['sample_seconds'] * 1000;
            // An expired sampling slot is evidence of a gap, never an infinite redispatch.
            if ($at + 120000 <= now()->getTimestampMs()) {
                $at = now()->getTimestampMs();
            }
            $key = hash('sha256', $id.':'.$run->version.':sample:'.$at);
            $previous = DB::table('workflow_actions')->where('workflow_id', $id)->where('idempotency_key', $key)->first();
            while ($previous !== null && in_array($previous->state, ['failed', 'cancelled'], true)) {
                $at = max($at + $policy['sample_seconds'] * 1000, now()->getTimestampMs());
                $key = hash('sha256', $id.':'.$run->version.':sample:'.$at);
                $previous = DB::table('workflow_actions')->where('workflow_id', $id)->where('idempotency_key', $key)->first();
            }
            app(WorkflowScheduler::class)->schedule($id, 'sample', ['sample_at_ms' => $at], $key, Carbon::createFromTimestampMs($at));
        });
    }
}
