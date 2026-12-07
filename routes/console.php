<?php

use App\Application\Backups;
use App\Application\BenchTests;
use App\Application\Discovery;
use App\Application\Observations;
use App\Application\OperatorSetup;
use App\Application\Printing;
use App\Application\Reports;
use App\Application\Updates;
use App\Application\WorkflowScheduler;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Schedule::call(function (Discovery $discovery): void {
    foreach (DB::table('discovery_runs')->whereIn('state', ['pending', 'running'])->select('id')->orderBy('id')->cursor() as $run) {
        $discovery->enqueue($run->id);
    }
})->name('discovery:reconcile')->everyMinute();

Schedule::call(fn (WorkflowScheduler $scheduler) => $scheduler->reconcile())->name('workflows:reconcile')->everyMinute();

Schedule::call(fn (Reports $reports) => $reports->enqueue())->name('reports:reconcile')->everyMinute();

Schedule::call(fn (Printing $printing) => $printing->enqueue())->name('printing:reconcile')->everyMinute();

Schedule::call(function (Updates $updates, Backups $backups): void {
    $backups->reconcile();
    foreach (DB::table('appliance_updates')->whereNotIn('state', ['complete_replay', 'rolled_back_replay', 'rejected', 'recovery_required'])->orderBy('id')->limit(10)->get() as $attempt) {
        $updates->advance($attempt->id);
    }
})->name('appliance:reconcile')->everyMinute();

Schedule::call(fn (BenchTests $tests) => $tests->enqueue())->name('megaminer-bench:reconcile')->everyTenSeconds();

Schedule::call(fn (Observations $observations) => $observations->tick())->name('observations:sample')->everyTenSeconds();

Artisan::command('app:setup-status', function (OperatorSetup $setup): void {
    $control = $setup->control()->firstOrFail();
    $this->line($control->setup_completed_at === null ? 'Setup incomplete. Open the browser wizard.' : 'Setup complete.');
})->purpose('Show whether appliance browser setup is complete');
