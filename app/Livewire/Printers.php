<?php

namespace App\Livewire;

use App\Application\Printing;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('components.layouts.app')]
#[Title('Printers')]
class Printers extends Component
{
    use WithPagination;

    public string $name = '';

    public string $backend = 'replay';

    public string $uri = 'ipp://192.0.2.10:631/ipp/print';

    public string $credentialRef = '';

    public string $replayScenario = 'ready';

    public function save(): void
    {
        app(Printing::class)->configure($this->actor(), ['name' => $this->name, 'backend' => $this->backend, 'uri' => $this->uri, 'credential_ref' => $this->credentialRef === '' ? null : $this->credentialRef, 'replay_scenario' => $this->replayScenario]);
        $this->name = '';
        session()->flash('status', 'Printer configuration saved. Check its capabilities before printing.');
    }

    public function check(string $printer): void
    {
        $result = app(Printing::class)->check($this->actor(), $printer);
        session()->flash('status', 'Printer check: '.$result['reason'].'.');
    }

    public function testPage(string $printer): void
    {
        $id = app(Printing::class)->request($this->actor(), $printer, null);
        session()->flash('status', 'Test-page request '.$id.' recorded. Acceptance does not prove printing.');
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

        return view('livewire.printers', ['printers' => DB::table('printers')->orderBy('name')->get(), 'jobs' => DB::table('print_jobs')->join('printers', 'printers.id', '=', 'print_jobs.printer_id')->select('print_jobs.*', 'printers.name as printer_name', 'printers.backend')->orderByDesc('print_jobs.id')->simplePaginate(50), 'checks' => DB::table('printer_checks')->whereIn('id', DB::table('printer_checks')->selectRaw('MAX(id)')->groupBy('printer_id'))->get()->keyBy('printer_id')]);
    }
}
