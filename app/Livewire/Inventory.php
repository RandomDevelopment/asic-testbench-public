<?php

namespace App\Livewire;

use App\Application\Benches;
use App\Application\ChassisFacts;
use App\Application\DuplicateDetection;
use App\Application\FirmwareEvidence;
use App\Application\MinerHistory;
use App\Application\MinerIdentity;
use App\Application\Profiles;
use App\Domain\LeaseFailure;
use App\Domain\WorkflowFailure;
use App\Infrastructure\MinerAgent\Failure;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

#[Layout('components.layouts.app')]
#[Title('Inventory')]
class Inventory extends Component
{
    #[Url]
    public string $candidate = '';

    public string $assignmentSlot = '';

    public string $assignmentReason = '';

    #[Locked]
    public string $loadedAssignmentSlot = '';

    #[Locked]
    public ?string $loadedAssignmentMiner = null;

    #[Locked]
    public ?string $loadedAssignmentEvent = null;

    public string $workflowSlot = '';

    public string $workflowProfile = '';

    #[Locked]
    public string $workflowKey = '';

    #[Locked]
    public string $workflowId = '';

    #[Locked]
    public string $decisionId = '';

    #[Locked]
    public string $reviewedCandidate = '';

    public string $miner = '';

    public string $reason = '';

    public string $resolutionType = '';

    public string $historyMiner = '';

    #[Locked]
    public string $loadedFactMiner = '';

    #[Locked]
    public string $loadedChassis = '';

    #[Locked]
    public ?string $loadedFactId = null;

    public string $stickerModel = '';

    public string $stickerRating = '';

    public string $owner = '';

    public string $condition = '';

    public string $factReason = '';

    public bool $physicalConfirmed = false;

    public function mount(): void
    {
        if ($this->candidate !== '') {
            $decision = DB::table('identity_decisions')->where('candidate_id', $this->candidate)->orderByDesc('sequence')->first();
            if ($decision !== null) {
                $this->decisionId = $decision->id;
                $this->reviewedCandidate = $this->candidate;
                $this->workflowKey = (string) Str::uuid();
            }
        }
    }

    public function loadAssignment(): void
    {
        $this->actor();
        $this->validate(['assignmentSlot' => 'required|exists:bench_slots,id']);
        $this->loadedAssignmentSlot = $this->assignmentSlot;
        $this->loadedAssignmentMiner = DB::table('bench_slots')->where('id', $this->assignmentSlot)->value('active_miner_id');
        $this->loadedAssignmentEvent = DB::table('bench_assignment_events')->where('slot_id', $this->assignmentSlot)->orderByDesc('sequence')->value('id');
        $this->assignmentReason = '';
    }

    public function assignMiner(Benches $benches): void
    {
        $this->checkAssignmentForm();
        if ($this->candidate !== $this->reviewedCandidate || $this->reviewedCandidate === '') {
            throw ValidationException::withMessages(['candidate' => 'Review the selected identity before assigning it.']);
        }
        try {
            $benches->assign($this->actor(), $this->decisionId, $this->loadedAssignmentSlot, $this->loadedAssignmentEvent, $this->assignmentReason);
        } catch (WorkflowFailure) {
            throw ValidationException::withMessages(['assignmentSlot' => 'The identity, assignment or workflow ownership changed. Reload the slot and review the current identity.']);
        }
        $this->loadAssignment();
        $this->workflowSlot = $this->loadedAssignmentSlot;
        session()->flash('status', 'Reviewed miner assigned. Association history retained.');
    }

    public function unassignMiner(Benches $benches): void
    {
        $this->checkAssignmentForm();
        if ($this->loadedAssignmentMiner === null) {
            throw ValidationException::withMessages(['assignmentSlot' => 'Load an occupied slot before removing its miner.']);
        }
        try {
            $benches->unassign($this->actor(), $this->loadedAssignmentSlot, $this->loadedAssignmentMiner, $this->loadedAssignmentEvent, $this->assignmentReason);
        } catch (WorkflowFailure) {
            throw ValidationException::withMessages(['assignmentSlot' => 'The assignment or workflow ownership changed. Reload the slot. Incomplete workflows must finish safety verification before removal.']);
        }
        $this->loadAssignment();
        $this->workflowSlot = '';
        session()->flash('status', 'Miner unassigned. Association history retained.');
    }

