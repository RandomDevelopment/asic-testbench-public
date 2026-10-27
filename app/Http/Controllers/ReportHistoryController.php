<?php

namespace App\Http\Controllers;

use App\Application\Reports;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

class ReportHistoryController extends Controller
{
    public function __invoke(string $workflow, string $audience): JsonResponse
    {
        Gate::authorize('report-export');
        $history = app(Reports::class)->history($workflow, $audience);
        abort_if($history === [], 404);

        return response()->json(['workflow_id' => $workflow, 'audience' => $audience, 'current_report_id' => $history[array_key_last($history)]['snapshot']['report_id'], 'versions' => $history], 200, ['Cache-Control' => 'private, no-store', 'Content-Disposition' => 'attachment; filename="report-history-'.$workflow.'-'.$audience.'.json"', 'X-Content-Type-Options' => 'nosniff']);
    }
}
