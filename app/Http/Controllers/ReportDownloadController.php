<?php

namespace App\Http\Controllers;

use App\Application\ReportArtifacts;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class ReportDownloadController extends Controller
{
    public function __invoke(string $report, string $audience, string $format): Response
    {
        Gate::authorize('report-export');
        $artifact = DB::table('report_artifacts')->where('report_version_id', $report)->where('audience', $audience)->where('format', $format)->first();
        abort_unless($artifact !== null, 404);
        $bytes = app(ReportArtifacts::class)->bytes($artifact);

        $pdf = $format === 'pdf';

        return response($bytes, 200, ['Content-Type' => $pdf ? 'application/pdf' : 'text/plain; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="report-'.$report.'-'.$audience.($pdf ? '.pdf' : '.txt').'"', 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store', 'ETag' => '"'.$artifact->content_hash.'"']);
    }
}
