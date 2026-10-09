<?php

namespace App\Http\Controllers;

use App\Application\Accounts;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Sleep;
use Illuminate\Validation\ValidationException;

class SessionController
{
    public function store(Request $request): RedirectResponse
    {
        $credentials = $request->validate(['email' => 'required|email|max:255', 'password' => 'required|string|max:255']);
        Accounts::validatePasswordLength($credentials['password']);
        $account = User::query()->where('email', $credentials['email'])->first();
        $identity = $account?->getKey() ?? mb_strtolower(trim($credentials['email']), 'UTF-8');
        $key = 'login:'.hash('sha256', $identity.'|'.$request->ip());
        if (RateLimiter::tooManyAttempts($key, 5)) {
            // Match Laravel's default failed-login timebox as well as its error response.
            Sleep::usleep(200_000);
            throw ValidationException::withMessages(['email' => 'The supplied credentials could not be verified.']);
        }
        $authenticated = DB::transaction(function () use ($credentials) {
            User::query()->where('email', $credentials['email'])->lockForUpdate()->first();

            return Auth::attempt($credentials);
        });
        if (! $authenticated) {
            RateLimiter::hit($key, 60);
            throw ValidationException::withMessages(['email' => 'The supplied credentials could not be verified.']);
        }
        RateLimiter::clear($key);
        $request->session()->regenerate();
        $user = $request->user();
        if ($user instanceof User) {
            $request->session()->put('password_hash_web', Auth::guard('web')->hashPasswordForCookie($user->getAuthPassword()));
            Accounts::record($user, 'login', $user);
        }

        return redirect()->intended('/bench');
    }

    public function destroy(Request $request): RedirectResponse
    {
        $user = $request->user();
        if ($user instanceof User) {
            Accounts::record($user, 'logout', $user);
        }
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/login');
    }
}
