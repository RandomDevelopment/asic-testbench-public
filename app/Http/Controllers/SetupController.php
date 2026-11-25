<?php

namespace App\Http\Controllers;

use App\Application\Accounts;
use App\Domain\FirmwareTarget;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

class SetupController
{
    public function show(): mixed
    {
        abort_if(User::query()->exists(), 404);

        return view('setup');
    }

    public function store(Request $request, Accounts $accounts): mixed
    {
        abort_if(User::query()->exists(), 404);
        $input = $request->validate([
            'target_firmware' => ['sometimes', Rule::enum(FirmwareTarget::class)],
            'setup_code' => 'required|string|max:128', 'email' => 'required|email|max:255',
            'name' => 'required|string|max:255', 'password' => 'required|string|min:16|max:72|confirmed',
        ]);
        $expected = (string) config('development.setup_code');
        abort_unless(strlen($expected) >= 24 && hash_equals($expected, $input['setup_code']), 403);
        $user = $accounts->bootstrap($input['email'], $input['name'], $input['password'], FirmwareTarget::from($input['target_firmware'] ?? FirmwareTarget::DEFAULT->value));
        Auth::login($user);
        $request->session()->regenerate();

        return redirect('/observe');
    }
}
