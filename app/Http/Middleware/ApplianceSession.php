<?php

namespace App\Http\Middleware;

use App\Application\Accounts;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class ApplianceSession
{
    public function handle(Request $request, Closure $next): mixed
    {
        $localId = $request->session()->get('appliance_local_user');
        $local = $localId === null ? null : User::query()->where('id', $localId)->first();
        if ($localId !== null && (! config('development.appliance_mode') || ! $local?->getAttribute('appliance_local') || $request->user()?->getKey() !== $localId)) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }
        if (! Auth::check() && ($operator = app(Accounts::class)->applianceOperator()) !== null) {
            Auth::login($operator);
            $request->session()->regenerate();
            $request->session()->put('appliance_local_user', $operator->getKey());
        }

        return $next($request);
    }
}
