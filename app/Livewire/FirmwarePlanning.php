<?php

namespace App\Livewire;

use App\Application\Observations;
use App\Domain\FirmwareTarget;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

#[Layout('components.layouts.app')]
#[Title('Firmware planning')]
class FirmwarePlanning extends Component
{
    public string $address = '';

    public string $targetOverride = '';

    public bool $authorized = false;

    /** @var array<string, mixed>|null */
    #[Locked]
    public ?array $firmwarePlan = null;

    public function plan(Observations $observations): void
    {
        $actor = auth()->guard()->user();
        if (! $actor instanceof User) {
            abort(403);
        }

        $this->firmwarePlan = null;
        $this->firmwarePlan = $observations->planFirmware($actor, trim($this->address), $this->targetOverride, $this->authorized);
    }

    public function render(): View
    {
        return view('livewire.firmware-planning', [
            'savedTarget' => DB::table('appliance_control')->where('id', 1)->value('target_firmware') ?? FirmwareTarget::DEFAULT->value,
            'firmwareOptions' => FirmwareTarget::options(),
        ]);
    }
}
