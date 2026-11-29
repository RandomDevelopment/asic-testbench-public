<?php

namespace App\Application;

use App\Domain\BenchTiming;
use App\Domain\ObservationDiagnosticPolicy;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use stdClass;

final class ObservationDiagnostics
{
    public const CATEGORIES = ['reports', 'samples', 'logs'];

    public const MAX_ARCHIVE_BYTES = 8 * 1024 * 1024;

    private const MAX_SOURCE_BYTES = 16 * 1024 * 1024;

    private const MAX_SAMPLES = 1500;

    private const MAX_EVENTS = 1000;

    private const MAX_SAMPLE_BYTES = 65536;

    private const MAX_REPORT_BYTES = 1024 * 1024;

    private const MAX_EVENT_BYTES = 16384;

    private const MAX_COLLECTION_SECONDS = 5;

    /** @var array<string,int> */
    private array $omissions = [];

    /** @var array<string,int> */
    private array $failures = [];

    /** @var list<string> */
    private array $limits = [];

    private int $sourceBytes = 0;

    private int $jsonBytes = 0;

    private int $deadline;

    /** @param list<string> $ids
     * @param  list<string>  $categories
     * @return array{manifest:array<string,mixed>, files:array<string,string>, runSlots:array<string,string|null>}
     */
    public function collect(Builder $authorizedRuns, array $ids, array $categories, ?string $from, ?string $until): array
    {
        $this->deadline = hrtime(true) + self::MAX_COLLECTION_SECONDS * 1000000000;
        if (DB::transactionLevel() === 0) {
            DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        }

        return DB::transaction(fn () => $this->snapshot($authorizedRuns, $ids, $categories, $from, $until));
    }

