<?php

namespace App\Livewire;

use App\Application\Discovery;
use App\Application\MinerHistory;
use App\Application\MinerIdentity;
use App\Application\WorkflowLeases;
use App\Domain\DiscoveryScope;
use App\Domain\LeaseFailure;
use App\Infrastructure\DhcpNetwork;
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
    public string $scope = '';

    public int $timeoutMs = 30000;

    public string $selectedRun = '';

    public string $leaseClaim = '';

    public string $leaseReason = '';

    public function mount(DhcpNetwork $network): void
    {
        $this->scope = $network->scope((string) config('discovery.dhcp_lease_directory'));
    }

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

    public function resumeDiscovery(Discovery $discovery): void
    {
        $this->resetErrorBag();
        $this->runId = $discovery->resume($this->actor(), $this->runId);
    }

    public function loadDiscovery(): void
    {
        $this->actor();
        $this->validate(['selectedRun' => 'required|exists:discovery_runs,id']);
        $this->runId = $this->selectedRun;
    }

    public function refreshProgress(Discovery $discovery): void
    {
        $this->actor();
        if ($this->runId !== '') {
            $discovery->enqueue($this->runId);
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

        $links = $available ? app(MinerIdentity::class)->currentLinks()->keyBy('miner_id') : collect();
        $benchSlots = $available ? DB::table('bench_slots')->join('sites', 'sites.id', '=', 'bench_slots.site_id')->leftJoin('miners', 'miners.id', '=', 'bench_slots.active_miner_id')->select('bench_slots.*', 'sites.name as site_name', 'miners.model')->orderBy('sites.name')->orderBy('bench_slots.name')->get() : collect();
        $slotWorkflows = $available ? DB::table('workflow_runs')->whereIn('slot_id', $benchSlots->pluck('id')->all())->orderByRaw('completed_at IS NULL DESC')->orderByDesc('created_at')->orderByDesc('id')->get()->groupBy('slot_id') : collect();
        $slotRuns = collect();
        foreach ($benchSlots as $slot) {
            $link = $links->get($slot->active_miner_id);
            $facts = $link === null ? [] : json_decode($link->facts, true, flags: JSON_THROW_ON_ERROR);
            $observation = $link === null ? null : DB::table('discovery_candidates')->join('identity_decisions', 'identity_decisions.candidate_id', '=', 'discovery_candidates.id')->where('identity_decisions.id', $link->decision_id)->select('discovery_candidates.*')->first();
            $slot->mac_address = $facts['mac_address'] ?? null;
            $slot->ip_address = $observation->address ?? null;
            $slot->candidate_id = $observation->id ?? null;
            $slot->decision_id = $link->decision_id ?? null;
            $slot->conflicted = $slot->active_miner_id !== null && ($link === null || app(MinerHistory::class)->conflicts($slot->active_miner_id)->isNotEmpty());
            $assignment = DB::table('bench_assignment_events')->where('slot_id', $slot->id)->orderByDesc('sequence')->value('id');
            $workflows = $slotWorkflows->get($slot->id, collect());
            foreach ($workflows as $workflow) {
                $snapshot = json_decode($workflow->target_snapshot, true, flags: JSON_THROW_ON_ERROR);
                $workflow->current_target = $link !== null && ! $slot->conflicted && $workflow->miner_id === $slot->active_miner_id && $workflow->chassis_id === $link->chassis_id && ($snapshot['controller_id'] ?? null) === $link->controller_id && ($snapshot['decision_id'] ?? null) === $link->decision_id && ($snapshot['assignment_event_id'] ?? null) === $assignment;
            }
            $slotRuns->put($slot->id, $workflows->firstWhere('current_target', true) ?? $workflows->first());
        }

        $run = $this->runId === '' ? null : DB::table('discovery_runs')->select('*')
            ->selectSub(DB::table('discovery_candidates')->whereColumn('run_id', 'discovery_runs.id')->selectRaw('count(*)'), 'found')
            ->where('id', $this->runId)->first();

        return view('livewire.bench', [
            'benchSlots' => $benchSlots, 'slotRuns' => $slotRuns, 'history' => $history, 'leases' => $leases, 'run' => $run,
            'total' => $run === null ? 0 : (new DiscoveryScope($run->scope, $run->timeout_ms))->count,
            'remaining' => $run === null ? [] : app(Discovery::class)->remainingRanges($run),
            'candidates' => $run === null ? [] : DB::table('discovery_candidates')->where('run_id', $this->runId)->get(),
            'discoveryErrors' => $run === null ? [] : DB::table('discovery_errors')->where('run_id', $this->runId)->get(),
        ]);
    }
}
