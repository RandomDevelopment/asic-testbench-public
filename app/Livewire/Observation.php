<?php

namespace App\Livewire;

use App\Application\BenchLog;
use App\Application\Observations;
use App\Application\OperatorSetup;
use App\Application\Printing;
use App\Domain\DestinationDenied;
use App\Infrastructure\Printing\DirectIpp;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use RuntimeException;

#[Layout('components.layouts.app')]
#[Title('Bench')]
class Observation extends Component
{
    public string $address = '';

    public int $minutes = 1;

    public bool $authorized = false;

    public function start(Observations $observations): void
    {
        $this->resetErrorBag();
        try {
            $observations->start($this->actor(), 'live', trim($this->address), $this->minutes, $this->authorized);
            $this->authorized = false;
            session()->flash('status', 'Observation started. Readings are saved while the appliance runs.');
        } catch (RuntimeException|DestinationDenied $error) {
            $this->addError('operation', 'Cannot start. Check the miner IPv4 address and confirm live access is enabled.');
        }
    }

    public function stop(string $id): void
    {
        abort_unless(DB::table('observation_runs')->where(['mode' => 'live', 'id' => $id])->exists(), 404);
        app(Observations::class)->stop($this->actor(), $id);
        session()->flash('status', 'Observation stopped. Stop the miner manually.');
    }

    public function printReport(string $id, Printing $printing, OperatorSetup $setup): void
    {
        $actor = $this->actor();
        abort_unless(DB::table('observation_runs')->where(['mode' => 'live', 'id' => $id])->whereNotNull('report')->exists(), 404);
        BenchLog::record('Print clicked', $id, ['operator_id' => $actor->getKey()]);
        try {
            $printer = $setup->control()->value('bench_printer_id');
            if ($printer === null || ! DirectIpp::enabled()) {
                throw ValidationException::withMessages(['print' => 'Configure an enabled IPP printer before printing.']);
            }
            $job = $printing->request($actor, $printer, null, observationRun: $id);
            BenchLog::record('print job selected', $id, ['job_id' => $job, 'printer_id' => $printer]);
        } catch (\Throwable $failure) {
            BenchLog::record('Print failed', $id, ['error_type' => $failure::class]);
            throw $failure;
        }
    }

    private function actor(): User
    {
        $actor = auth()->guard()->user();
        if (! $actor instanceof User) {
            abort(403);
        }

        return $actor;
    }

    public function render(OperatorSetup $setup): View
    {
        $control = $setup->control()->first();
        $runs = DB::table('observation_runs')->where('mode', 'live')->orderByDesc('id')->limit(20)->get(['id', 'address', 'state', 'started_at', 'ended_at', 'duration_seconds', DB::raw('report IS NOT NULL as has_report'), DB::raw("JSON_UNQUOTE(JSON_EXTRACT(report, '$.text_report.status')) as report_status")]);
        $latest = [];
        foreach ($runs as $run) {
            $sample = DB::table('observation_samples')->where('run_id', $run->id)->whereIn('mode', ['live', 'unsupported', 'unavailable'])->orderByDesc('id')->first();
            $latest[$run->id] = $sample === null ? null : ['at' => $sample->observed_at, 'mode' => $sample->mode, 'data' => $sample->mode === 'live' && $sample->data !== null ? json_decode($sample->data, true) : null];
            $run->elapsed_seconds = max(0, (int) Carbon::parse($run->started_at)->diffInSeconds($run->ended_at === null ? now() : Carbon::parse($run->ended_at)));
        }
        $site = $setup->site($control);

        return view('livewire.observation', [
            'runs' => $runs, 'latest' => $latest, 'site' => $site,
            'benchSlots' => $site === null ? collect() : DB::table('bench_slots')->where('site_id', $site->id)->orderBy('name')->pluck('name'),
            'scope' => $control->miner_scope, 'liveEnabled' => config('development.live_enabled'),
            'printer' => DB::table('printers')->where(['id' => $control->bench_printer_id, 'backend' => 'direct_ipp'])->value('name'),
            'printerAvailable' => DirectIpp::enabled(),
            'printJobs' => DB::table('print_jobs')->whereIn('observation_run_id', $runs->pluck('id'))->latest('id')->get(['id', 'state', 'reason', 'observation_run_id'])->groupBy('observation_run_id'),
        ]);
    }
}