    /** @param list<string> $ids
     * @param  list<string>  $categories
     * @return array{manifest:array<string,mixed>, files:array<string,string>, runSlots:array<string,string|null>}
     */
    private function snapshot(Builder $authorizedRuns, array $ids, array $categories, ?string $from, ?string $until): array
    {
        $policy = new ObservationDiagnosticPolicy;
        $selected = $this->read($authorizedRuns->whereIn('id', $ids)
            ->select(['id', 'mode', 'state', 'address', 'bench_slot_id', 'started_at', 'ended_at'])
            ->selectRaw('report IS NOT NULL AS has_report')
            ->selectRaw("CASE WHEN OCTET_LENGTH(bench_context) <= 16384 THEN JSON_UNQUOTE(JSON_EXTRACT(bench_context, '$.protocol')) END AS bench_protocol")
            ->orderBy('id'));
        if ($selected === []) {
            abort(response()->json(['message' => 'No selected runs are available. Select at least one saved run.', 'included_run_count' => 0], 422, ['Cache-Control' => 'private, no-store']));
        }
        $runIds = array_column($selected, 'id');
        $reports = in_array('reports', $categories, true);
        $samples = in_array('samples', $categories, true);
        $logs = in_array('logs', $categories, true);
        $runScope = $reportIds = $benchProtocols = [];
        foreach ($selected as $run) {
            if ($run->bench_slot_id !== null && $run->bench_protocol === BenchTiming::VERSION) {
                $benchProtocols[$run->bench_protocol] = true;
            } else {
                $run->bench_protocol = null;
                if ($run->bench_slot_id !== null) {
                    $this->count($this->omissions, 'bench_protocol_unavailable');
                }
            }
            $alias = $policy->alias('run', $run->id);
            $runScope[$run->id] = ['run' => $alias, 'report' => false, 'samples' => 0, 'logs' => 0, 'errors' => 0];
            if ($reports) {
                if (! $run->has_report) {
                    $this->count($this->omissions, 'report_missing');
                } elseif (($from !== null && $run->started_at < $from) ||
                    ($until !== null && ($run->ended_at === null || $run->ended_at >= $until))) {
                    $this->count($this->omissions, 'whole_run_report_outside_window');
                } else {
                    $reportIds[] = $run->id;
                }
            }
        }

        $reportRows = $reportIds === [] ? [] : $this->source(DB::table('observation_runs')->whereIn('id', $reportIds)->select('id'), 'report', 'reports');
        $sampleRows = ($samples || $logs) ? $this->source($this->window(DB::table('observation_samples')->whereIn('run_id', $runIds), 'observed_at', $from, $until)
            ->select(['id', 'run_id', 'observed_at', 'mode', 'error'])
            ->when(! $samples, fn (Builder $query) => $query->whereNotNull('error'))
            ->orderBy('observed_at')->orderBy('id'), $samples ? 'data' : null, 'samples', self::MAX_SAMPLES) : [];
        $eventRows = $logs ? $this->source($this->window(DB::table('appliance_events')->whereIn('operation_id', $runIds)->where('kind', 'like', 'bench\\_%'), 'recorded_at', $from, $until)
            ->select(['id', 'operation_id', 'recorded_at', 'kind', 'content_hash'])
            ->orderBy('recorded_at')->orderBy('id'), 'document', 'logs', self::MAX_EVENTS) : [];
        abort_if($this->sourceBytes > self::MAX_SOURCE_BYTES, 413, 'The selected source evidence exceeds 16 MiB. Select fewer runs or a shorter window.');

        $errors = $events = [];
        $documents = $this->documents($reportRows, 'observation_runs', 'report', 'reports', self::MAX_REPORT_BYTES);
        $projectedReports = [];
        foreach ($selected as $run) {
            if (! isset($documents[$run->id])) {
                continue;
            }
            unset($document);
            $document = ObservationDiagnosticPolicy::object($documents[$run->id]);
            $report = $document === null ? null : $policy->report($document, $run);
            if ($report === null) {
                $this->count($this->omissions, 'report_unverifiable');

                continue;
            }
            $projectedReports[$run->id] = $report;
            $runScope[$run->id]['report'] = true;
            if ($logs) {
                foreach ($policy->faults($document) as $fault) {
                    $errors[] = $this->encode(['run' => $runScope[$run->id]['run'], 'at' => $run->ended_at, 'source' => 'report', 'code' => $fault]);
                    $runScope[$run->id]['errors']++;
                }
            }
        }
        unset($documents);

        $projectedSamples = [];
        $adapters = [];
        $runsById = array_column($selected, null, 'id');
        foreach (array_chunk($sampleRows, 32) as $rows) {
            $documents = $samples ? $this->documents($rows, 'observation_samples', 'data', 'samples', self::MAX_SAMPLE_BYTES) : [];
            foreach ($rows as $row) {
                $this->checkTime();
                $run = $runsById[$row->run_id];
                if (! in_array($row->mode, [$run->mode, 'unsupported', 'unavailable'], true)) {
                    $this->count($this->omissions, 'sample_unverifiable');

                    continue;
                }
                $document = ObservationDiagnosticPolicy::object($documents[$row->id] ?? null);
                $projection = $document === null || ($run->bench_slot_id !== null && $run->bench_protocol === null)
                    ? null : $policy->sample($document, $run->bench_slot_id !== null);
                if ($samples && $projection !== null && $row->mode === $run->mode) {
                    $projectedSamples[$run->id][] = $this->encode(['at' => $row->observed_at, 'mode' => $row->mode, 'data' => $projection]);
                    $runScope[$run->id]['samples']++;
                    if (is_string($projection['adapter'] ?? null)) {
                        $adapters[$projection['adapter']] = true;
                    }
                } elseif ($samples && $row->mode !== $run->mode) {
                    $this->count($this->omissions, 'sample_reading_unavailable');
                } elseif ($samples && (isset($documents[$row->id]) || $row->source_bytes === null)) {
                    $this->count($this->omissions, 'sample_unverifiable');
                }
                if ($logs) {
                    $faults = $projection !== null ? $policy->faults($document) : [];
                    if (($code = $policy->error($row->error ?? ($row->mode === $run->mode ? null : $row->mode))) !== null) {
                        $faults[] = $code;
                    }
                    foreach ($faults as $fault) {
                        $errors[] = $this->encode(['run' => $runScope[$run->id]['run'], 'at' => $row->observed_at, 'source' => 'sample', 'code' => $fault]);
                        $runScope[$run->id]['errors']++;
                    }
                }
            }
        }
        unset($documents);

        foreach (array_chunk($eventRows, 32) as $rows) {
            $documents = $this->documents($rows, 'appliance_events', 'document', 'logs', self::MAX_EVENT_BYTES);
            foreach ($rows as $row) {
                $this->checkTime();
                if (! isset($documents[$row->id])) {
                    continue;
                }
                $raw = $documents[$row->id];
                $document = hash_equals($row->content_hash, hash('sha256', $raw)) ? ObservationDiagnosticPolicy::object($raw) : null;
                $event = $document === null ? null : $policy->event($row->kind, $document);
                if ($event === null) {
                    $this->count($this->omissions, 'log_unverifiable');

                    continue;
                }
                $stamp = ['run' => $runScope[$row->operation_id]['run'], 'at' => $row->recorded_at];
                $events[] = $this->encode($stamp + $event);
                $runScope[$row->operation_id]['logs']++;
                $code = $event['error_code'] ?? (isset($document->detail->error_code) ? 'unrecognized_error' : null);
                $codes = $policy->faults($document->detail);
                if ($code !== null || in_array($row->kind, ['bench_agent_error', 'bench_step_failed', 'bench_Start_refused', 'bench_identity_refused'], true)) {
                    $codes[] = $code ?? 'operation_failed';
                }
                foreach (array_unique($codes) as $code) {
                    $errors[] = $this->encode($stamp + ['source' => 'log', 'code' => $code]);
                    $runScope[$row->operation_id]['errors']++;
                }
            }
        }

        $records = [];
        foreach ($selected as $run) {
            $scope = $runScope[$run->id];
            if ($samples && $scope['samples'] === 0) {
                $this->count($this->omissions, 'no_samples_in_scope');
            }
            if ($logs && $scope['logs'] === 0) {
                $this->count($this->omissions, 'no_application_logs_in_scope');
            }
            $record = $this->encode([
                'id' => $scope['run'], 'mode' => $run->mode,
                'state' => in_array($run->state, ['active', 'complete', 'stopped', 'safety_attention'], true) ? $run->state : null,
                'protocol' => $run->bench_protocol,
                'address' => $policy->network($run->address), 'started_at' => $run->started_at, 'ended_at' => $run->ended_at,
                'report' => $projectedReports[$run->id] ?? null,
            ]);
            $records[] = substr($record, 0, -1).',"samples":['.implode(',', $projectedSamples[$run->id] ?? []).']}';
        }
        $revision = config('app.revision');
        $revision = is_string($revision) && preg_match('/\A[a-f0-9]{40}\z/', $revision) === 1 ? $revision : null;
        $applianceVersion = null;
        if (config('development.appliance_mode') && $revision !== null) {
            $status = @file_get_contents((string) config('appliance.update_status'), false, null, 0, 16385);
            $installed = is_string($status) && strlen($status) <= 16384 ? ObservationDiagnosticPolicy::object($status) : null;
            if (($installed->source_sha ?? null) === $revision) {
                $applianceVersion = ObservationDiagnosticPolicy::version($installed->version ?? null);
            }
        }
        $versions = ['application' => ObservationDiagnosticPolicy::version(config('development.version')),
            'application_revision' => $revision, 'appliance' => $applianceVersion, 'bench_protocols' => array_keys($benchProtocols),
            'observation_adapters' => array_keys($adapters)];
        $files = [
            'version.json' => $this->encode($versions + ['configuration' => ['sample_interval_seconds' => 10,
                'bench_sample_interval_seconds' => BenchTiming::SAMPLE_CADENCE, 'live_enabled' => (bool) config('development.live_enabled'),
                'bench_enabled' => (bool) config('development.bench_enabled'), 'update_channel' => 'development']]),
            'observations.json' => '['.implode(',', $records).']',
        ];
        if ($logs) {
            $files['application-logs.json'] = '['.implode(',', $events).']';
            $files['errors.json'] = '['.implode(',', $errors).']';
        }

        $missing = array_values(array_diff($ids, $runIds));
        $omittedFields = $policy->omittedFields();
        if ($omittedFields > 0) {
            $this->omissions['unsupported_or_redacted_fields'] = $omittedFields;
        }
        $manifest = [
            'schema_version' => 2, 'redaction_policy_version' => ObservationDiagnosticPolicy::VERSION,
            'created_at' => now()->utc()->toIso8601String(), 'component_versions' => $versions,
            'requested' => ['runs' => array_map(fn ($id) => $policy->alias('run', $id), $ids), 'categories' => $categories,
                'from_utc_inclusive' => $from, 'until_utc_exclusive' => $until],
            'included_run_count' => count($selected), 'included_scope' => array_values($runScope),
            'missing_selections' => array_map(fn ($id) => $policy->alias('run', $id), $missing),
            'included' => array_keys($files), 'omissions' => $this->omissions, 'limits_reached' => $this->limits,
            'collection_failures' => $this->failures, 'partial' => $missing !== [] || $this->omissions !== [] || $this->limits !== [] || $this->failures !== [],
            'policy' => 'Selected normalized evidence only. Excludes saved text and embedded readings, raw vendor data, general logs, account data, environment files, pool configuration and private firmware. Timing, readings and firmware details may identify a run or miner. Review before sharing.',
        ];

        return ['manifest' => $manifest, 'files' => ['manifest.json' => $this->encode($manifest)] + $files, 'runSlots' => array_column($selected, 'bench_slot_id', 'id')];
    }

