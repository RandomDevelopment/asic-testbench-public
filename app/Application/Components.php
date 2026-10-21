<?php

namespace App\Application;

use App\Domain\CanonicalJson;
use App\Domain\ComponentEvidence;
use App\Domain\TelemetrySample;
use App\Domain\WorkflowFailure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class Components
{
    public function extract(string $sampleId, ?\stdClass $action = null): string
    {
        return DB::transaction(function () use ($sampleId, $action): string {
            if ($action !== null) {
                DB::table('identity_registry')->where('id', 1)->lockForUpdate()->first();
                $claim = DB::table('workflow_actions')->where('id', $action->id)->lockForUpdate()->first();
                if ($claim === null || $claim->operation !== 'sample' || $claim->state !== 'running' || $claim->attempt_token !== $action->attempt_token || Carbon::parse($claim->attempt_deadline_at)->lessThanOrEqualTo(now()) || DB::table('workflow_action_cancellations')->where('action_id', $action->id)->exists()) {
                    throw new WorkflowFailure('stale');
                }
            }
            $sample = DB::table('telemetry_samples')->where('id', $sampleId)->lockForUpdate()->first();
            if ($sample === null) {
                throw new WorkflowFailure('unavailable');
            }
            if ($action !== null && ($sample->action_id !== $action->id || $sample->workflow_id !== $action->workflow_id || $sample->workflow_version !== $action->workflow_version)) {
                throw new WorkflowFailure('stale');
            }
            if ($action !== null && ($sample->parser_version !== TelemetrySample::PARSER || $sample->schema_version !== TelemetrySample::VERSION)) {
                throw new WorkflowFailure('unsupported');
            }
            $run = DB::table('workflow_runs')->where('id', $sample->workflow_id)->first();
            if ($run === null || $run->id !== $sample->workflow_id || $sample->profile_version_id !== $run->profile_version_id || ! in_array($sample->ordering, ['ordered', 'duplicate', 'conflicting', 'out_of_order'], true)) {
                throw new WorkflowFailure('malformed_result');
            }
            if ($action !== null && ($run->version !== $action->workflow_version || $run->outcome !== null || ! in_array($run->state, ['resuming', 'stabilizing', 'testing'], true))) {
                throw new WorkflowFailure('stale');
            }
            $measurement = app(Telemetry::class)->document($sample);
            $previous = DB::table('component_evidence')->where('sample_id', $sampleId)->where('parser_version', ComponentEvidence::PARSER)->first();
            if ($previous !== null) {
                if ($previous->parser_version !== ComponentEvidence::PARSER || $previous->schema_version !== ComponentEvidence::VERSION) {
                    throw new WorkflowFailure('unsupported');
                }
                $this->document($previous);

                return $previous->id;
            }
            $policy = app(Profiles::class)->configuration($run->profile_version_id)['test_policy'];
            $raw = DB::table('telemetry_artifacts')->where('id', $sample->artifact_id)->first();
            $parsed = ComponentEvidence::parse($raw->raw, $raw->source_at_ms, $measurement['collected_at_ms'], $policy['max_gap_seconds'] * 1000, $sample->ordering);
            $parsed += ['raw_ref' => 'telemetry-artifacts/'.$raw->id, 'sample_id' => $sampleId, 'profile_version_id' => $sample->profile_version_id, 'agent_version' => $raw->agent_version, 'source_class' => $raw->source_class];
            $document = CanonicalJson::encode($parsed);
            $id = (string) Str::ulid();
            DB::table('component_evidence')->insert(['id' => $id, 'sample_id' => $sampleId, 'artifact_id' => $raw->id, 'schema_version' => ComponentEvidence::VERSION, 'parser_version' => ComponentEvidence::PARSER, 'document' => $document, 'content_hash' => hash('sha256', $document), 'recorded_at' => now()]);

            $this->document(DB::table('component_evidence')->where('id', $id)->first());

            return $id;
        });
    }

    /** @return array<string, mixed> */
    public function document(\stdClass $row): array
    {
        $sample = DB::table('telemetry_samples')->where('id', $row->sample_id)->first();
        $raw = DB::table('telemetry_artifacts')->where('id', $row->artifact_id)->first();
        $run = $sample === null ? null : DB::table('workflow_runs')->where('id', $sample->workflow_id)->first();

        return $this->documentFromRows($row, $sample, $raw, $run);
    }

    /** @param array<string, mixed>|null $measurement
     * @param  array<string, mixed>|null  $policy
     * @return array<string, mixed>
     */
    public function documentFromRows(\stdClass $row, ?\stdClass $sample, ?\stdClass $raw, ?\stdClass $run, ?array $measurement = null, ?array $policy = null): array
    {
        if ($sample === null || $sample->id !== $row->sample_id || $sample->artifact_id !== $row->artifact_id || $raw === null || $raw->id !== $row->artifact_id || $raw->workflow_id !== $sample->workflow_id || $raw->action_id !== $sample->action_id || $sample->source_at_ms !== $raw->source_at_ms || ! hash_equals($row->content_hash, hash('sha256', $row->document)) || ! hash_equals($raw->content_hash, hash('sha256', $raw->raw))) {
            throw new WorkflowFailure('malformed_result');
        }
        if ($run === null || $run->id !== $sample->workflow_id || $sample->profile_version_id !== $run->profile_version_id || ! in_array($sample->ordering, ['ordered', 'duplicate', 'conflicting', 'out_of_order'], true)) {
            throw new WorkflowFailure('malformed_result');
        }
        $measurement ??= app(Telemetry::class)->document($sample);
        if ($row->parser_version === ComponentEvidence::PARSER && $row->schema_version !== ComponentEvidence::VERSION) {
            throw new WorkflowFailure('unsupported');
        }
        try {
            $shape = CanonicalJson::decode($row->document, false);
            $document = json_decode($row->document, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException $failure) {
            throw new WorkflowFailure('malformed_result', previous: $failure);
        }
        if (! is_object($shape) || ! is_array($shape->facts ?? null) || array_filter($shape->facts, fn ($fact) => ! is_object($fact)) || ! is_object($shape->groups ?? null) || ! is_array($shape->warnings ?? null) || ! is_object($shape->location ?? null) || ! is_object($shape->location->identify_light ?? null) || ! is_array($shape->location->warnings ?? null)) {
            throw new WorkflowFailure('malformed_result');
        }
        if (! is_array($document) || ! is_array($document['facts'] ?? null) || ! array_is_list($document['facts']) || ! is_array($document['location']['identify_light'] ?? null)) {
            throw new WorkflowFailure('malformed_result');
        }
        if (($document['ordering'] ?? null) !== $sample->ordering || ($document['sample_id'] ?? null) !== $row->sample_id || ($document['raw_ref'] ?? null) !== 'telemetry-artifacts/'.$row->artifact_id || ($document['profile_version_id'] ?? null) !== $sample->profile_version_id || ($document['raw_sha256'] ?? null) !== $raw->content_hash || ($document['parser_version'] ?? null) !== $row->parser_version || ($document['schema_version'] ?? null) !== $row->schema_version) {
            throw new WorkflowFailure('malformed_result');
        }

        foreach (['source_at_ms' => $raw->source_at_ms, 'collected_at_ms' => Carbon::parse($raw->collected_at)->getTimestampMs(), 'agent_version' => $raw->agent_version, 'source_class' => $raw->source_class] as $field => $expected) {
            if (($document[$field] ?? null) !== $expected || ($measurement[$field] ?? null) !== $expected) {
                throw new WorkflowFailure('malformed_result');
            }
        }
        if (! is_array($document['groups'] ?? null)) {
            throw new WorkflowFailure('malformed_result');
        }
        foreach ($document['groups'] as $group => $state) {
            if (! is_string($group) || ! is_string($state)) {
                throw new WorkflowFailure('malformed_result');
            }
        }
        foreach ([$document['warnings'] ?? null, $document['location']['warnings'] ?? null] as $warnings) {
            if (! is_array($warnings) || ! array_is_list($warnings) || array_filter($warnings, fn ($warning) => ! is_string($warning))) {
                throw new WorkflowFailure('malformed_result');
            }
        }
        foreach ([...$document['facts'], $document['location']['identify_light']] as $fact) {
            if (! is_array($fact) || ($fact['source_at_ms'] ?? null) !== $raw->source_at_ms || ! array_key_exists('value', $fact) || ! array_key_exists('unit', $fact) || ($fact['unit'] !== null && ! is_string($fact['unit']))) {
                throw new WorkflowFailure('malformed_result');
            }
            foreach (['component', 'kind', 'field', 'state', 'path'] as $field) {
                if (! is_string($fact[$field] ?? null)) {
                    throw new WorkflowFailure('malformed_result');
                }
            }
        }
        if ($row->parser_version === ComponentEvidence::PARSER) {
            try {
                $policy ??= app(Profiles::class)->configuration($run->profile_version_id)['test_policy'];
            } catch (ValidationException $failure) {
                throw new WorkflowFailure('malformed_result', previous: $failure);
            }
            $expected = ComponentEvidence::parse($raw->raw, $raw->source_at_ms, $measurement['collected_at_ms'], $policy['max_gap_seconds'] * 1000, $sample->ordering);
            $expected += ['raw_ref' => 'telemetry-artifacts/'.$raw->id, 'sample_id' => $sample->id, 'profile_version_id' => $sample->profile_version_id, 'agent_version' => $raw->agent_version, 'source_class' => $raw->source_class];
            if (CanonicalJson::encode($document) !== CanonicalJson::encode($expected)) {
                throw new WorkflowFailure('malformed_result');
            }
        }

        return $document;
    }

    /** @param array<string, mixed> $source */
    public function recorded(string $sampleId, array $source): string
    {
        $reference = $source['component'] ?? null;
        if (! is_array($reference) || ! is_string($reference['ref'] ?? null) || ! str_starts_with($reference['ref'], 'component-evidence/')) {
            throw new WorkflowFailure('malformed_result');
        }
        $row = DB::table('component_evidence')->where('id', substr($reference['ref'], strlen('component-evidence/')))->where('sample_id', $sampleId)->first();
        if ($row === null || $reference['ref'] !== 'component-evidence/'.$row->id || $row->sample_id !== $sampleId || $row->content_hash !== ($reference['sha256'] ?? null)) {
            throw new WorkflowFailure('malformed_result');
        }
        $this->document($row);

        return $row->id;
    }
}
