<?php

namespace App\Http\Middleware;

use App\Application\DevelopmentUpdatePreferences;
use App\Application\OperatorSetup;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class OperatorBenchReady
{
    public function handle(Request $request, Closure $next): mixed
    {
        if (app(OperatorSetup::class)->pending()) {
            abort_unless(Gate::allows('administrative-configuration'), 409, 'An administrator must finish appliance setup.');

            return to_route('operator-setup');
        }
        if (Gate::allows('administrative-configuration') && app(DevelopmentUpdatePreferences::class)->postUpdateRevision() !== null) {
            return to_route('operator-setup.post-update');
        }

        return $next($request);
    }
}