    /** @param array<string,string> $files */
    public function archive(array $files): string
    {
        // The bundle has fixed member names and regular files, so it needs only USTAR's basic header.
        $bytes = 1024;
        foreach ($files as $content) {
            $bytes += 512 + (int) ceil(strlen($content) / 512) * 512;
        }
        abort_if($bytes > self::MAX_ARCHIVE_BYTES, 413, 'Diagnostic tar exceeds 8 MiB including archive headers.');

        $tar = '';
        foreach ($files as $name => $content) {
            $size = strlen($content);
            $header = pack(
                'a100a8a8a8a12a12a8a1a100a6a2a32a32a8a8a155a12',
                $name, '0000600', '0000000', '0000000', sprintf('%011o', $size), '00000000000', '        ',
                '0', '', 'ustar', '00', '', '', '', '', '', ''
            );
            $checksum = array_sum(unpack('C*', $header));
            $tar .= substr_replace($header, sprintf("%06o\0 ", $checksum), 148, 8).$content.str_repeat("\0", (512 - $size % 512) % 512);
        }
        $archive = gzencode($tar.str_repeat("\0", 1024), 1);
        $this->checkTime();
        abort_if($archive === false, 500, 'Diagnostic compression failed.');
        abort_if(strlen($archive) > self::MAX_ARCHIVE_BYTES, 413, 'Compressed diagnostics exceed 8 MiB.');

        return $archive;
    }

