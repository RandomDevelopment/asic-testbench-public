<?php

namespace App\Livewire;

use App\Application\BenchDiscovery;
use App\Application\BenchLog;
use App\Application\BenchTests;
use App\Application\Observations;
use App\Application\OperatorSetup;
use App\Application\Printing;
use App\Application\VnishBenchAgent;
use App\Domain\BenchTimeline;
use App\Domain\BenchTiming;
use App\Domain\CanonicalJson;
use App\Domain\DestinationDenied;
use App\Infrastructure\Printing\DirectIpp;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use RuntimeException;

#[Layout('components.layouts.app')]
#[Title('Bench')]
class Observation extends Component
{
    public string $address = '';

    public int $minutes = 30;

    public string $slot = '';

    public string $rating = '';

    public string $owner = '';

    public string $keepMining = 'site';

    #[Locked]
    public string $keepMiningSite = '';

    /** @var array{address:string,mac:?string,serial:?string}|null */
    #[Locked]
    public ?array $discoverySelection = null;

    #[Locked]
    public ?string $discoveredSerial = null;

    public function mount(OperatorSetup $setup): void
    {
        $this->keepMiningSite = (string) $setup->control()->value('bench_site_id');
        $this->keepMining = session()->get($this->keepMiningKey(), 'site');
    }

    private function keepMiningKey(): string
    {
        return 'bench.keep_mining.'.$this->actor()->getKey().'.'.$this->keepMiningSite;
    }

    /** @var array<string,mixed>|null */
    #[Locked]
    public ?array $identityPreview = null;

    public bool $authorized = false;

    public function discover(BenchDiscovery $discovery, OperatorSetup $setup, bool $force = false): void
    {
        abort_if($setup->pending(), 403);
        $discovery->requestScan($this->actor(), $setup->control()->first(), $force);
    }

    public function selectDiscovered(string $address, string $run, BenchDiscovery $discovery, OperatorSetup $setup): void
    {
        abort_if($setup->pending(), 403);
        $actor = $this->actor();
        Gate::forUser($actor)->authorize('discovery');
        $control = $setup->control()->first();
        $miner = $discovery->selectedMiner($control, $address, $run);
        if ($miner === null) {
            $this->addError('address', 'Choose an identified miner from the current scan or enter its IPv4 address manually.');

            return;
        }
        $this->resetErrorBag();
        $this->address = $address;
        $this->updatedAddress();
        $this->discoverySelection = ['address' => $address, 'mac' => $miner['mac'] ?? null, 'serial' => $miner['serial'] ?? null];
        $this->discoveredSerial = $miner['serial'] ?? null;
        $this->rating = (string) (app(BenchTests::class)->discoveredRating($miner) ?? '');
        BenchLog::record('discovered miner selected', $miner['run'], ['operator_id' => $actor->getKey(), 'address' => $address]);
    }

    public function recall(BenchTests $tests, BenchDiscovery $discovery, OperatorSetup $setup): void
    {
        $this->resetErrorBag();
        $discovered = $this->discoveredMiner($discovery, $setup);
        if ($this->discoverySelection !== null && $discovered === null) {
            $this->addError('address', 'Discovery results changed. Choose the miner again before reading saved details.');

            return;
        }
        try {
            $history = $tests->recall($this->actor(), trim($this->address), $this->authorized
                || $tests->matchesSlot($discovered, $this->slot), $discovered);
            $this->identityPreview = $history['identity'];
            $this->owner = $history['owner'] ?? '';
            $this->rating = $history['rating'] === null ? $this->rating : (string) $history['rating'];
        } catch (RuntimeException $failure) {
            $this->addError('address', BenchTimeline::failureReason($failure->getMessage()) ?? 'Could not verify the live identity for this address.');
        }
    }

    public function updatedAddress(): void
    {
        $this->reset('identityPreview', 'owner', 'rating', 'authorized', 'discoverySelection', 'discoveredSerial');
    }

    public function updatedSlot(): void
    {
        $this->authorized = false;
    }

    /** @return array<string,mixed>|null */
    private function discoveredMiner(BenchDiscovery $discovery, OperatorSetup $setup): ?array
    {
        return $discovery->currentSelection($setup->control()->first(), trim($this->address), $this->discoverySelection);
    }

    public function start(BenchTests $tests): void
    {
        $this->resetErrorBag();
        $this->validate(['keepMining' => 'required|in:site,stop,keep']);
        try {
            $tests->start($this->actor(), trim($this->address), $this->slot, [
                'owner' => trim($this->owner), 'rating' => trim($this->rating), 'minutes' => $this->minutes,
                'keep_running' => $this->keepMining === 'site' ? null : $this->keepMining === 'keep', 'authorized' => $this->authorized,
            ], $this->identityPreview, $this->discoverySelection, $this->keepMiningSite);
            session()->put($this->keepMiningKey(), $this->keepMining);
            $this->reset('address');
            $this->updatedAddress();
            session()->flash('status', 'Test started. Bench will verify the miner identity first.');
        } catch (RuntimeException|DestinationDenied) {
            $this->addError('operation', 'Cannot start. Check the exact miner address, physical slot, and live bench settings.');
        }
    }

