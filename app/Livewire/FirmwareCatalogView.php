<?php

namespace App\Livewire;

use App\Application\FirmwareCatalog;
use App\Application\Profiles;
use App\Domain\CanonicalJson;
use App\Domain\WorkflowFailure;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

#[Layout('components.layouts.app')]
#[Title('Firmware catalog')]
class FirmwareCatalogView extends Component
{
    use WithFileUploads;

    public mixed $upload = null;

    public string $metadata = '';

    public bool $authorized = false;

    public string $manifestId = '';

    public string $profileVersion = '';

    public string $reason = '';

    #[Locked]
    public string $verification = '';

    public function mount(): void
    {
        $this->actor();
    }

    public function intake(FirmwareCatalog $catalog): void
    {
        try {
            $actor = $this->actor();
            $this->resetErrorBag();
            $this->validate(['upload' => 'required|file|max:12288', 'metadata' => 'required|string|max:16384', 'authorized' => 'accepted']);
            try {
                $manifest = CanonicalJson::decode($this->metadata);
            } catch (\JsonException) {
                throw ValidationException::withMessages(['metadata' => 'Enter a valid metadata JSON object with unique keys.']);
            }
            if (! is_array($manifest) || ! $this->upload instanceof TemporaryUploadedFile) {
                throw ValidationException::withMessages(['metadata' => 'Enter a metadata JSON object and a private artifact file.']);
            }
            $this->manifestId = $catalog->intake($actor, $manifest, $this->upload->getRealPath(), $this->authorized);
            $this->metadata = '';
            session()->flash('status', 'Artifact admitted after metadata and SHA-256 verification. Driver support remains synthetic only.');
        } finally {
            if ($this->upload instanceof TemporaryUploadedFile) {
                FileUploadConfiguration::storage()->delete([
                    FileUploadConfiguration::path($this->upload->getFilename()),
                    FileUploadConfiguration::path($this->upload->getFilename().'.json'),
                ]);
            }
            $this->upload = null;
            $this->authorized = false;
        }
    }

    public function inspect(FirmwareCatalog $catalog): void
    {
        $this->actor();
        $this->verification = '';
        try {
            $this->verification = json_encode($catalog->revision($this->manifestId), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
        } catch (WorkflowFailure) {
            throw ValidationException::withMessages(['artifact' => 'Verification failed. Check revocation, private bytes and metadata integrity.']);
        }
    }

    public function selectForProfile(FirmwareCatalog $catalog, Profiles $profiles): void
    {
        $actor = $this->actor();
        $this->resetErrorBag();
        $this->validate(['profileVersion' => 'required|exists:profile_versions,id', 'manifestId' => 'required|exists:firmware_artifacts,id']);
        $catalog->validateSelection([$this->manifestId]);
        $configuration = $profiles->configuration($this->profileVersion);
        if (! in_array($this->manifestId, $configuration['firmware_catalog'], true)) {
            $configuration['firmware_catalog'][] = $this->manifestId;
        }
        $profile = DB::table('profile_versions')->where('id', $this->profileVersion)->value('profile_id');
        $this->profileVersion = $profiles->publish($actor, $profile, $configuration);
        session()->flash('status', 'New profile version published with the exact catalog manifest. Select that version for a site on the Profiles page.');
    }

    public function revoke(FirmwareCatalog $catalog): void
    {
        $catalog->revoke($this->actor(), $this->manifestId, $this->reason);
        $this->verification = '';
        session()->flash('status', 'Revoked. Existing frozen plans must fail verification before further use.');
    }

    public function purge(FirmwareCatalog $catalog): void
    {
        $catalog->purge($this->actor(), $this->manifestId);
        $this->verification = '';
        session()->flash('status', 'Private bytes removed. Immutable catalog and withdrawal history retained.');
    }

    public function cleanupOrphans(FirmwareCatalog $catalog): void
    {
        $removed = $catalog->cleanupOrphans($this->actor());
        session()->flash('status', $removed.' abandoned intake files removed.');
    }

    private function actor(): User
    {
        $actor = auth()->guard()->user();
        if (! $actor instanceof User) {
            abort(403);
        }
        Gate::forUser($actor)->authorize('administrative-configuration');

        return $actor;
    }

    public function render(): View
    {
        $this->actor();

        return view('livewire.firmware-catalog-view', [
            'artifacts' => DB::table('firmware_artifacts')->leftJoin('firmware_artifact_revocations', 'firmware_artifacts.id', '=', 'firmware_artifact_revocations.artifact_id')->select('firmware_artifacts.id', 'firmware_artifacts.sha256', 'firmware_artifacts.created_at', 'firmware_artifact_revocations.artifact_id as revoked')->orderByDesc('firmware_artifacts.created_at')->get(),
            'versions' => DB::table('profile_versions')->join('profiles', 'profiles.id', '=', 'profile_versions.profile_id')->select('profile_versions.id', 'profiles.name', 'profile_versions.version')->orderBy('profiles.name')->orderBy('profile_versions.version')->get(),
        ]);
    }
}
