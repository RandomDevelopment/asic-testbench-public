<?php

namespace App\Livewire;

use App\Application\Observations;
use App\Domain\DestinationDenied;
use App\Domain\FirmwareTarget;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

#[Layout('components.layouts.app')]
#[Title('Observe a miner')]
class Observation extends Component
{
    public string $targetOverride = '';

    /** @var array<string, mixed>|null */
    #[Locked]
    public ?array $firmwarePlan = null;

    public string $address = '';

    public int $minutes = 1;

    public bool $authorized = false;

    /** @var list<string> */
    public array $selected = [];

    public function start(Observations $observations): void
    {
        $this->firmwarePlan = null;
        $this->firmwarePlan = $observations->planFirmware($this->actor(), trim($this->address), $this->targetOverride, $this->authorized);
    }

    public function observe(Observations $observations): void
    {
        try {
            $observations->start($this->actor(), 'live', trim($this->address), $this->minutes, $this->authorized);
            session()->flash('status', 'Observation started. The scheduler saves samples independently of this browser.');
        } catch (\RuntimeException|DestinationDenied $error) {
            $this->addError('operation', 'Cannot start. Confirm the exact IPv4 address and authorization. Live access must be enabled in this deployment.');
        }
    }

    public function stop(string $id): void
    {
        app(Observations::class)->stop($this->actor(), $id);
        session()->flash('status', 'Sample collection stopped. The miner has NOT been stopped. Stop it manually.');
    }

    private function actor(): User
    {
        $actor = auth()->guard()->user();
        if (! $actor instanceof User) {
            abort(403);
        }

        return $actor;
    }

    public function render(): View
    {
        $runs = DB::table('observation_runs')->where('mode', 'live')->orderByDesc('id')->limit(20)->get();
        $latest = [];
        foreach ($runs as $run) {
            $sample = DB::table('observation_samples')->where('run_id', $run->id)->orderByDesc('id')->first();
            $latest[$run->id] = $sample === null ? null : ['at' => $sample->observed_at, 'mode' => $sample->mode, 'data' => $sample->data === null ? null : json_decode($sample->data, true), 'error' => $sample->error];
        }

        $preference = DB::table('appliance_control')->where('id', 1)->value('target_firmware');

        return view('livewire.observation', [
            'runs' => $runs,
            'latest' => $latest,
            'needsFirmwareSetup' => config('development.appliance_mode') && $preference === null,
            'savedTarget' => $preference ?? FirmwareTarget::DEFAULT->value,
            'firmwareOptions' => FirmwareTarget::options(),
        ]);
    }
}
