<?php

namespace App\Http\Controllers;

use App\Application\Accounts;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Sleep;
use Illuminate\Support\Timebox;
use Illuminate\Validation\ValidationException;

class SessionController
{
    public function store(Request $request): RedirectResponse
    {
        $credentials = $request->validate(['email' => 'required|email|max:255', 'password' => 'required|string|max:255']);
        Accounts::validatePasswordLength($credentials['password']);
        $sourceKey = 'login-source:'.hash('sha256', (string) $request->ip());
        if (RateLimiter::hit($sourceKey, 60) > 30) {
            Sleep::usleep(200_000);
            throw ValidationException::withMessages(['email' => 'The supplied credentials could not be verified.']);
        }
        $account = User::query()->where('email', $credentials['email'])->first();
        $identity = $account?->getKey() ?? mb_strtolower(trim($credentials['email']), 'UTF-8');
        $key = 'login:'.hash('sha256', $identity.'|'.$request->ip());
        if (RateLimiter::hit($key, 60) > 5) {
            // Keep account throttling independent of the configured password hash cost.
            (new Timebox)->call(function () use ($credentials) {
                Hash::make($credentials['password']);
            }, 200_000);
            throw ValidationException::withMessages(['email' => 'The supplied credentials could not be verified.']);
        }
        $authenticated = DB::transaction(function () use ($credentials) {
            $account = User::query()->where('email', $credentials['email'])->lockForUpdate()->first();
            if ($account === null) {
                return (new Timebox)->call(function () use ($credentials) {
                    Hash::make($credentials['password']);

                    return false;
                }, 200_000);
            }

            return Auth::attempt($credentials);
        });
        if (! $authenticated) {
            throw ValidationException::withMessages(['email' => 'The supplied credentials could not be verified.']);
        }
        RateLimiter::clear($key);
        $request->session()->regenerate();
        $user = $request->user();
        if ($user instanceof User) {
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
