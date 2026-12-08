<?php

use App\Application\FirmwareTransitions;
use App\Application\Printing;
use App\Http\Controllers\ApplianceAccessController;
use App\Http\Controllers\ApplianceDebugLogsController;
use App\Http\Controllers\ObservationExportController;
use App\Http\Controllers\OperatorSetupController;
use App\Http\Controllers\ReportDownloadController;
use App\Http\Controllers\ReportHistoryController;
use App\Http\Controllers\SessionController;
use App\Http\Controllers\SetupController;
use App\Http\Controllers\TargetFirmwareController;
use App\Http\Middleware\OperatorBenchReady;
use App\Livewire\Administration;
use App\Livewire\Appliance;
use App\Livewire\Bench;
use App\Livewire\FirmwareCatalogView;
use App\Livewire\FirmwarePlanning;
use App\Livewire\Inventory;
use App\Livewire\Observation;
use App\Livewire\Printers;
use App\Livewire\ProfileEditor;
use App\Livewire\ReportIndex;
use App\Livewire\WorkflowIndex;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;

Route::get('/setup', [SetupController::class, 'show'])->middleware('guest')->name('setup');
Route::post('/setup', [SetupController::class, 'store'])->middleware(['guest', 'throttle:6,1']);

Route::get('/health', fn () => response()->json(['status' => 'ok']))
    ->withoutMiddleware('web');

