<?php

namespace App\Livewire;

use App\Application\Backups;
use App\Application\Maintenance;
use App\Application\Releases;
use App\Application\Updates;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use RuntimeException;

#[Layout('components.layouts.app')]
#[Title('Appliance status')]
class Appliance extends Component
{
    public string $directory = '';

    public string $reason = '';

    public string $channel = 'stable';

    public string $scheduledAt = '';

    public function mount(): void
    {
        Gate::authorize('administrative-configuration');
        $control = DB::table('appliance_control')->where('id', 1)->first();
        $this->channel = $control->channel;
        $this->scheduledAt = $control->scheduled_at === null ? '' : Carbon::parse($control->scheduled_at)->format('Y-m-d\TH:i');
    }

    public function admit(): void
    {
        $this->perform(fn () => app(Releases::class)->admit($this->actor(), $this->directory), 'Signed local candidate admitted for replay verification.');
    }

    public function backup(): void
    {
        $this->perform(fn () => app(Backups::class)->create($this->actor(), $this->reason), 'Encrypted database backup verified.');
    }

    public function verifyBackup(string $id): void
    {
        $this->perform(fn () => app(Backups::class)->verify($id), 'Backup authentication, metadata and schema verified.');
    }

    public function update(string $candidate): void
    {
        $this->perform(fn () => app(Updates::class)->request($this->actor(), $candidate), 'Replay update requested. The sustained idle gate still applies.');
    }

    public function authorizeRecovery(string $id): void
    {
        $this->perform(fn () => app(Releases::class)->authorizeRecovery($this->actor(), $id, $this->reason), 'Recovery of this exact saved candidate authorized for replay. Request its update separately.');
    }

    public function schedule(): void
    {
        $this->perform(fn () => app(Updates::class)->schedule($this->actor(), $this->channel, $this->scheduledAt === '' ? null : $this->scheduledAt), 'Replay channel and schedule recorded.');
    }

    private function perform(\Closure $operation, string $message): void
    {
        Gate::authorize('administrative-configuration');
        try {
            $operation();
            session()->flash('status', $message);
        } catch (RuntimeException) {
            $this->addError('operation', 'The operation was blocked or verification failed. Check the recorded evidence and setup requirements.');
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

    public function render(): View
    {
        Gate::authorize('administrative-configuration');

        return view('livewire.appliance', ['control' => DB::table('appliance_control')->where('id', 1)->first(), 'blockers' => app(Maintenance::class)->blockers(), 'candidates' => DB::table('release_candidates')->orderByDesc('id')->limit(50)->get(), 'backups' => DB::table('appliance_backups')->orderByDesc('id')->limit(50)->get(), 'updates' => DB::table('appliance_updates')->orderByDesc('id')->limit(50)->get(), 'events' => DB::table('appliance_events')->orderByDesc('id')->limit(50)->get()]);
    }
}
