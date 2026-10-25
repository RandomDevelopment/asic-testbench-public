<?php

namespace App\Livewire;

use App\Application\Components;
use App\Application\Evaluations;
use App\Application\FirmwareTransitions;
use App\Application\Telemetry;
use App\Application\TerminalSafety;
use App\Application\Workflows;
use App\Application\WorkflowScheduler;
use App\Domain\LeaseFailure;
use App\Domain\WorkflowFailure;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

#[Layout('components.layouts.app')]
#[Title('Workflows')]
class WorkflowIndex extends Component
{
    #[Url(as: 'run')]
    public string $selectedRun = '';

    #[Url(as: 'sample')]
    public string $selectedSample = '';

    public string $selectedAction = '';

    public string $safetyReason = '';

    #[Locked]
    public string $runId = '';

    #[Locked]
    public int $version = 0;

    public function mount(): void
    {
        if ($this->selectedRun !== '') {
            $this->loadRun();
        }
    }

    public function loadRun(): void
    {
        $this->actor();
        $this->validate(['selectedRun' => 'required|exists:workflow_runs,id']);
        $this->runId = $this->selectedRun;
        $this->version = (int) DB::table('workflow_runs')->where('id', $this->runId)->value('version');
    }

    public function abortRun(Workflows $workflows): void
    {
        try {
            $workflows->abort($this->actor(), $this->runId, $this->version, (string) Str::uuid());
        } catch (WorkflowFailure) {
            throw ValidationException::withMessages(['selectedRun' => 'The workflow changed or cannot be aborted. Reload its current state.']);
        }
        $this->version = (int) DB::table('workflow_runs')->where('id', $this->runId)->value('version');
    }

    public function cancelAction(WorkflowScheduler $scheduler): void
    {
        abort_unless(DB::table('workflow_actions')->where('id', $this->selectedAction)->where('workflow_id', $this->runId)->exists(), 404);
        try {
            $scheduler->cancel($this->actor(), $this->selectedAction);
        } catch (LeaseFailure|WorkflowFailure) {
            throw ValidationException::withMessages(['selectedAction' => 'The workflow changed or cannot be cancelled safely. Reload its current state.']);
        }
        $this->version = (int) DB::table('workflow_runs')->where('id', $this->runId)->value('version');
    }

