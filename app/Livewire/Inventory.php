<?php

namespace App\Livewire;

use App\Application\MinerHistory;
use App\Application\MinerIdentity;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

#[Layout('components.layouts.app')]
#[Title('Inventory')]
class Inventory extends Component
{
    public string $candidate = '';

    #[Locked]
    public string $decisionId = '';

    #[Locked]
    public string $reviewedCandidate = '';

    public string $miner = '';

    public string $reason = '';

    public string $resolutionType = '';

    public string $historyMiner = '';

    public function review(MinerIdentity $identity): void
    {
        $this->resetErrorBag();
        $this->validate(['candidate' => 'required|exists:discovery_candidates,id']);
        $decision = $identity->match($this->actor(), $this->candidate);
        $this->decisionId = $decision['id'];
        $this->reviewedCandidate = $this->candidate;
        $this->miner = '';
        $this->resolutionType = '';
        $this->reason = '';
    }

    public function resolve(MinerIdentity $identity): void
    {
        $this->resetErrorBag();
        if ($this->candidate !== $this->reviewedCandidate || $this->reviewedCandidate === '') {
            throw ValidationException::withMessages(['candidate' => 'Review the selected candidate before resolving it.']);
        }
        $decision = $identity->resolve($this->actor(), $this->decisionId, $this->miner === '' ? null : $this->miner, $this->reason, $this->resolutionType);
        $this->decisionId = $decision['id'];
        $this->reason = '';
    }

    protected function actor(): User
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

        return view('livewire.inventory', ['candidates' => $available ? DB::table('discovery_candidates')->orderByDesc('id')->limit(50)->get() : [], 'miners' => $available ? DB::table('miners')->orderByDesc('id')->get() : [], 'decision' => $this->decisionId === '' ? null : DB::table('identity_decisions')->where('id', $this->decisionId)->first(), 'observation' => $this->reviewedCandidate === '' ? null : DB::table('discovery_candidates')->where('id', $this->reviewedCandidate)->first(), 'history' => $available && $this->historyMiner !== '' ? app(MinerHistory::class)->timeline($this->historyMiner) : [], 'identifiers' => $available && $this->historyMiner !== '' ? app(MinerHistory::class)->identifiers($this->historyMiner) : [], 'conflicts' => $available && $this->historyMiner !== '' ? app(MinerHistory::class)->conflicts($this->historyMiner) : []]);
    }
}
