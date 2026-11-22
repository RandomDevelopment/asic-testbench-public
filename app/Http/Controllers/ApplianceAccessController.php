<?php

namespace App\Http\Controllers;

use App\Application\Accounts;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class ApplianceAccessController
{
    public function store(Request $request, Accounts $accounts): RedirectResponse
    {
        $input = $request->validate(['email' => 'required|email|max:255', 'password' => 'required|string|min:16|max:72|confirmed']);
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);
        $accounts->protectAppliance($actor, $input['email'], $input['password']);
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/login')->with('status', 'Password protection enabled. Log in with your chosen credentials.');
    }
}