    private function window(Builder $query, string $column, ?string $start, ?string $end): Builder
    {
        return $query->when($start !== null, fn (Builder $q) => $q->where($column, '>=', $start))
            ->when($end !== null, fn (Builder $q) => $q->where($column, '<', $end));
    }

    /** @return list<stdClass> */
    private function source(Builder $query, ?string $column, string $category, ?int $limit = null): array
    {
        $query->selectRaw($column === null ? 'NULL AS source_bytes' : "OCTET_LENGTH($column) AS source_bytes");
        if ($limit !== null) {
            $query->limit($limit + 1);
        }
        try {
            $rows = $this->read($query);
        } catch (QueryException) {
            $this->count($this->failures, $category);

            return [];
        }
        if ($limit !== null && count($rows) > $limit) {
            array_pop($rows);
            $this->limits[] = $category.'_row_count';
        }
        $this->sourceBytes += array_sum(array_column($rows, 'source_bytes'));

        return $rows;
    }

    /** @param list<stdClass> $rows
     * @return array<string,string>
     */
    private function documents(array $rows, string $table, string $column, string $category, int $maximum): array
    {
        $ids = [];
        foreach ($rows as $row) {
            if ($row->source_bytes > $maximum) {
                $this->count($this->omissions, $category.'_oversized');
                if (! in_array($category.'_document_bytes', $this->limits, true)) {
                    $this->limits[] = $category.'_document_bytes';
                }
            } elseif ($row->source_bytes !== null) {
                $ids[] = $row->id;
            }
        }
        if ($ids === []) {
            return [];
        }
        try {
            $rows = $this->read(DB::table($table)->whereIn('id', $ids)->select(['id', $column])->whereRaw("OCTET_LENGTH($column) <= ?", [$maximum]));
        } catch (QueryException) {
            $this->count($this->failures, $category);

            return [];
        }
        if (count($rows) !== count($ids)) {
            $this->count($this->failures, $category);
        }

        return array_column($rows, $column, 'id');
    }

    /** @return list<stdClass> */
    private function read(Builder $query): array
    {
        $this->checkTime();

        return DB::select('SET STATEMENT max_statement_time=1 FOR '.$query->toSql(), $query->getBindings());
    }

    private function checkTime(): void
    {
        abort_if(hrtime(true) >= $this->deadline, 503, 'Diagnostic collection timed out. Select fewer runs or a shorter window.');
    }

    /** @param array<string,int> $counts */
    private function count(array &$counts, string $key): void
    {
        $counts[$key] = ($counts[$key] ?? 0) + 1;
    }

    /** @param array<string,mixed> $entry */
    private function encode(array $entry): string
    {
        $encoded = json_encode($entry, JSON_THROW_ON_ERROR);
        $this->jsonBytes += strlen($encoded);
        abort_if($this->jsonBytes > self::MAX_ARCHIVE_BYTES, 413, 'Projected diagnostic evidence exceeds 8 MiB.');

        return $encoded;
    }
}