    public function retrySafety(TerminalSafety $safety): void
    {
        try {
            $safety->retry($this->actor(), $this->runId, $this->safetyReason);
        } catch (LeaseFailure|WorkflowFailure) {
            throw ValidationException::withMessages(['safetyReason' => 'Safety verification cannot retry with uncertain effects or conflicting target ownership. Review the identified miner and retained evidence.']);
        }
        $this->safetyReason = '';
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
        $this->actor();
        $runs = DB::table('workflow_runs')->whereNull('completed_at')->get()->merge(DB::table('workflow_runs')->whereNotNull('completed_at')->orderByDesc('created_at')->limit(50)->get())->sortByDesc('created_at')->sortByDesc(fn ($run) => $run->safety_state === 'attention_required' || $run->state === 'safety_attention')->values();
        $run = $this->runId === '' ? null : DB::table('workflow_runs')->where('id', $this->runId)->first();
        $targetSlot = $run === null ? null : DB::table('bench_slots')->join('sites', 'sites.id', '=', 'bench_slots.site_id')->where('bench_slots.id', $run->slot_id)->select('bench_slots.name', 'sites.name as site_name')->first();

        if ($run !== null && ! $runs->contains('id', $run->id)) {
            $runs->push($run);
        }

        $captures = $run === null ? collect() : DB::table('telemetry_artifacts')->where('workflow_id', $run->id)->orderByDesc('collected_at')->orderByDesc('id')->limit(10)->get();
        $latest = DB::table('telemetry_samples')->whereIn('artifact_id', $captures->pluck('id'))->selectRaw('MAX(sequence) as sequence')->groupBy('artifact_id');
        $samples = DB::table('telemetry_samples')->whereIn('sequence', $latest)->get()->sortBy(fn ($sample) => $captures->search(fn ($capture) => $capture->id === $sample->artifact_id))->values();

        if ($run !== null && $this->selectedSample !== '' && ! $samples->contains('id', $this->selectedSample)) {
            $selected = DB::table('telemetry_samples')->where('workflow_id', $run->id)->where('id', $this->selectedSample)->first();
            if ($selected !== null) {
                $samples->push($selected);
            }
        }
        $measurements = [];
        foreach ($samples as $sample) {
            try {
                $measurements[$sample->id] = app(Telemetry::class)->document($sample);
            } catch (WorkflowFailure|\JsonException) {
                $measurements[$sample->id] = null;
            }
        }
        $components = DB::table('component_evidence')->whereIn('sample_id', $samples->pluck('id'))->orderBy('parser_version')->orderBy('id')->get()->groupBy('sample_id');
        $componentDocuments = [];
        foreach ($components as $interpretations) {
            foreach ($interpretations as $interpretation) {
                try {
                    $componentDocuments[$interpretation->id] = app(Components::class)->document($interpretation);
                } catch (WorkflowFailure|\JsonException) {
                    $componentDocuments[$interpretation->id] = null;
                }
            }
        }

        $evaluation = $run === null ? null : DB::table('test_evaluations')->where('workflow_id', $run->id)->orderByDesc('recorded_at')->orderByDesc('id')->first();
        $assessment = $evaluation === null ? null : app(Evaluations::class)->document($evaluation);
        $componentIds = array_map(fn ($reference) => substr($reference['ref'], strlen('component-evidence/')), array_filter($assessment['input_refs'] ?? [], fn ($reference) => str_starts_with($reference['ref'], 'component-evidence/')));
        $evaluationSamples = DB::table('component_evidence')->whereIn('id', $componentIds)->pluck('sample_id', 'id');
        $safety = $run === null ? null : DB::table('terminal_safety_requests')->where('workflow_id', $run->id)->first();
        $safetyEvents = $run === null ? collect() : DB::table('terminal_safety_events')->where('workflow_id', $run->id)->orderByDesc('sequence')->limit(20)->get();
        $firmware = [];
        $firmwareUnavailable = false;
        if ($run !== null) {
            try {
                $firmware = app(FirmwareTransitions::class)->timeline($this->actor(), $run->id);
            } catch (WorkflowFailure|\JsonException) {
                $firmwareUnavailable = true;
            }
        }

        return view('livewire.workflows', ['firmware' => $firmware, 'firmwareUnavailable' => $firmwareUnavailable, 'runs' => $runs, 'run' => $run, 'targetSlot' => $targetSlot, 'safety' => $safety, 'safetyEvents' => $safetyEvents, 'evaluation' => $evaluation, 'assessment' => $assessment, 'evaluationSamples' => $evaluationSamples, 'components' => $components, 'componentDocuments' => $componentDocuments, 'samples' => $samples, 'measurements' => $measurements, 'timing' => $run === null ? null : DB::table('test_timing_events')->where('workflow_id', $run->id)->orderByDesc('sequence')->first(), 'events' => $this->runId === '' ? [] : DB::table('workflow_events')->where('workflow_id', $this->runId)->orderBy('sequence')->get(), 'actions' => $this->runId === '' ? [] : DB::table('workflow_actions')->where('workflow_id', $this->runId)->orderBy('created_at')->get(), 'cancellations' => $this->runId === '' ? [] : DB::table('workflow_action_cancellations')->join('workflow_actions', 'workflow_actions.id', '=', 'workflow_action_cancellations.action_id')->where('workflow_actions.workflow_id', $this->runId)->whereColumn('workflow_action_cancellations.attempt_token', 'workflow_actions.attempt_token')->pluck('workflow_action_cancellations.action_id')->all()]);

    }
}
