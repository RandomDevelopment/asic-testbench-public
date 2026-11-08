<?php

namespace App\Livewire;

use App\Application\Observations;
use App\Domain\DestinationDenied;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

#[Layout('components.layouts.app')]
#[Title('Observe a miner')]
class Observation extends Component
{
    public string $mode = 'replay';

    public string $address = '';

    public int $minutes = 1;

    public bool $authorized = false;

    /** @var list<string> */
    public array $selected = [];

    public function start(): void
    {
        try {
            app(Observations::class)->start($this->actor(), $this->mode, trim($this->address), $this->minutes, $this->authorized);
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
        $runs = DB::table('observation_runs')->orderByDesc('id')->limit(20)->get();
        $latest = [];
        foreach ($runs as $run) {
            $sample = DB::table('observation_samples')->where('run_id', $run->id)->orderByDesc('id')->first();
            $latest[$run->id] = $sample === null ? null : ['at' => $sample->observed_at, 'mode' => $sample->mode, 'data' => $sample->data === null ? null : json_decode($sample->data, true), 'error' => $sample->error];
        }

        return view('livewire.observation', ['runs' => $runs, 'latest' => $latest]);
    }
}
