<?php

namespace App\Http\Controllers;

use App\Domain\FirmwareTarget;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class TargetFirmwareController
{
    public function store(Request $request): RedirectResponse
    {
        $input = $request->validate(['target_firmware' => ['required', Rule::enum(FirmwareTarget::class)]]);
        DB::table('appliance_control')->where('id', 1)->increment('settings_revision', 1, ['target_firmware' => $input['target_firmware']]);

        return back()->with('status', 'Target firmware preference saved.');
    }
}
