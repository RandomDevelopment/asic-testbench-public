<?php

namespace App\Application;

use App\Domain\CanonicalJson;
use App\Domain\ReportCorrection;
use App\Domain\ReportData;
use App\Jobs\GenerateReports;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class Reports
{
    /** @param array<string, mixed> $changes */
    public function correct(User $actor, string $workflowId, string $expectedCurrent, array $changes, string $reason): string
    {
        Gate::forUser($actor)->authorize('report-correction');

        return DB::transaction(function () use ($actor, $workflowId, $expectedCurrent, $changes, $reason): string {
            app(Maintenance::class)->assertAvailable();
            $head = DB::table('report_heads')->where('workflow_id', $workflowId)->lockForUpdate()->first();
            abort_unless($head !== null, 404);
            if ($head->current_id !== $expectedCurrent) {
                throw ValidationException::withMessages(['correction' => 'The current report changed. Reload it before correcting.']);
            }
            $original = $this->document(DB::table('report_versions')->where('id', $head->current_id)->first());
            $id = (string) Str::ulid();
            $newId = (string) Str::ulid();
            $at = $this->at(now());
            $record = ['schema_version' => 'report-correction-1.0', 'workflow_id' => $workflowId, 'prior_report_id' => $expectedCurrent, 'new_report_id' => $newId, 'actor' => ['id' => $actor->getKey(), 'name' => $actor->getAttribute('name')], 'reason' => trim($reason), 'at' => $at, 'changes' => $changes];
            $document = CanonicalJson::encode($record);
            $hash = hash('sha256', $document);
            try {
                $data = ReportCorrection::apply($original, $changes, ['report_id' => $newId, 'issued_at' => $at, 'actor' => $record['actor'], 'reason' => $reason, 'source' => ['ref' => 'report-corrections/'.$id, 'sha256' => $hash]]);
            } catch (InvalidArgumentException $failure) {
                throw ValidationException::withMessages(['correction' => $failure->getMessage()]);
            }
            $this->append($data, 'correction:'.$id);
            DB::table('report_corrections')->insert(['id' => $id, 'workflow_id' => $workflowId, 'prior_report_id' => $expectedCurrent, 'new_report_id' => $newId, 'actor_id' => $actor->getKey(), 'document' => $document, 'content_hash' => $hash, 'recorded_at' => Carbon::parse($at)->format('Y-m-d H:i:s.v')]);
            DB::afterCommit(fn () => GenerateReports::dispatch($workflowId));

            return $newId;
        });
    }

    /** @return list<array<string, mixed>> */
    public function history(string $workflowId, string $audience): array
    {
        $head = DB::table('report_heads')->where('workflow_id', $workflowId)->value('current_id');
        if ($head === null) {
            return [];
        }
        $frontier = DB::table('report_versions')->where('workflow_id', $workflowId)->where('id', $head)->first();
        if ($frontier === null) {
            throw new InvalidArgumentException('Report head references a missing version.');
        }
        $rows = DB::table('report_versions')->where('workflow_id', $workflowId)->where('version', '<=', $frontier->version)->orderBy('version')->get();
        $history = [];
        foreach ($rows as $index => $row) {
            $history[] = ['original' => $row->version === 1, 'current' => $row->id === $head, 'superseded' => $row->id !== $head, 'superseded_by_id' => $rows[$index + 1]->id ?? null, 'snapshot_sha256' => $row->content_hash, 'snapshot' => ReportData::project($this->document($row), $audience), 'artifacts' => DB::table('report_artifacts')->where('report_version_id', $row->id)->where('audience', $audience)->orderBy('format')->get(['id', 'format', 'template_version', 'content_hash', 'byte_count'])->map(fn ($artifact) => (array) $artifact)->all()];
        }

        return $history;
    }

    public function enqueue(): void
    {
        foreach (DB::table('workflow_runs')->whereNotNull('result_at')->orderBy('id')->cursor() as $run) {
            $head = DB::table('report_heads')->where('workflow_id', $run->id)->first();
            if ($head === null || DB::table('terminal_safety_events')->where('workflow_id', $run->id)->where('sequence', '>', $head->safety_sequence)->exists() || app(ReportArtifacts::class)->pending($run->id)) {
                GenerateReports::dispatch($run->id);
            }
        }
    }

    public function reconcile(string $workflowId): void
    {
        // This transaction never includes the outcome or safety transaction.
        DB::transaction(function () use ($workflowId): void {
            $run = DB::table('workflow_runs')->where('id', $workflowId)->first();
            if ($run === null || $run->result_at === null) {
                return;
            }
            DB::table('report_heads')->insertOrIgnore(['workflow_id' => $workflowId]);
            $head = DB::table('report_heads')->where('workflow_id', $workflowId)->lockForUpdate()->first();
            if ($head->current_id === null) {
                $data = $this->initial($run);
                $this->append($data, 'initial');
                $head->current_id = $data['report_id'];
            }
            foreach (DB::table('terminal_safety_events')->where('workflow_id', $workflowId)->where('sequence', '>', $head->safety_sequence)->orderBy('sequence')->limit(100)->get() as $event) {
                $data = $this->document(DB::table('report_versions')->where('id', $head->current_id)->first());
                $data = $this->successor($data, 'safety', $event->reason);
                $data['safety'] = ['state' => $event->state, 'reason' => $event->reason, 'event' => app(TerminalSafety::class)->document($event)];
                $data['evidence'][] = ['ref' => 'terminal-safety-events/'.$event->id, 'sha256' => $event->content_hash];
                $this->append($data, 'safety:'.$event->id, $event->sequence);
                $head->current_id = $data['report_id'];
            }
        });
    }

    /** @return array<string, mixed> */
    private function initial(\stdClass $run): array
    {
        $event = DB::table('workflow_events')->where('workflow_id', $run->id)->where('accepted', true)->where('to_state', 'finalizing')->orderBy('sequence')->first();
        if ($event === null || $event->version < 2 || $event->workflow_id !== $run->id) {
            throw new InvalidArgumentException('Missing immutable finalization event.');
        }
        $refs = [['ref' => 'workflow-events/'.$event->id, 'sha256' => hash('sha256', CanonicalJson::encode((array) $event))]];
        $evaluation = null;
        foreach (json_decode($event->evidence, true, flags: JSON_THROW_ON_ERROR) as $ref) {
            if (str_starts_with($ref['ref'], 'test-evaluations/')) {
                $evaluation = $this->source('test_evaluations', substr($ref['ref'], 17), $run->id, $ref['sha256']);
            } elseif (str_starts_with($ref['ref'], 'workflow-action-results/') || str_starts_with($ref['ref'], 'workflow-action-expirations/') || str_starts_with($ref['ref'], 'workflow-action-rejections/')) {
                [$kind, $sourceId] = explode('/', $ref['ref'], 2);
                $actionResult = $this->source(str_replace('-', '_', $kind), $sourceId, $run->id, $ref['sha256']);
                if (isset($actionResult['result']['evaluation_id'])) {
                    $evaluation = $this->source('test_evaluations', $actionResult['result']['evaluation_id'], $run->id, $actionResult['result']['evaluation_sha256']);
                    $refs[] = ['ref' => 'test-evaluations/'.$actionResult['result']['evaluation_id'], 'sha256' => $actionResult['result']['evaluation_sha256']];
                }
            } elseif (str_starts_with($ref['ref'], 'profile-versions/')) {
                if ($ref['ref'] !== 'profile-versions/'.$run->profile_version_id) {
                    throw new InvalidArgumentException('Finalization references a different profile.');
                }
                $referenced = DB::table('profile_versions')->where('id', $run->profile_version_id)->first();
                if ($referenced === null || ! hash_equals($ref['sha256'], $referenced->content_hash) || ! hash_equals($referenced->content_hash, hash('sha256', $referenced->configuration))) {
                    throw new InvalidArgumentException('Invalid finalization profile reference.');
                }
            } else {
                throw new InvalidArgumentException('Unsupported finalization evidence reference.');
            }
            $refs[] = $ref;
        }
        if ($evaluation !== null && ($evaluation['profile_version_id'] !== $run->profile_version_id || $evaluation['workflow_version'] !== $event->version - 1 || $evaluation['result']['outcome'] !== $run->outcome)) {
            throw new InvalidArgumentException('Evaluation does not belong to the finalized result.');
        }
        $components = [];
        foreach ($evaluation['input_refs'] ?? [] as $ref) {
            [$kind, $id] = explode('/', $ref['ref'], 2);
            if (! in_array($kind, ['telemetry-samples', 'component-evidence'], true)) {
                throw new InvalidArgumentException('Unsupported evaluation input reference.');
            }
            $document = $this->source(str_replace('-', '_', $kind), $id, $run->id, $ref['sha256']);
            if ($kind === 'component-evidence') {
                $components[] = $document;
            }
            $refs[] = $ref;
            if ($kind === 'telemetry-samples') {
                $sample = DB::table('telemetry_samples')->where('id', $id)->first();
                $raw = DB::table('telemetry_artifacts')->where('id', $sample->artifact_id)->where('workflow_id', $run->id)->first();
                if ($raw === null || ! hash_equals($raw->content_hash, hash('sha256', $raw->raw))) {
                    throw new InvalidArgumentException('Invalid raw evidence.');
                }
                $refs[] = ['ref' => 'telemetry-artifacts/'.$raw->id, 'sha256' => $raw->content_hash];
            }
        }
        $profile = DB::table('profile_versions')->where('id', $run->profile_version_id)->first();
        $configuration = app(Profiles::class)->configuration($run->profile_version_id);
        $refs[] = ['ref' => 'profile-versions/'.$profile->id, 'sha256' => $profile->content_hash];
        $at = $this->at($run->result_at);
        $factRow = DB::table('chassis_facts')->where('chassis_id', $run->chassis_id)->where('recorded_at', '<=', $run->result_at)->orderByDesc('sequence')->first();
        $facts = null;
        if ($factRow !== null) {
            $facts = (array) $factRow;
            $facts['facts'] = json_decode($factRow->facts, true, flags: JSON_THROW_ON_ERROR);
            $facts['recorded_at'] = $this->at($factRow->recorded_at);
        }
        $physical = ReportData::factsAt($facts, $at);
        if ($physical['source']['state'] === 'known') {
            $refs[] = ['ref' => 'chassis-facts/'.$factRow->id, 'sha256' => hash('sha256', CanonicalJson::encode($facts))];
        }
        $target = json_decode($run->target_snapshot, true, flags: JSON_THROW_ON_ERROR);
        $identity = ['miner_id' => $run->miner_id, 'chassis_id' => $run->chassis_id, 'controller_id' => $target['controller_id']];
        foreach (['mac_address', 'serial_number', 'model'] as $field) {
            $identity[$field] = ReportData::field($target['identity'][$field] ?? null);
        }
        $readback = $evaluation['inputs']['configuration_proof']['readback'] ?? [];
        $issued = $this->at(now());

        return ['schema_version' => ReportData::VERSION, 'templates' => ['text' => ReportData::TEXT, 'pdf' => ReportData::PDF], 'report_id' => (string) Str::ulid(), 'workflow_id' => $run->id, 'version' => 1, 'issued_at' => $issued, 'supersedes_id' => null,
            'change' => ['kind' => 'initial', 'actor' => null, 'reason' => 'workflow_finalized', 'at' => $issued, 'fields' => []],
            'run' => ['outcome' => $run->outcome, 'reason' => $event->reason, 'result_at' => $at], 'identity' => $identity, 'physical_facts' => $physical['facts'], 'physical_source' => $physical['source'],
            'profile' => ['id' => $profile->id, 'version' => $profile->version, 'schema_version' => (string) $profile->schema_version, 'sha256' => $profile->content_hash, 'test_policy' => $configuration['test_policy']],
            'firmware' => ['family' => ReportData::field($readback['firmware_family'] ?? null, 'unavailable'), 'version' => ReportData::field($readback['firmware_version'] ?? null, 'unavailable')],
            'configuration' => ReportData::field($evaluation['inputs']['configuration_proof'] ?? null, 'unavailable'), 'evaluation' => ReportData::field($evaluation, 'unavailable'), 'components' => $components, 'evidence' => $refs,
            'print' => ReportData::field(null, 'unavailable'),
            'safety' => ['state' => 'pending', 'reason' => 'terminal_outcome', 'event' => null], 'internal' => ['target' => $target, 'terminal_event' => (array) $event]];
    }

    /** @return array<string, mixed> */
    private function source(string $table, string $id, string $workflowId, string $hash): array
    {
        $query = DB::table($table)->where('id', $id);
        if (in_array($table, ['workflow_action_results', 'workflow_action_expirations', 'workflow_action_rejections'], true)) {
            $query->whereIn('action_id', DB::table('workflow_actions')->where('workflow_id', $workflowId)->select('id'));
        } elseif ($table === 'component_evidence') {
            $query->whereIn('sample_id', DB::table('telemetry_samples')->where('workflow_id', $workflowId)->select('id'));
        } else {
            $query->where('workflow_id', $workflowId);
        }
        $row = $query->first();
        if ($row === null || ! hash_equals($hash, $row->content_hash) || ! hash_equals($hash, hash('sha256', $row->document))) {
            throw new InvalidArgumentException('Report evidence reference failed integrity verification.');
        }

        return json_decode($row->document, true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> */
    public function document(\stdClass $row): array
    {
        if (! hash_equals($row->content_hash, hash('sha256', $row->document))) {
            throw new InvalidArgumentException('Report snapshot failed integrity verification.');
        }
        $data = CanonicalJson::decode($row->document);
        ReportData::validate($data);
        foreach (['id' => 'report_id', 'workflow_id' => 'workflow_id', 'version' => 'version', 'schema_version' => 'schema_version', 'supersedes_id' => 'supersedes_id'] as $column => $field) {
            if ($row->{$column} !== $data[$field]) {
                throw new InvalidArgumentException('Report metadata does not match its snapshot.');
            }
        }
        if ($this->at($row->issued_at) !== $data['issued_at']) {
            throw new InvalidArgumentException('Report issuance time does not match its snapshot.');
        }

        return $data;
    }

    /** Caller holds the report head lock.
     * @param  array<string, mixed>  $data
     */
    protected function append(array $data, string $sourceKey, ?int $safetySequence = null): void
    {
        ReportData::validate($data);
        $document = CanonicalJson::encode($data);
        ReportData::validate(CanonicalJson::decode($document));
        DB::table('report_versions')->insert(['id' => $data['report_id'], 'workflow_id' => $data['workflow_id'], 'version' => $data['version'], 'source_key' => $sourceKey, 'supersedes_id' => $data['supersedes_id'], 'schema_version' => ReportData::VERSION, 'document' => $document, 'content_hash' => hash('sha256', $document), 'issued_at' => Carbon::parse($data['issued_at'])->format('Y-m-d H:i:s.v')]);
        $update = ['current_id' => $data['report_id']];
        if ($safetySequence !== null) {
            $update['safety_sequence'] = $safetySequence;
        }
        DB::table('report_heads')->where('workflow_id', $data['workflow_id'])->update($update);
    }

    /** @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    protected function successor(array $data, string $kind, string $reason): array
    {
        $data['supersedes_id'] = $data['report_id'];
        $data['report_id'] = (string) Str::ulid();
        $data['version']++;
        $data['issued_at'] = $this->at(now());
        $data['change'] = ['kind' => $kind, 'actor' => null, 'reason' => $reason, 'at' => $data['issued_at'], 'fields' => []];

        return $data;
    }

    protected function at(mixed $at): string
    {
        return Carbon::parse($at)->utc()->format('Y-m-d\TH:i:s.v\Z');
    }
}