Route::view('/login', 'login')->middleware('guest')->name('login');
Route::post('/login', [SessionController::class, 'store'])->middleware('guest');
Route::post('/logout', [SessionController::class, 'destroy'])->middleware('auth');
Route::middleware('auth')->group(function () {
    Route::post('/administration/target-firmware', [TargetFirmwareController::class, 'store'])->middleware('can:administrative-configuration')->name('target-firmware.settings');
    Route::post('/appliance/access', [ApplianceAccessController::class, 'store'])->middleware(['can:administrative-configuration', 'throttle:6,1']);
    Route::redirect('/', '/bench');
    Route::get('/settings/firmware-planning', FirmwarePlanning::class)->middleware(OperatorBenchReady::class)->name('firmware-planning');
    Route::get('/settings/diagnostics', [ObservationExportController::class, 'settings'])
        ->middleware(['can:report-export', OperatorBenchReady::class])->name('observation-diagnostics.settings');
    Route::middleware('can:administrative-configuration')->group(function () {
        Route::get('/onboarding', [OperatorSetupController::class, 'show'])->name('operator-setup');
        Route::post('/onboarding/reset', [OperatorSetupController::class, 'reset'])->name('operator-setup.reset');
        Route::get('/onboarding/update', [OperatorSetupController::class, 'postUpdate'])->name('operator-setup.post-update');
        Route::post('/onboarding/update', [OperatorSetupController::class, 'acknowledge'])->name('operator-setup.acknowledge');
        Route::post('/onboarding/printer/discover', [OperatorSetupController::class, 'discoverPrinters'])
            ->middleware('throttle:12,1,printer-discovery:')->name('operator-setup.discover-printers');
        Route::post('/onboarding/{step}', [OperatorSetupController::class, 'store'])->middleware('throttle:30,1')->name('operator-setup.save');
        Route::post('/settings/network/bench-credentials', [OperatorSetupController::class, 'saveBenchCredentials'])->name('operator-settings.bench-credentials');
        Route::get('/settings/{step?}', [OperatorSetupController::class, 'show'])->name('operator-settings');
        Route::post('/settings/{step}', [OperatorSetupController::class, 'store'])->name('operator-settings.save');
    });
    Route::get('/bench', Observation::class)->middleware(OperatorBenchReady::class)->name('bench');
    Route::get('/observe', Observation::class)->middleware(OperatorBenchReady::class)->name('observe');
    Route::get('/observe/diagnostics', [ObservationExportController::class, 'diagnostics'])->middleware('can:report-export')->name('observation-diagnostics.export');
    Route::get('/observe/{run}/report', [ObservationExportController::class, 'report'])->whereUlid('run')->middleware('can:report-export');
    Route::get('/administration', Administration::class)->middleware('can:administrative-configuration')->name('administration');
    Route::get('/profiles', ProfileEditor::class)->name('profiles');
    Route::get('/firmware-catalog', FirmwareCatalogView::class)->middleware('can:administrative-configuration')->name('firmware-catalog');
    Route::get('/printing/{job}/diagnostics', function (string $job) {
        abort_unless(app(Printing::class)->visibleJob($job) !== null, 404);

        return response()->json(app(Printing::class)->diagnostics(auth()->user(), $job))->header('Content-Disposition', 'attachment; filename="print-'.$job.'.json"')->header('X-Content-Type-Options', 'nosniff');
    })->whereUlid('job')->name('printing.diagnostics');
    Route::get('/printing/{job}/artifact', function (string $job) {
        Gate::authorize('report-export');
        $row = app(Printing::class)->visibleJob($job);
        abort_unless($row !== null, 404);

        return response(app(Printing::class)->jobArtifact($row), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="print-'.$job.'.pdf"', 'X-Content-Type-Options' => 'nosniff']);
    })->whereUlid('job')->name('printing.artifact');
    if (app()->environment('testing')) {
        Route::get('/bench/replay', Bench::class)->name('bench.replay');
        Route::get('/inventory', Inventory::class)->name('inventory');
        Route::get('/workflows', WorkflowIndex::class)->name('workflows');
        Route::get('/reports', ReportIndex::class)->name('reports');
        Route::get('/reports/{workflow}/history/{audience}', ReportHistoryController::class)
            ->whereUlid('workflow')->whereIn('audience', ['customer', 'internal'])->name('reports.history');
        Route::get('/reports/{report}/artifacts/{audience}/{format}', ReportDownloadController::class)
            ->whereUlid('report')->whereIn('audience', ['customer', 'internal'])->whereIn('format', ['text', 'pdf'])->name('reports.download');
        Route::get('/workflows/{workflow}/firmware/diagnostics', function (string $workflow) {
            $bundle = app(FirmwareTransitions::class)->diagnosticBundle(auth()->user(), $workflow);

            return response()->json($bundle)->header('Content-Disposition', 'attachment; filename="firmware-'.$workflow.'.json"')->header('X-Content-Type-Options', 'nosniff');
        })->whereUlid('workflow')->name('workflow.firmware.diagnostics');
        Route::get('/workflows/{workflow}/samples/{sample}/raw', function (string $workflow, string $sample) {
            $row = DB::table('telemetry_samples')->where('workflow_id', $workflow)->where('id', $sample)->first();
            abort_unless($row !== null && $row->id === $sample && $row->workflow_id === $workflow, 404);
            $artifact = DB::table('telemetry_artifacts')
                ->join('workflow_actions', 'workflow_actions.id', '=', 'telemetry_artifacts.action_id')
                ->where('telemetry_artifacts.id', $row->artifact_id)
                ->where('telemetry_artifacts.workflow_id', $workflow)
                ->where('telemetry_artifacts.action_id', $row->action_id)
                ->where('workflow_actions.workflow_id', $workflow)
                ->where('workflow_actions.workflow_version', $row->workflow_version)
                ->where('workflow_actions.operation', 'sample')
                ->select('telemetry_artifacts.*', 'workflow_actions.id as source_action_id', 'workflow_actions.workflow_id as source_workflow_id', 'workflow_actions.workflow_version as source_workflow_version', 'workflow_actions.operation as source_operation')->first();
            abort_unless($artifact !== null && $artifact->id === $row->artifact_id && $artifact->workflow_id === $row->workflow_id && $artifact->action_id === $row->action_id && $artifact->source_action_id === $row->action_id && $artifact->source_workflow_id === $row->workflow_id && $artifact->source_workflow_version === $row->workflow_version && $artifact->source_operation === 'sample' && hash_equals($artifact->content_hash, hash('sha256', $artifact->raw)), 404);

            return response($artifact->raw, 200, ['Content-Type' => 'application/octet-stream', 'Content-Disposition' => 'attachment; filename="telemetry-'.$sample.'.bin"', 'X-Content-Type-Options' => 'nosniff']);
        })->whereUlid(['workflow', 'sample'])->name('workflow.sample.raw');
    }
    Route::get('/printers', Printers::class)->name('printers');
    Route::get('/appliance', Appliance::class)->middleware('can:administrative-configuration')->name('appliance');
    Route::get('/appliance/debug-logs', ApplianceDebugLogsController::class)->middleware('can:administrative-configuration')->name('appliance.debug-logs');

});
