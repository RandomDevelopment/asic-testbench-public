<?php

namespace App\Http\Controllers;

use App\Application\BenchLog;
use App\Application\VnishBenchAgent;
use App\Domain\BenchTiming;
use App\Domain\ObservationText;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Phar;
use PharData;

class ObservationExportController
{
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

    public function diagnostics(Request $request): mixed
    {
        if (blank($request->query('runs'))) {
            return response()->json(['message' => 'Select at least one run.', 'included_run_count' => 0], 422);
        }
        $input = $request->validate(['runs' => 'required|array|max:20', 'runs.*' => 'required|ulid|distinct']);
        $ids = $input['runs'];
        $reportBytes = $this->runs()->whereIn('id', $ids)->selectRaw('COALESCE(SUM(OCTET_LENGTH(report)), 0) AS bytes')->value('bytes');
        $sampleBytes = DB::table('observation_samples')->whereIn('run_id', $this->runs()->whereIn('id', $ids)->select('id'))->selectRaw('COALESCE(SUM(OCTET_LENGTH(data)), 0) AS bytes')->value('bytes');
        abort_if((int) $reportBytes + (int) $sampleBytes > 16777216, 413, 'Select fewer or shorter observations for this diagnostics export.');
        $runs = $this->runs()->whereIn('id', $ids)->orderBy('id')->get(['id', 'mode', 'address', 'state', 'started_at', 'ended_at', 'report', 'bench_slot_id']);
        if ($runs->isEmpty()) {
            return response()->json(['message' => 'No selected runs are available. Select at least one saved run.', 'included_run_count' => 0], 422);
        }
        $files = [
            'manifest.json' => json_encode(['schema_version' => 1, 'created_at' => now()->toIso8601String(), 'included_run_count' => $runs->count(), 'included' => ['version.json', 'observations.json', 'errors.json'], 'policy' => 'Only selected observation results, allowlisted telemetry responses and error codes. No environment files, passwords, tokens, pool settings, private firmware or general logs. Device identifiers and network addresses may remain. No uploads.'], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT),
            'version.json' => json_encode(['application' => config('development.version'), 'appliance' => 'development-ova-1', 'configuration' => ['sample_interval_seconds' => 10, 'bench_sample_interval_seconds' => BenchTiming::SAMPLE_CADENCE, 'live_enabled' => config('development.live_enabled'), 'bench_enabled' => config('development.bench_enabled'), 'update_channel' => 'development']], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT),
        ];
        $records = [];
        $errors = [];
        foreach ($runs as $run) {
            BenchLog::record('observation diagnostics requested', $run->id, ['operator_id' => $request->user()?->getAuthIdentifier()]);
            $samples = DB::table('observation_samples')->where('run_id', $run->id)->orderBy('id')->get(['observed_at', 'mode', 'data', 'error']);
            $records[] = ['id' => $run->id, 'mode' => $run->mode, 'protocol' => $run->bench_slot_id === null ? null : BenchTiming::VERSION, 'address' => $run->address, 'state' => $run->state, 'started_at' => $run->started_at, 'ended_at' => $run->ended_at, 'report' => $run->report === null ? null : json_decode($run->report, true), 'samples' => $samples->map(fn ($sample) => ['at' => $sample->observed_at, 'mode' => $sample->mode, 'data' => $sample->data === null ? null : json_decode($sample->data, true), 'error' => $sample->error])->all()];
            foreach ($samples as $sample) {
                if ($sample->error !== null) {
                    $errors[] = ['run' => $run->id, 'at' => $sample->observed_at, 'code' => $sample->error];
                }
            }
        }
        $files['observations.json'] = json_encode($records, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);
        $files['errors.json'] = json_encode($errors, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);
        $directory = storage_path('app/private/diagnostics');
        if (! is_dir($directory)) {
            mkdir($directory, 0700, true);
        }
        $path = $directory.'/'.Str::uuid().'.tar';
        try {
            $archive = new PharData($path);
            foreach ($files as $name => $content) {
                $archive->addFromString($name, $content);
            }
            chmod($path, 0600);
            $archive->compress(Phar::GZ);
            chmod($path.'.gz', 0600);
            unset($archive);
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }

        return response()->download($path.'.gz', 'asic-testbench-diagnostics.tar.gz', ['Content-Type' => 'application/gzip', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'])->deleteFileAfterSend();
    }

    private function runs(): Builder
    {
        return DB::table('observation_runs')->when(! app()->environment('testing'), fn ($query) => $query->where('mode', 'live'));
    }
}
