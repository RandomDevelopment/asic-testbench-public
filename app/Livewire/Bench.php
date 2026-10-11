<?php

namespace App\Livewire;

use App\Application\Discovery;
use App\Jobs\DiscoverAddress;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

#[Layout('components.layouts.app')]
#[Title('Bench')]
class Bench extends Component
{
    public string $scope = '192.0.2.0/30';

    public int $timeoutMs = 30000;

    public string $selectedRun = '';

    #[Locked]
    public string $runId = '';

    public function startDiscovery(Discovery $discovery): void
    {
        $this->resetErrorBag();
        $this->runId = $discovery->start($this->actor(), $this->scope, $this->timeoutMs);
    }

    public function cancelDiscovery(Discovery $discovery): void
    {
        $discovery->cancel($this->actor(), $this->runId);
    }

    public function loadDiscovery(): void
    {
        $this->actor();
        $this->validate(['selectedRun' => 'required|exists:discovery_runs,id']);
        $this->runId = $this->selectedRun;
    }

    public function refreshProgress(): void
    {
        $this->actor();
        // Redispatch is safe after queue loss; committed progress chooses the next address.
        if ($this->runId !== '' && DB::table('discovery_runs')->where('id', $this->runId)->whereIn('state', ['pending', 'running'])->exists()) {
            DiscoverAddress::dispatch($this->runId);
        }
    }

    private function actor(): User
    {
        $user = auth()->guard()->user();
        if (! $user instanceof User) {
            abort(403);
        }

        return $user;
    }

    public function render(): View
    {
        $runs = DB::table('discovery_runs')->orderByDesc('id');
        $history = auth()->guard()->user() instanceof User ? (clone $runs)->whereIn('state', ['pending', 'running'])->get()->merge((clone $runs)->whereNotIn('state', ['pending', 'running'])->limit(20)->get())->sortByDesc('id') : collect();

        return view('livewire.bench', ['history' => $history, 'run' => $this->runId === '' ? null : DB::table('discovery_runs')->where('id', $this->runId)->first(), 'candidates' => $this->runId === '' ? [] : DB::table('discovery_candidates')->where('run_id', $this->runId)->get(), 'errors' => $this->runId === '' ? [] : DB::table('discovery_errors')->where('run_id', $this->runId)->get()]);
    }
}
