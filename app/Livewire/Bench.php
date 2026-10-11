<?php

namespace App\Livewire;

use App\Application\Discovery;
use App\Application\WorkflowLeases;
use App\Domain\LeaseFailure;
use App\Jobs\DiscoverAddress;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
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

    public string $leaseClaim = '';

    public string $leaseReason = '';

    public function recoverLease(WorkflowLeases $leases): void
    {
        $this->resetErrorBag();
        try {
            $leases->recover($this->actor(), $this->leaseClaim, $this->leaseReason);
        } catch (LeaseFailure) {
            throw ValidationException::withMessages(['leaseClaim' => 'Only an expired current lease can be recovered.']);
        }
        $this->leaseReason = '';
        session()->flash('status', 'Expired workflow lease recovered.');
    }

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
        $available = auth()->guard()->user() instanceof User;
        $claims = DB::table('workflow_lease_claims')->join('users', 'users.id', '=', 'workflow_lease_claims.actor_id')->join('bench_slots', 'bench_slots.id', '=', 'workflow_lease_claims.slot_id')->select('workflow_lease_claims.*', 'users.name as actor_name', 'bench_slots.name as slot_name')->orderByDesc('workflow_lease_claims.id');
        $leases = $available ? (clone $claims)->where('workflow_lease_claims.state', 'active')->get()->merge((clone $claims)->where('workflow_lease_claims.state', '!=', 'active')->limit(20)->get())->sortByDesc('id') : collect();

        $runs = DB::table('discovery_runs')->orderByDesc('id');
        $history = $available ? (clone $runs)->whereIn('state', ['pending', 'running'])->get()->merge((clone $runs)->whereNotIn('state', ['pending', 'running'])->limit(20)->get())->sortByDesc('id') : collect();

        return view('livewire.bench', ['history' => $history, 'run' => $this->runId === '' ? null : DB::table('discovery_runs')->where('id', $this->runId)->first(), 'candidates' => $this->runId === '' ? [] : DB::table('discovery_candidates')->where('run_id', $this->runId)->get(), 'errors' => $this->runId === '' ? [] : DB::table('discovery_errors')->where('run_id', $this->runId)->get(), 'leases' => $leases]);
    }
}
