<?php

namespace App\Livewire;

use App\Application\Profiles;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

#[Layout('components.layouts.app')]
#[Title('Profiles')]
class ProfileEditor extends Component
{
    public string $version = '';

    #[Locked]
    public string $loadedVersion = '';

    public string $name = '';

    public string $configuration = '';

    public string $site = '';

    public function loadVersion(Profiles $profiles): void
    {
        $this->resetErrorBag();
        session()->forget('status');
        $this->validate(['version' => 'required|exists:profile_versions,id']);
        $this->configuration = '';
        $this->loadedVersion = '';
        $data = $profiles->configuration($this->version);
        $this->configuration = json_encode($data, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
        $this->loadedVersion = $this->version;
    }

    public function installDefaults(Profiles $profiles): void
    {
        $this->resetErrorBag();
        session()->forget('status');
        $profiles->installDefaults($this->actor());
        session()->flash('status', 'Default profiles installed.');
    }

    public function save(Profiles $profiles): void
    {
        $this->resetErrorBag();
        session()->forget('status');
        if ($this->version !== $this->loadedVersion || $this->loadedVersion === '') {
            throw ValidationException::withMessages(['version' => 'View the selected version before saving changes.']);
        }
        $profiles->configuration($this->version);
        $data = $this->document();
        $row = DB::table('profile_versions')->where('id', $this->version)->first();
        abort_unless($row !== null, 404);
        $this->version = $profiles->publish($this->actor(), $row->profile_id, $data);
        $this->loadedVersion = $this->version;
        session()->flash('status', 'A new immutable version was saved.');
    }

    public function cloneProfile(Profiles $profiles): void
    {
        $this->resetErrorBag();
        session()->forget('status');
        if ($this->version !== $this->loadedVersion || $this->loadedVersion === '') {
            throw ValidationException::withMessages(['version' => 'View the selected version before cloning.']);
        }
        $profiles->configuration($this->version);
        $profile = $profiles->create($this->actor(), $this->name, $this->document());
        $this->version = (string) DB::table('profile_versions')->where('profile_id', $profile)->where('version', 1)->value('id');
        $this->loadVersion($profiles);
        session()->flash('status', 'Profile cloned.');
    }

    public function selectProfile(Profiles $profiles): void
    {
        $this->resetErrorBag();
        session()->forget('status');
        $this->validate(['site' => 'required|exists:sites,id', 'version' => 'required|exists:profile_versions,id']);
        $profiles->select($this->actor(), $this->site, $this->version);
        session()->flash('status', 'Site profile version selected.');
    }

    private function actor(): User
    {
        $user = auth()->guard()->user();
        if (! $user instanceof User) {
            abort(403);
        }

        return $user;
    }

    /** @return array<string, mixed> */
    private function document(): array
    {
        try {
            $data = json_decode($this->configuration, true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw ValidationException::withMessages(['configuration' => 'Enter a valid configuration JSON object.']);
        }
        if (! is_array($data)) {
            throw ValidationException::withMessages(['configuration' => 'Enter a configuration object.']);
        }

        return $data;
    }

    public function render(): View
    {
        return view('livewire.profiles', ['versions' => DB::table('profile_versions')->join('profiles', 'profiles.id', '=', 'profile_versions.profile_id')->select('profile_versions.id', 'profiles.name', 'profile_versions.version')->orderBy('profiles.name')->orderBy('profile_versions.version')->get(), 'sites' => DB::table('sites')->get()]);
    }
}