    private function checkAssignmentForm(): void
    {
        $this->resetErrorBag();
        if ($this->loadedAssignmentSlot === '' || $this->assignmentSlot !== $this->loadedAssignmentSlot) {
            throw ValidationException::withMessages(['assignmentSlot' => 'Load the selected slot before changing its assignment.']);
        }
    }

    public function loadFacts(ChassisFacts $facts): void
    {
        $this->actor();
        $this->resetErrorBag();
        $this->loadedChassis = $facts->chassisForMiner($this->historyMiner);
        $this->loadedFactMiner = $this->historyMiner;
        $current = $facts->current($this->loadedChassis);
        $this->loadedFactId = $current->id ?? null;
        $data = $current === null ? [] : json_decode($current->facts, true, flags: JSON_THROW_ON_ERROR);
        $this->stickerModel = $data['sticker_model'] ?? '';
        $this->stickerRating = isset($data['sticker_hashrate_ths']) ? rtrim(rtrim(number_format($data['sticker_hashrate_ths'], 6, '.', ''), '0'), '.') : '';
        $this->owner = $data['owner'] ?? '';
        $this->condition = $data['visual_condition'] ?? '';
        $this->factReason = '';
        $this->physicalConfirmed = false;
    }

    public function saveFacts(ChassisFacts $facts): void
    {
        $this->resetErrorBag();
        if ($this->loadedFactMiner === '' || $this->loadedFactMiner !== $this->historyMiner || $this->loadedChassis !== $facts->chassisForMiner($this->historyMiner)) {
            throw ValidationException::withMessages(['facts' => 'Load the selected miner chassis facts before saving.']);
        }
        $this->validate(['physicalConfirmed' => 'accepted', 'stickerRating' => ['nullable', 'regex:/^\d{1,7}(\.\d{1,6})?$/D']]);
        $data = ['sticker_model' => trim($this->stickerModel) === '' ? null : trim($this->stickerModel), 'sticker_hashrate_ths' => $this->stickerRating === '' ? null : (float) $this->stickerRating, 'owner' => trim($this->owner) === '' ? null : trim($this->owner), 'visual_condition' => trim($this->condition) === '' ? null : trim($this->condition)];
        $this->loadedFactId = $facts->record($this->actor(), $this->loadedChassis, $data, $this->factReason, $this->loadedFactId);
        $this->physicalConfirmed = false;
        $this->factReason = '';
        session()->flash('status', 'Chassis facts recorded. Previous entries remain in history.');
    }

    public function review(MinerIdentity $identity): void
    {
        $this->resetErrorBag();
        $this->validate(['candidate' => 'required|exists:discovery_candidates,id']);
        $decision = $identity->match($this->actor(), $this->candidate);
        $this->decisionId = $decision['id'];
        $this->reviewedCandidate = $this->candidate;
        $this->workflowSlot = '';
        $this->workflowProfile = '';
        $this->miner = '';
        $this->resolutionType = '';
        $this->reason = '';
        $this->workflowKey = (string) Str::uuid();
        $this->workflowId = '';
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
        $this->workflowKey = (string) Str::uuid();
        $this->workflowId = '';
        $this->workflowSlot = '';
        $this->workflowProfile = '';
    }

