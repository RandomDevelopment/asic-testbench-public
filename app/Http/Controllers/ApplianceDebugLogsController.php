<?php

namespace App\Http\Controllers;

use App\Domain\CanonicalJson;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ApplianceDebugLogsController
{
    public function __invoke(Request $request): StreamedResponse
    {
        if ($request->has('run')) {
            $run = $request->query('run');
            abort_unless(is_string($run) && Str::isUlid($run) && DB::table('observation_runs')
                ->where(['id' => $run, 'mode' => 'live'])->whereNotNull('bench_slot_id')->exists(), 404);

            return response()->streamDownload(static function () use ($run): void {
                foreach (DB::table('appliance_events')->where('operation_id', $run)->where('kind', 'like', 'bench_%')
                    ->select(['kind', 'document', 'content_hash'])->orderBy('recorded_at')->orderBy('id')->cursor() as $event) {
                    if (hash_equals($event->content_hash, hash('sha256', $event->document))) {
                        echo CanonicalJson::encode(['run_id' => $run, 'action' => $event->kind] + CanonicalJson::decode($event->document)), "\n";
                    }
                }
            }, 'testbench-run-'.$run.'.ndjson', [
                'Cache-Control' => 'private, no-store', 'Content-Type' => 'application/x-ndjson', 'X-Content-Type-Options' => 'nosniff',
            ]);
        }

        $archive = @fopen((string) config('appliance.debug_archive'), 'rb');
        abort_if($archive === false, 404);

        return response()->streamDownload(static function () use ($archive): void {
            try {
                fpassthru($archive);
            } finally {
                fclose($archive);
            }
        }, 'testbench-debug-logs.tar.gz', [
            'Cache-Control' => 'private, no-store',
            'Content-Type' => 'application/gzip',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
