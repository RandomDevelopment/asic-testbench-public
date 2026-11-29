<?php

namespace App\Http\Controllers;

use App\Application\BenchLog;
use App\Application\ObservationDiagnostics;
use App\Application\Observations;
use App\Application\VnishBenchAgent;
use App\Domain\ObservationText;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class ObservationExportController
{
    private const DOWNLOAD_SECONDS = 30;

    public function report(Request $request, string $run): mixed
    {
        $row = $this->runs()->where('id', $run)->first(['report', 'bench_slot_id']);
        abort_unless(is_string($row->report ?? null), 404);
        $report = $row->report;

        $format = $request->query('format', 'json');
        abort_unless(in_array($format, ['json', 'text', 'html'], true), 404);
        $detail = ['operator_id' => $request->user()?->getAuthIdentifier(), 'format' => $format];
        if ($row->bench_slot_id !== null) {
            app(VnishBenchAgent::class)->event('report opened', $run, $detail);
        } else {
            BenchLog::record('report opened', $run, $detail);
        }
        if ($format !== 'json') {
            try {
                $text = ObservationText::read(json_decode($report, true, 32, JSON_THROW_ON_ERROR));
            } catch (\JsonException|\InvalidArgumentException) {
                abort(409, 'The saved report could not be verified. JSON evidence remains available.');
            }
            if ($format === 'html') {
                return response()->view('observation-report', compact('run', 'text'), 200, ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
            }

            return response($text, 200, ['Content-Type' => 'text/plain; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="observation-'.$run.'.txt"', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff', 'ETag' => '"'.hash('sha256', $text).'"']);
        }

        return response($report, 200, ['Content-Type' => 'application/json', 'Content-Disposition' => 'attachment; filename="observation-'.$run.'.json"', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function settings(): mixed
    {
        return response()->view('observation-diagnostics-settings', [
            'runs' => Observations::listedLiveRuns()->get(['id', 'address', 'state', 'started_at']),
        ], 200, ['Cache-Control' => 'private, no-store']);
    }

    public function diagnostics(Request $request, ObservationDiagnostics $diagnostics): mixed
    {
        $headers = ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff', 'Referrer-Policy' => 'no-referrer'];
        if (blank($request->query('runs'))) {
            return response()->json(['message' => 'Select at least one run.', 'included_run_count' => 0], 422, $headers);
        }
        $input = $request->validate([
            'runs' => 'required|array|list|max:20', 'runs.*' => 'required|ulid|distinct:ignore_case',
            'preview' => 'sometimes|boolean', 'categories' => 'sometimes|array|list|max:3',
            'categories.*' => ['required', 'distinct', Rule::in(ObservationDiagnostics::CATEGORIES)],
            'scope' => 'sometimes|in:custom',
            'from' => 'nullable|date_format:Y-m-d\TH:i',
            'until' => 'nullable|date_format:Y-m-d\TH:i',
        ]);
        $ids = array_map(Str::upper(...), $input['runs']);
        $categories = $input['categories'] ?? (isset($input['scope']) ? [] : ['reports', 'samples']);
        abort_if($categories === [], 422, 'Select at least one evidence category.');
        $from = isset($input['from']) ? str_replace('T', ' ', $input['from']).':00' : null;
        $until = isset($input['until']) ? str_replace('T', ' ', $input['until']).':00' : null;
        abort_if($from !== null && $until !== null && $from >= $until, 422, 'The end must be later than the start.');

        // The appliance shares this directory across its application workers.
        $gate = @fopen(storage_path('framework'), 'r');
        abort_if($gate === false, 503, 'Diagnostic export is unavailable.');
        $streaming = false;
        try {
            abort_unless(flock($gate, LOCK_EX | LOCK_NB), 429, 'Another diagnostic export is in progress.');
            $bundle = $diagnostics->collect($this->runs()->where('mode', 'live'), $ids, $categories, $from, $until);
            $archive = $diagnostics->archive($bundle['files']);
            $preview = $request->boolean('preview');
            $action = $preview ? 'observation diagnostics previewed' : 'observation diagnostics requested';
            $detail = ['operator_id' => $request->user()?->getAuthIdentifier(), 'categories' => $categories,
                'from_utc_inclusive' => $from, 'until_utc_exclusive' => $until];
            foreach ($bundle['runSlots'] as $id => $slot) {
                if ($slot === null) {
                    BenchLog::record($action, $id, $detail);
                } else {
                    app(VnishBenchAgent::class)->event($action, $id, $detail);
                }
            }
            if ($preview) {
                return response()->view('observation-diagnostics', [
                    'manifest' => $bundle['manifest'], 'archiveBytes' => strlen($archive),
                    'selection' => http_build_query(array_intersect_key($input, array_flip(['runs', 'categories', 'scope', 'from', 'until']))),
                ], 200, $headers);
            }

            $expires = hrtime(true) + self::DOWNLOAD_SECONDS * 1000000000;
            $response = response()->streamDownload(static function () use (&$archive, $expires, $gate): void {
                $previous = ignore_user_abort(true);
                $workerAlarm = PHP_SAPI === 'fpm-fcgi';
                try {
                    // A blocked FastCGI write cannot check the deadline. The alarm terminates only this request's worker.
                    if ($workerAlarm) {
                        pcntl_signal(SIGALRM, SIG_DFL);
                        pcntl_alarm(max(1, (int) ceil(($expires - hrtime(true)) / 1000000000)));
                    }
                    for ($offset = 0, $bytes = strlen($archive); $offset < $bytes; $offset += 65536) {
                        if (connection_aborted() || hrtime(true) >= $expires) {
                            break;
                        }
                        echo substr($archive, $offset, 65536);
                        flush();
                    }
                    if ($workerAlarm) {
                        fastcgi_finish_request();
                    }
                } finally {
                    $archive = '';
                    fclose($gate);
                    if ($workerAlarm) {
                        pcntl_alarm(0);
                    }
                    ignore_user_abort((bool) $previous);
                }
            }, 'asic-testbench-diagnostics.tar.gz', $headers + [
                'Content-Type' => 'application/gzip', 'Content-Length' => (string) strlen($archive), 'X-Accel-Buffering' => 'no',
            ]);
            $streaming = true;

            return $response;
        } finally {
            if (! $streaming) {
                fclose($gate);
            }
        }
    }

    private function runs(): Builder
    {
        return DB::table('observation_runs')->when(! app()->environment('testing'), fn ($query) => $query->where('mode', 'live'));
    }
}
