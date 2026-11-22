<?php

namespace App\Application;

use App\Domain\CanonicalJson;
use App\Domain\ComponentEvidence;
use App\Domain\TargetManifest;
use App\Domain\TelemetrySample;
use App\Domain\TestEvaluator;
use App\Domain\TestTiming;
use App\Domain\WorkflowFailure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class Evaluations
{
    /** @return array<string, mixed> */
    public function assess(\stdClass $action, \stdClass $run, string $phase, bool $final): array
    {
        return DB::transaction(function () use ($action, $run, $phase, $final): array {
            DB::table('identity_registry')->where('id', 1)->lockForUpdate()->first();
            $current = DB::table('workflow_runs')->where('id', $run->id)->lockForUpdate()->first();
            $claim = DB::table('workflow_actions')->where('id', $action->id)->lockForUpdate()->first();
            if ($current === null || $claim === null || $current->version !== $action->workflow_version || $current->outcome !== null || $claim->state !== 'running' || $claim->attempt_token !== $action->attempt_token || Carbon::parse($claim->attempt_deadline_at)->lessThanOrEqualTo(now())) {
                throw new WorkflowFailure('stale');
            }
            $saved = DB::table('test_evaluations')->where('action_id', $action->id)->where('phase', $phase)->where('evaluator_version', TestEvaluator::VERSION)->first();
            if ($saved !== null) {
                return $this->document($saved)['result'] + ['evaluation_id' => $saved->id, 'evaluation_sha256' => $saved->content_hash];
            }
            $configuration = app(Profiles::class)->configuration($run->profile_version_id);
            $policy = $configuration['test_policy'];
            $timingRow = DB::table('test_timing_events')->where('workflow_id', $run->id)->orderByDesc('sequence')->first();
            $timing = $timingRow === null ? TestTiming::initial($policy) : app(TimedTests::class)->document($timingRow)['state'];
            $samples = $components = $refs = [];
            $query = DB::table('telemetry_samples')->where('workflow_id', $run->id)->where('parser_version', TelemetrySample::PARSER)->where('schema_version', TelemetrySample::VERSION);
            $artifacts = DB::table('telemetry_artifacts')->where('workflow_id', $run->id);
            if (in_array($phase, ['interval', 'sample'], true) && $timing['started_at_ms'] === null) {
                $query->where('action_id', $action->id);
                $artifacts->where('action_id', $action->id);
            } elseif ($timing['startup_at_ms'] !== null || $timing['started_at_ms'] !== null) {
                $evidenceSince = $timing['startup_at_ms'] ?? $timing['stabilizing_at_ms'] ?? $timing['started_at_ms'];
                $capturedSince = Carbon::createFromTimestampMs($evidenceSince)->format('Y-m-d H:i:s.v');
                $artifacts->where(fn ($rows) => $rows->where('source_at_ms', '>=', $evidenceSince)->orWhere('collected_at', '>=', $capturedSince));
                $query->whereIn('artifact_id', (clone $artifacts)->select('id'));
            }
            $selected = $query->select(['id', 'artifact_id', 'content_hash', DB::raw('OCTET_LENGTH(document) as input_bytes')])->orderBy('source_at_ms')->orderBy('artifact_id')->limit(513)->get();
            $componentRows = DB::table('component_evidence')->whereIn('sample_id', $selected->pluck('id'))->where('parser_version', TestEvaluator::COMPONENT_PARSER)->where('schema_version', ComponentEvidence::VERSION)->select(['id', 'sample_id', 'content_hash', DB::raw('OCTET_LENGTH(document) as input_bytes')])->orderBy('sample_id')->orderBy('id')->get();
            $sampleOrder = $selected->pluck('id')->flip();
            $componentRows = $componentRows->sort(fn ($a, $b) => [$sampleOrder[$a->sample_id], $a->id] <=> [$sampleOrder[$b->sample_id], $b->id])->values();
            $rawInputBytes = (int) DB::table('telemetry_artifacts')->whereIn('id', $selected->pluck('artifact_id'))->sum(DB::raw('OCTET_LENGTH(raw)'));
            $inputBytes = $rawInputBytes + (int) $selected->sum('input_bytes') + (int) $componentRows->sum('input_bytes');
            $limitExceeded = $selected->count() > 512 || $inputBytes > TestEvaluator::MAX_INPUT_BYTES;
            $artifactCount = $artifacts->count();
            $missing = $artifactCount !== $selected->count();
            $sampleRows = $artifactRows = $actionRows = $interpretationRows = collect();
            if (! $limitExceeded) {
                $sampleRows = DB::table('telemetry_samples')->whereIn('id', $selected->pluck('id'))->get()->keyBy('id');
                $artifactRows = DB::table('telemetry_artifacts')->whereIn('id', $selected->pluck('artifact_id'))->select(['id', 'workflow_id', 'action_id', 'raw', 'content_hash', 'source_at_ms', 'collected_at', 'agent_version', 'source_class'])->get()->keyBy('id');
                $actionRows = DB::table('workflow_actions')->whereIn('id', $sampleRows->pluck('action_id'))->get()->keyBy('id');
                $interpretationRows = DB::table('component_evidence')->whereIn('id', $componentRows->pluck('id'))->get()->keyBy('id');
            }
            $measurements = [];
            foreach ($selected as $row) {
                $refs[] = ['ref' => 'telemetry-samples/'.$row->id, 'sha256' => $row->content_hash];
                if (Carbon::parse($action->attempt_deadline_at)->lessThanOrEqualTo(now())) {
                    throw new WorkflowFailure('timeout', noEffect: true);
                }
                if (! $limitExceeded) {
                    $sample = $sampleRows->get($row->id);
                    if ($sample === null || $sample->content_hash !== $row->content_hash) {
                        $missing = true;

                        continue;
                    }
                    $measurement = app(Telemetry::class)->documentFromRows($sample, $artifactRows->get($sample->artifact_id), $actionRows->get($sample->action_id));
                    $measurements[$sample->id] = $measurement;
                    $samples[] = $measurement + ['id' => $row->id];
                }
            }
            foreach ($componentRows as $row) {
                $refs[] = ['ref' => 'component-evidence/'.$row->id, 'sha256' => $row->content_hash];
                if (Carbon::parse($action->attempt_deadline_at)->lessThanOrEqualTo(now())) {
                    throw new WorkflowFailure('timeout', noEffect: true);
                }
                if (! $limitExceeded) {
                    $component = $interpretationRows->get($row->id);
                    if ($component === null || $component->content_hash !== $row->content_hash) {
                        $missing = true;

                        continue;
                    }
                    $components[] = app(Components::class)->documentFromRows($component, $sampleRows->get($component->sample_id), $artifactRows->get($component->artifact_id), $current, $measurements[$component->sample_id] ?? [], $policy) + ['id' => $row->id];
                }
            }
            $identity = app(WorkflowExecutor::class)->identityMatches($current);
            $configProof = $this->configurationProof($run, $configuration);
            $identity = $identity && $configProof['identity_verified'];
            $evaluatedSamples = $samples;
            $evaluatedComponents = $components;
            foreach ($samples as $sample) {
                $observed = $sample['target_identity'] ?? null;
                $pools = $sample['fields']['pools'];
                if (! is_array($observed) || ($observed['settings_hash'] ?? null) !== TargetManifest::payloadHash($configuration['settings'], (string) config('app.key'))) {
                    $configProof['verified'] = false;
                    $configProof['reason'] = 'settings_evidence_conflict';
                    $configProof['conflicting_sample_id'] = $sample['id'];
                    break;
                }
                $observedPoolHash = $observed['pools_hash'] ?? null;
                if (! is_string($observedPoolHash) || $pools['state'] !== 'present' || TargetManifest::payloadHash($pools['value'], (string) config('app.key')) !== $observedPoolHash || $observedPoolHash !== TargetManifest::payloadHash($configuration['pools'], (string) config('app.key'))) {
                    $configProof['verified'] = false;
                    $configProof['reason'] = 'pool_evidence_conflict';
                    $configProof['conflicting_sample_id'] = $sample['id'];
                    break;
                }
            }
            $result = TestEvaluator::evaluate($policy, $timing, $evaluatedSamples, $evaluatedComponents, $identity, $configProof['verified'], $final, $limitExceeded, $missing);
            $document = CanonicalJson::encode(['evaluator_version' => TestEvaluator::VERSION, 'profile_version_id' => $run->profile_version_id, 'workflow_version' => $run->version, 'phase' => $phase, 'final' => $final, 'policy' => $policy, 'timing_id' => $timingRow?->id, 'timing_sha256' => $timingRow?->content_hash, 'input_refs' => $refs, 'inputs' => ['timing' => $timing, 'input_bytes' => $inputBytes, 'raw_input_bytes' => $rawInputBytes, 'raw_capture_count' => $artifactCount, 'selected_sample_count' => $selected->count(), 'evidence_limit_exceeded' => $limitExceeded, 'evidence_missing' => $missing, 'identity_verified' => $identity, 'configuration_proof' => $configProof], 'result' => $result]);
            if (Carbon::parse($action->attempt_deadline_at)->lessThanOrEqualTo(now())) {
                throw new WorkflowFailure('timeout', noEffect: true);
            }
            $id = (string) Str::ulid();
            app(WorkflowLeases::class)->run($current->lease_claim_id, $current->mac_fence, $current->slot_fence, function () use ($id, $run, $action, $phase, $result, $document): void {
                DB::table('test_evaluations')->insert(['id' => $id, 'workflow_id' => $run->id, 'action_id' => $action->id, 'profile_version_id' => $run->profile_version_id, 'workflow_version' => $run->version, 'phase' => $phase, 'evaluator_version' => TestEvaluator::VERSION, 'outcome' => $result['outcome'], 'document' => $document, 'content_hash' => hash('sha256', $document), 'recorded_at' => now()]);
            });

            return $result + ['evaluation_id' => $id, 'evaluation_sha256' => hash('sha256', $document)];
        });
    }

    /** @param array<string, mixed> $configuration
     * @return array<string, mixed>
     */
    private function configurationProof(\stdClass $run, array $configuration): array
    {
        $latest = DB::table('telemetry_artifacts')->where('workflow_id', $run->id)->orderByDesc('collected_at')->orderByDesc('id')->first();
        if ($latest === null) {
            return ['verified' => false, 'identity_verified' => false, 'reason' => 'fresh_observation_missing'];
        }
        $provenance = json_decode($latest->provenance, true, flags: JSON_THROW_ON_ERROR);
        $reference = $provenance['observation_artifact'] ?? null;
        if (! is_array($reference) || ($provenance['observation_api_version'] ?? null) !== '1.1' || ! is_string($reference['ref'] ?? null) || ! str_starts_with($reference['ref'], 'target-read-artifacts/')) {
            return ['verified' => false, 'identity_verified' => false, 'reason' => 'fresh_observation_missing'];
        }
        $row = DB::table('target_read_artifacts')->where('id', substr($reference['ref'], strlen('target-read-artifacts/')))->where('workflow_id', $run->id)->where('operation', 'observation')->first();
        if ($row === null || $row->content_hash !== ($reference['sha256'] ?? null) || ! hash_equals($row->content_hash, hash('sha256', $row->document)) || abs(Carbon::parse($row->recorded_at)->getTimestampMs() - $latest->source_at_ms) > $configuration['test_policy']['max_gap_seconds'] * 1000) {
            return ['verified' => false, 'identity_verified' => false, 'reason' => 'fresh_observation_invalid'];
        }
        $data = json_decode($row->document, true, flags: JSON_THROW_ON_ERROR);
        $snapshot = json_decode($run->target_snapshot, true, flags: JSON_THROW_ON_ERROR);
        $expected = $snapshot['identity'] + ['ip_address' => $data['ip_address'], 'firmware_family' => $data['firmware_family'], 'firmware_version' => $data['firmware_version']];
        $identity = true;
        try {
            TargetManifest::assertMatches($expected, $data);
        } catch (WorkflowFailure) {
            $identity = false;
        }
        // Nonempty templates need the separately approved configuration-stage binding.
        $empty = $configuration['pools'] === [] && $configuration['settings'] === [];
        $emptyHash = TargetManifest::payloadHash([], (string) config('app.key'));
        $verified = $identity && $empty && $data['firmware_family'] === $snapshot['firmware_family'] && $data['firmware_version'] === $snapshot['firmware_version'] && ($data['pools_hash'] ?? null) === $emptyHash && ($data['settings_hash'] ?? null) === $emptyHash;

        return ['verified' => $verified, 'identity_verified' => $identity, 'observation_id' => $row->id, 'observation_sha256' => $row->content_hash, 'readback' => array_intersect_key($data, array_flip(['mac_address', 'serial_number', 'model', 'firmware_family', 'firmware_version', 'pools_hash', 'settings_hash'])), 'reason' => ! $identity ? 'identity_conflict' : ($verified ? 'configuration_verified' : 'configuration_binding_missing')];
    }

    /** @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    public function transition(array $result): array
    {
        return ['state' => 'finalizing', 'reason' => $result['outcome'] === 'CONTAMINATED' ? 'continuity_lost' : (in_array('identity_conflict', array_column($result['faults'], 'code'), true) ? 'identity_conflict' : ($result['terminal'] ? 'terminal_fault' : (array_intersect(['no_start', 'startup_deadline'], array_column($result['faults'], 'code')) !== [] ? 'timeout' : 'stage_verified'))), 'outcome' => $result['outcome'], 'safety_state' => null, 'evaluation_id' => $result['evaluation_id'], 'evaluation_sha256' => $result['evaluation_sha256']];
    }

    /** @return array<string, mixed> */
    public function document(\stdClass $row): array
    {
        if (! hash_equals($row->content_hash, hash('sha256', $row->document))) {
            throw new WorkflowFailure('malformed_result');
        }

        $document = json_decode($row->document, true, flags: JSON_THROW_ON_ERROR);
        if ($document['evaluator_version'] !== $row->evaluator_version || $document['result']['outcome'] !== $row->outcome || $document['profile_version_id'] !== $row->profile_version_id) {
            throw new WorkflowFailure('malformed_result');
        }

        return $document;
    }

    /** @param array<string, mixed> $document
     * @return array<string, mixed>
     */
    public function inputs(array $document): array
    {
        $inputs = $document['inputs'];
        if (isset($inputs['samples'], $inputs['components'])) {
            return $inputs;
        }
        $inputs['samples'] = $inputs['components'] = [];
        if ($inputs['evidence_limit_exceeded'] || $document['input_refs'] === []) {
            return $inputs;
        }
        $ids = ['telemetry-samples' => [], 'component-evidence' => []];
        foreach ($document['input_refs'] as $reference) {
            [$kind, $id] = explode('/', $reference['ref'], 2);
            if (! array_key_exists($kind, $ids)) {
                throw new WorkflowFailure('malformed_result');
            }
            $ids[$kind][] = $id;
        }
        $components = DB::table('component_evidence')->whereIn('id', $ids['component-evidence'])->get()->keyBy('id');
        $samples = DB::table('telemetry_samples')->whereIn('id', array_merge($ids['telemetry-samples'], $components->pluck('sample_id')->all()))->get()->keyBy('id');
        $artifacts = DB::table('telemetry_artifacts')->whereIn('id', $samples->pluck('artifact_id'))->get()->keyBy('id');
        $actions = DB::table('workflow_actions')->whereIn('id', $samples->pluck('action_id'))->get()->keyBy('id');
        $runs = DB::table('workflow_runs')->whereIn('id', $samples->pluck('workflow_id'))->get()->keyBy('id');
        $measurements = $policies = [];
        foreach ($document['input_refs'] as $reference) {
            [$kind, $id] = explode('/', $reference['ref'], 2);
            $row = ($kind === 'telemetry-samples' ? $samples : $components)->get($id);
            if ($row === null || $row->content_hash !== $reference['sha256']) {
                throw new WorkflowFailure('malformed_result');
            }
            $sample = $kind === 'telemetry-samples' ? $row : $samples->get($row->sample_id);
            if ($sample === null) {
                throw new WorkflowFailure('malformed_result');
            }
            $measurement = $measurements[$sample->id] ??= app(Telemetry::class)->documentFromRows($sample, $artifacts->get($sample->artifact_id), $actions->get($sample->action_id));
            if ($kind === 'telemetry-samples') {
                $inputs['samples'][] = $measurement + ['id' => $row->id];

                continue;
            }
            $run = $runs->get($sample->workflow_id);
            $policy = null;
            if ($run !== null && $row->parser_version === ComponentEvidence::PARSER) {
                try {
                    $policy = $policies[$run->profile_version_id] ??= app(Profiles::class)->configuration($run->profile_version_id)['test_policy'];
                } catch (ValidationException $failure) {
                    throw new WorkflowFailure('malformed_result', previous: $failure);
                }
            }
            $inputs['components'][] = app(Components::class)->documentFromRows($row, $sample, $artifacts->get($row->artifact_id), $run, $measurement, $policy) + ['id' => $row->id];
        }

        return $inputs;
    }

    public function schedule(string $id): void
    {
        DB::transaction(function () use ($id): void {
            DB::table('identity_registry')->where('id', 1)->lockForUpdate()->first();
            $run = DB::table('workflow_runs')->where('id', $id)->lockForUpdate()->first();
            if ($run === null || $run->state !== 'evaluation' || $run->outcome !== null) {
                return;
            }
            if (DB::table('workflow_actions')->where('workflow_id', $id)->where('workflow_version', $run->version)->where('operation', 'evaluate')->where('state', 'failed')->exists()) {
                return;
            }
            $cancelled = DB::table('workflow_actions')->where('workflow_id', $id)->where('workflow_version', $run->version)->where('operation', 'evaluate')->where('state', 'cancelled')->count();
            $key = hash('sha256', $id.':'.$run->version.':evaluate:'.$cancelled);
            $existing = DB::table('workflow_actions')->where('workflow_id', $id)->where('idempotency_key', $key)->first();
            app(WorkflowScheduler::class)->schedule($id, 'evaluate', [], $key, $existing === null ? Carbon::now() : Carbon::parse($existing->due_at));
        });
    }
}
