<?php

namespace App\Livewire;

use App\Application\Benches;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

#[Layout('components.layouts.app')]
#[Title('Administration')]
class Administration extends Component
{
    public string $siteName = '';

    public string $timezone = 'UTC';

    public string $siteId = '';

    public string $slotName = '';

    public function createSite(Benches $benches): void
    {
        $this->siteId = $benches->createSite($this->actor(), $this->siteName, $this->timezone);
        $this->siteName = '';
        session()->flash('status', 'Site created. Add its physical slots below.');
    }

    public function createSlot(Benches $benches): void
    {
        $benches->createSlot($this->actor(), $this->siteId, $this->slotName);
        $this->slotName = '';
        session()->flash('status', 'Empty bench slot created.');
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
        Gate::authorize('administrative-configuration');

        return view('livewire.administration', ['targetFirmware' => DB::table('appliance_control')->where('id', 1)->value('target_firmware'), 'sites' => DB::table('sites')->orderBy('name')->get(), 'benchSlots' => DB::table('bench_slots')->join('sites', 'sites.id', '=', 'bench_slots.site_id')->select('bench_slots.*', 'sites.name as site_name')->orderBy('sites.name')->orderBy('bench_slots.name')->get()]);
    }
}
