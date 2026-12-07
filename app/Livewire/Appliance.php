<?php

namespace App\Livewire;

use App\Application\ApplianceAddress;
use App\Application\Backups;
use App\Application\DevelopmentUpdatePreferences;
use App\Models\User;
use Illuminate\Contracts\View\View;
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

    public function backup(): void
    {
        $this->perform(fn () => app(Backups::class)->create($this->actor(), $this->reason), 'Database backup verified.');
    }

    public function verifyBackup(string $id): void
    {
        $this->perform(fn () => app(Backups::class)->verify($id), 'Backup integrity, metadata and schema verified.');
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

    public function setAutomaticUpdates(bool $enabled): void
    {
        $this->perform(fn () => app(DevelopmentUpdatePreferences::class)->setAutomatic($enabled), $enabled
            ? 'Automatic updates enabled.'
            : 'Automatic updates disabled.');
    }

    public function render(): View
    {
        Gate::authorize('administrative-configuration');

        $preferences = app(DevelopmentUpdatePreferences::class);

        return view('livewire.appliance', [
            'applianceAddress' => app(ApplianceAddress::class)->resolve(request()),
            'developmentUpdate' => $preferences->status(),
            'automaticUpdates' => $preferences->automatic(),
            'updatePreferencesAvailable' => $preferences->available(),
            'backups' => DB::table('appliance_backups')->orderByDesc('id')->limit(50)->get(),
        ]);
    }
}