    public function stop(string $id, BenchTests $tests): void
    {
        $tests->abort($this->actor(), $id);
        session()->flash('status', 'Stop requested. Bench will verify the miner has stopped.');
    }

    public function verifyStopped(string $id, BenchTests $tests): void
    {
        $tests->requestStopVerification($this->actor(), $id);
    }

    public function printReport(string $id, Printing $printing, OperatorSetup $setup): void
    {
        $actor = $this->actor();
        abort_unless(DB::table('observation_runs')->where(['mode' => 'live', 'id' => $id])->whereNotNull('report')->exists(), 404);
        app(VnishBenchAgent::class)->event('Print clicked', $id, ['operator_id' => $actor->getKey()]);
        try {
            $printer = $this->printerId($setup);
            if ($printer === null || ! DirectIpp::enabled()) {
                throw ValidationException::withMessages(['print' => 'Configure an enabled IPP printer before printing.']);
            }
            $job = $printing->request($actor, $printer, null, observationRun: $id);
            app(VnishBenchAgent::class)->event('print job selected', $id, ['job_id' => $job, 'printer_id' => $printer]);
        } catch (\Throwable $failure) {
            app(VnishBenchAgent::class)->event('Print failed', $id, ['error_type' => $failure::class]);
            throw $failure;
        }
    }

    private function printerId(OperatorSetup $setup): ?string
    {
        return $setup->control()->value('bench_printer_id') ?? DB::table('printers')
            ->where(['name' => 'HP_DeskJet_2700', 'backend' => 'direct_ipp'])->orderBy('id')->value('id');
    }

    private function actor(): User
    {
        $actor = auth()->guard()->user();
        if (! $actor instanceof User) {
            abort(403);
        }

        return $actor;
    }

    public function render(OperatorSetup $setup, BenchDiscovery $discovery): View
    {
        $control = $setup->control()->first();
        $runs = Observations::listedLiveRuns()->get(['id', 'address', 'state', 'started_at', 'duration_seconds', 'bench_slot_id', 'stage', 'step_token', 'bench_context', 'bench_progress', 'print_ready', DB::raw('report IS NOT NULL as has_report'), DB::raw("JSON_UNQUOTE(JSON_EXTRACT(report, '$.text_report.status')) as report_status")]);
        $latest = [];
        foreach ($runs as $run) {
            $sample = DB::table('observation_samples')->where('run_id', $run->id)->whereIn('mode', ['live', 'unsupported', 'unavailable'])->orderByDesc('id')->first();
            $latest[$run->id] = $sample === null ? null : ['at' => $sample->observed_at, 'mode' => $sample->mode, 'data' => $sample->mode === 'live' && $sample->data !== null ? json_decode($sample->data, true) : null];
            $run->test = $run->bench_progress === null ? null : CanonicalJson::decode($run->bench_progress);
            $run->unit = ($run->bench_context === null ? null : (CanonicalJson::decode($run->bench_context)['identity'] ?? null))
                ?? $run->test['installed'] ?? null;
            $run->timeline = $run->test['timeline'] ?? [];
            if ($run->test !== null && $run->state === 'active' && $run->timeline === []) {
                $run->timeline[] = ['stage' => $run->stage, 'status' => $run->step_token === null ? 'Pending' : 'In progress'];
            }
            $run->stage_progress = [
                'identify' => [$run->test['identity_confirmations'] ?? 0, $run->test['identity_required'] ?? 2, 'matching identity reads'],
                'warm_up' => [$run->test['warm_seconds'] ?? 0, BenchTiming::WARMUP, 'seconds of continuous hashing'],
                'measuring' => [$run->test['elapsed'] ?? 0, $run->duration_seconds, 'measured seconds'],
            ];
        }
        $site = $setup->site($control);
        $discoveryDisabled = $discovery->disabled($control->miner_scope);

        return view('livewire.observation', [
            'runs' => $runs, 'latest' => $latest, 'site' => $site,
            'benchSlots' => $site === null ? collect() : DB::table('bench_slots')->where('site_id', $site->id)->orderBy('name')->pluck('name', 'id'),
            'scope' => $control->miner_scope, 'benchEnabled' => config('development.live_enabled') && config('development.bench_enabled') && $control->miner_scope !== null,
            'discoveryDisabled' => $discoveryDisabled,
            'requiresConfirmation' => ! app(BenchTests::class)->matchesSlot($this->discoveredMiner($discovery, $setup), $this->slot),
            'discoveryScan' => $discoveryDisabled === null ? $discovery->latest($control) : null,
            'printer' => DB::table('printers')->where(['id' => $this->printerId($setup), 'backend' => 'direct_ipp'])->value('name'),
            'printerAvailable' => DirectIpp::enabled(),
            'printJobs' => DB::table('print_jobs')->whereIn('observation_run_id', $runs->pluck('id'))->latest('id')->get(['id', 'state', 'reason', 'observation_run_id'])->groupBy('observation_run_id'),
        ]);
    }
}
