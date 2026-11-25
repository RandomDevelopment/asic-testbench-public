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
        $preference = DB::table('appliance_control')->where('id', 1);
        if ($request->routeIs('target-firmware.setup')) {
            abort_unless(config('development.appliance_mode'), 404);
            abort_if($preference->whereNull('target_firmware')->update(['target_firmware' => $input['target_firmware']]) === 0, 409);
        } else {
            $preference->update(['target_firmware' => $input['target_firmware']]);
        }

        return back()->with('status', 'Target firmware preference saved.');
    }
}
