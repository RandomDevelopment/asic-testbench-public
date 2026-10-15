<?php

namespace App\Application;

use App\Domain\CanonicalJson;
use App\Domain\ComponentEvidence;
use App\Domain\WorkflowFailure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Components
{
    public function extract(string $sampleId): string
    {
        return DB::transaction(function () use ($sampleId): string {
            $sample = DB::table('telemetry_samples')->where('id', $sampleId)->lockForUpdate()->first();
            if ($sample === null) {
                throw new WorkflowFailure('unavailable');
            }
            $run = DB::table('workflow_runs')->where('id', $sample->workflow_id)->first();
            if ($run === null || $sample->profile_version_id !== $run->profile_version_id || ! in_array($sample->ordering, ['ordered', 'duplicate', 'conflicting', 'out_of_order'], true)) {
                throw new WorkflowFailure('malformed_result');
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

            return $id;
        });
    }

    /** @return array<string, mixed> */
    public function document(\stdClass $row): array
    {
        $sample = DB::table('telemetry_samples')->where('id', $row->sample_id)->first();
        $raw = DB::table('telemetry_artifacts')->where('id', $row->artifact_id)->first();
        if ($sample === null || $sample->artifact_id !== $row->artifact_id || $raw === null || $sample->source_at_ms !== $raw->source_at_ms || ! hash_equals($row->content_hash, hash('sha256', $row->document)) || ! hash_equals($raw->content_hash, hash('sha256', $raw->raw))) {
            throw new WorkflowFailure('malformed_result');
        }
        $run = DB::table('workflow_runs')->where('id', $sample->workflow_id)->first();
        if ($run === null || $sample->profile_version_id !== $run->profile_version_id || ! in_array($sample->ordering, ['ordered', 'duplicate', 'conflicting', 'out_of_order'], true)) {
            throw new WorkflowFailure('malformed_result');
        }
        $measurement = app(Telemetry::class)->document($sample);
        if ($row->parser_version === ComponentEvidence::PARSER && $row->schema_version !== ComponentEvidence::VERSION) {
            throw new WorkflowFailure('unsupported');
        }
        $document = json_decode($row->document, true, flags: JSON_THROW_ON_ERROR);
        if (($document['ordering'] ?? null) !== $sample->ordering || ($document['sample_id'] ?? null) !== $row->sample_id || ($document['raw_ref'] ?? null) !== 'telemetry-artifacts/'.$row->artifact_id || ($document['profile_version_id'] ?? null) !== $sample->profile_version_id || $document['raw_sha256'] !== $raw->content_hash || $document['parser_version'] !== $row->parser_version || $document['schema_version'] !== $row->schema_version) {
            throw new WorkflowFailure('malformed_result');
        }

        foreach (['source_at_ms' => $raw->source_at_ms, 'collected_at_ms' => Carbon::parse($raw->collected_at)->getTimestampMs(), 'agent_version' => $raw->agent_version, 'source_class' => $raw->source_class] as $field => $expected) {
            if (($document[$field] ?? null) !== $expected || ($measurement[$field] ?? null) !== $expected) {
                throw new WorkflowFailure('malformed_result');
            }
        }
        foreach ([...$document['facts'], $document['location']['identify_light']] as $fact) {
            if (($fact['source_at_ms'] ?? null) !== $raw->source_at_ms) {
                throw new WorkflowFailure('malformed_result');
            }
        }
        if ($row->parser_version === ComponentEvidence::PARSER) {
            $policy = app(Profiles::class)->configuration($run->profile_version_id)['test_policy'];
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
        if ($row === null || $row->content_hash !== ($reference['sha256'] ?? null)) {
            throw new WorkflowFailure('malformed_result');
        }
        $this->document($row);

        return $row->id;
    }
}
