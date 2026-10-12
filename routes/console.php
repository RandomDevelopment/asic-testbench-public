<?php

use App\Application\Discovery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Schedule::call(function (Discovery $discovery): void {
    foreach (DB::table('discovery_runs')->whereIn('state', ['pending', 'running'])->select('id')->orderBy('id')->cursor() as $run) {
        $discovery->enqueue($run->id);
    }
})->name('discovery:reconcile')->everyMinute();