    public function startAttempt(DuplicateDetection $detection): void
    {
        if ($this->candidate !== $this->reviewedCandidate || $this->reviewedCandidate === '') {
            throw ValidationException::withMessages(['candidate' => 'Review the selected candidate before starting a test attempt.']);
        }
        $this->validate(['workflowSlot' => 'required|exists:bench_slots,id', 'workflowProfile' => 'required|exists:profile_versions,id']);
        try {
            $this->workflowId = $detection->start($this->actor(), $this->decisionId, $this->workflowSlot, $this->workflowProfile, $this->workflowKey);
        } catch (WorkflowFailure|LeaseFailure $failure) {
            if ($failure instanceof WorkflowFailure && $failure->getMessage() === 'unsupported') {
                throw ValidationException::withMessages(['workflowProfile' => 'Publish a profile with a supported timing policy before starting a test.']);
            }
            throw ValidationException::withMessages(['candidate' => 'Identity or target ownership changed. Review the current intake warnings.']);
        }
        $this->workflowKey = (string) Str::uuid();
        session()->flash('status', 'Workflow recorded. View its progress in Workflows.');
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

        $outstanding = DB::table('identity_decisions as current')->whereIn('current.outcome', ['ambiguous', 'conflicting'])->whereNotExists(function ($query): void {
            $query->selectRaw('1')->from('identity_decisions as newer')->whereColumn('newer.candidate_id', 'current.candidate_id')->whereColumn('newer.sequence', '>', 'current.sequence');
        })->select('current.candidate_id');
        $candidates = $available ? DB::table('discovery_candidates')->whereIn('id', $outstanding)->get()->merge(DB::table('discovery_candidates')->orderByDesc('id')->limit(50)->get())->unique('id')->sortByDesc('id') : collect();
        $profiles = $available ? DB::table('profile_versions')->whereIn('schema_version', [2, Profiles::SCHEMA_VERSION])->join('profiles', 'profiles.id', '=', 'profile_versions.profile_id')->select('profile_versions.id', 'profile_versions.version', 'profiles.name')->orderBy('profiles.name')->orderByDesc('version')->get() : collect();
        $selectedProfile = $profiles->firstWhere('id', $this->workflowProfile);
        $profilePlan = null;
        $profilePlanError = null;
        if ($selectedProfile !== null) {
            try {
                $profilePlan = app(Profiles::class)->configuration($selectedProfile->id);
            } catch (ValidationException) {
                $profilePlanError = 'The selected profile version could not be verified. Select a valid version.';
            }
        }

        $firmware = null;
        if ($available && $this->reviewedCandidate !== '') {
            try {
                $firmware = app(FirmwareEvidence::class)->candidate($this->reviewedCandidate);
            } catch (InvalidArgumentException|\JsonException|Failure) {
                $firmware = null;
            }
        }

        return view('livewire.inventory', ['firmware' => $firmware, 'assignmentHistory' => $available && $this->loadedAssignmentSlot !== '' && $this->loadedAssignmentSlot === $this->assignmentSlot ? DB::table('bench_assignment_events')->join('users', 'users.id', '=', 'bench_assignment_events.actor_id')->where('slot_id', $this->loadedAssignmentSlot)->select('bench_assignment_events.*', 'users.name as actor_name')->orderBy('sequence')->get() : [], 'intake' => $available && $this->decisionId !== '' ? app(DuplicateDetection::class)->inspect($this->decisionId) : null, 'benchSlots' => $available ? DB::table('bench_slots')->join('sites', 'sites.id', '=', 'bench_slots.site_id')->select('bench_slots.*', 'sites.name as site_name')->orderBy('sites.name')->orderBy('bench_slots.name')->get() : [], 'profiles' => $profiles, 'profilePlan' => $profilePlan, 'profilePlanError' => $profilePlanError, 'candidates' => $candidates, 'miners' => $available ? DB::table('miners')->orderByDesc('id')->get() : [], 'decision' => $this->decisionId === '' ? null : DB::table('identity_decisions')->where('id', $this->decisionId)->first(), 'observation' => $this->reviewedCandidate === '' ? null : DB::table('discovery_candidates')->where('id', $this->reviewedCandidate)->first(), 'history' => $available && $this->historyMiner !== '' ? app(MinerHistory::class)->timeline($this->historyMiner) : [], 'identifiers' => $available && $this->historyMiner !== '' ? app(MinerHistory::class)->identifiers($this->historyMiner) : [], 'conflicts' => $available && $this->historyMiner !== '' ? app(MinerHistory::class)->conflicts($this->historyMiner) : [], 'factHistory' => $available && $this->loadedChassis !== '' && $this->loadedFactMiner === $this->historyMiner ? app(ChassisFacts::class)->history($this->loadedChassis) : []]);
    }
}
