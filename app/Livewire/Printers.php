<?php

namespace App\Livewire;

use App\Application\AppliancePrinterBridge;
use App\Application\Printing;
use App\Infrastructure\Printing\DirectIpp;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('components.layouts.app')]
#[Title('Printers')]
class Printers extends Component
{
    use WithPagination;

    public string $reason = '';

    public string $alternatePrinter = '';

    #[Locked]
    public string $reprintIntent = '';

    public function mount(): void
    {
        $this->reprintIntent = (string) Str::uuid();
        if (! app()->environment('testing')) {
            $this->backend = 'direct_ipp';
            $this->uri = '';
        }
        $bridge = app(AppliancePrinterBridge::class);
        if ($bridge->available()) {
            $status = $bridge->status();
            $this->bridgeQueue = $status['queue'] ?? 'HP_DeskJet_2700';
            $this->bridgeTargetUri = $status['target_uri'] ?? '';
        }
    }

    public string $name = '';

    public string $backend = 'replay';

    public string $uri = 'ipp://192.0.2.10:631/ipp/print';

    public string $credentialRef = '';

    public string $replayScenario = 'ready';

    public string $bridgeName = 'HP_DeskJet_2700';

    public string $bridgeQueue = 'HP_DeskJet_2700';

    public string $bridgeTargetUri = '';

    public function save(): void
    {
        app(Printing::class)->configure($this->actor(), ['name' => $this->name, 'backend' => app()->environment('testing') ? $this->backend : 'direct_ipp', 'uri' => $this->uri, 'credential_ref' => $this->credentialRef === '' ? null : $this->credentialRef, 'replay_scenario' => app()->environment('testing') ? $this->replayScenario : 'ready']);
        $this->name = '';
        session()->flash('status', 'Printer configuration saved. Check its capabilities before printing.');
    }

    public function saveBridge(): void
    {
        $id = app(AppliancePrinterBridge::class)->configure($this->actor(), $this->bridgeName, $this->bridgeQueue, $this->bridgeTargetUri);
        session()->flash('status', 'CUPS printer bridge saved ('.$id.'). Check capabilities once the bridge status is ready.');
    }

    public function check(string $printer): void
    {
        abort_unless($this->printers()->where('id', $printer)->exists(), 404);
        $result = app(Printing::class)->check($this->actor(), $printer);
        session()->flash('status', 'Printer check: '.$result['reason'].'.');
    }

    public function testPage(string $printer): void
    {
        abort_unless($this->printers()->where('id', $printer)->exists(), 404);
        $id = app(Printing::class)->request($this->actor(), $printer, null);
        session()->flash('status', 'Test-page request '.$id.' recorded. Acceptance does not prove printing.');
    }

    public function retryStatus(string $id): void
    {
        abort_unless($this->jobs()->where('print_jobs.id', $id)->exists(), 404);
        app(Printing::class)->retryStatus($this->actor(), $id);
        session()->flash('status', 'Status check requested. No document was resubmitted.');
    }

    public function cancel(string $id): void
    {
        abort_unless($this->jobs()->where('print_jobs.id', $id)->exists(), 404);
        app(Printing::class)->cancel($this->actor(), $id, $this->reason);
        session()->flash('status', 'Cancellation requested. Check the exact job status.');
    }

    public function confirm(string $id): void
    {
        abort_unless($this->jobs()->where('print_jobs.id', $id)->exists(), 404);
        app(Printing::class)->confirm($this->actor(), $id, $this->reason);
        session()->flash('status', 'Physical printing was manually confirmed. Automated history is retained.');
    }

    public function reprint(string $id): void
    {
        abort_unless($this->jobs()->where('print_jobs.id', $id)->exists(), 404);
        $printer = $this->alternatePrinter ?: DB::table('print_jobs')->where('id', $id)->value('printer_id');
        abort_unless($this->printers()->where('id', $printer)->exists(), 404);
        $copy = app(Printing::class)->reprint($this->actor(), $id, $printer, $this->reason, $this->reprintIntent);
        session()->flash('status', 'Explicit linked reprint '.$copy.' recorded.');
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
        Gate::authorize('print-submit');
        $bridge = app(AppliancePrinterBridge::class);

        return view('livewire.printers', [
            'printers' => $this->printers()->orderBy('name')->get(),
            'jobs' => $this->jobs()->select('print_jobs.*', 'printers.name as printer_name', 'printers.backend')->orderByDesc('print_jobs.id')->simplePaginate(50),
            'checks' => DB::table('printer_checks')->whereIn('id', DB::table('printer_checks')->selectRaw('MAX(id)')->groupBy('printer_id'))->get()->keyBy('printer_id'),
            'printerBridgeAvailable' => $bridge->available(),
            'printerBridge' => $bridge->status(),
            'printerLiveEnabled' => DirectIpp::enabled(),
        ]);
    }

    private function printers(): Builder
    {
        return DB::table('printers')->when(! app()->environment('testing'), fn ($query) => $query->where('backend', 'direct_ipp'));
    }

    private function jobs(): Builder
    {
        return DB::table('print_jobs')->join('printers', 'printers.id', '=', 'print_jobs.printer_id')
            ->when(! app()->environment('testing'), fn ($query) => $query->where('printers.backend', 'direct_ipp')->whereNull('print_jobs.artifact_id'));
    }
}
