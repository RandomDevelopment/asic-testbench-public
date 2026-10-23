<?php

namespace Tests\Database;

use App\Application\FirmwareCatalog;
use App\Livewire\FirmwareCatalogView;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CatalogArtifacts;
use Tests\Support\InventoryFixtures;
use Tests\Support\ReusesDatabaseSchema;
use Tests\TestCase;

class FirmwareCatalogUploadTest extends TestCase
{
    use InventoryFixtures;
    use ReusesDatabaseSchema;

    protected function tearDown(): void
    {
        $this->app->instance('env', 'testing');
        File::deleteDirectory(storage_path('firmware-private'));
        File::deleteDirectory(storage_path('app/public/livewire-tmp'));
        parent::tearDown();
    }

    public static function diskOverrides(): array
    {
        return [
            'public default and temporary' => ['public', 'public'],
            'public default and remote temporary' => ['public', 's3'],
            'remote default and public temporary' => ['s3', 'public'],
            'remote default and temporary' => ['s3', 's3'],
        ];
    }

    #[DataProvider('diskOverrides')]
    public function test_production_upload_ignores_public_and_remote_environment_overrides(string $default, string $temporary): void
    {
        $this->app->instance('env', 'production');
        $environment = Env::getRepository();
        $originalDefault = $environment->get('FILESYSTEM_DISK');
        $originalTemporary = $environment->get('LIVEWIRE_TEMPORARY_FILE_UPLOAD_DISK');
        try {
            $environment->set('FILESYSTEM_DISK', $default);
            $environment->set('LIVEWIRE_TEMPORARY_FILE_UPLOAD_DISK', $temporary);
            config(['filesystems' => require config_path('filesystems.php'), 'livewire.temporary_file_upload' => (require config_path('livewire.php'))['temporary_file_upload']]);
            $this->assertFalse($this->app->runningUnitTests());
            $this->assertSame($default, config('filesystems.default'));
            $this->assertSame('firmware-temporary', FileUploadConfiguration::disk());
            $publicFiles = Storage::disk('public')->allFiles();
            $localFiles = Storage::disk('local')->allFiles();
            $upload = UploadedFile::fake()->createWithContent('private-original.bin', CatalogArtifacts::BYTES);
            $relative = FileUploadConfiguration::storeTemporaryFile($upload, FileUploadConfiguration::disk());
            $path = FileUploadConfiguration::storage()->path($relative);
            $this->assertStringStartsWith(storage_path('firmware-private/tmp/'), $path);
            $this->assertSame(0600, fileperms($path) & 0777);
            $this->assertSame(0600, fileperms($path.'.json') & 0777);
            $this->assertSame(0700, fileperms(dirname($path)) & 0777);
            $this->assertSame(0700, fileperms(storage_path('firmware-private')) & 0777);
            $this->assertSame($publicFiles, Storage::disk('public')->allFiles());
            $this->assertSame($localFiles, Storage::disk('local')->allFiles());
            $this->assertFalse(FileUploadConfiguration::isUsingS3());
            $this->assertFalse(FileUploadConfiguration::isUsingGCS());
            $this->assertFalse(TemporaryUploadedFile::createFromLivewire(basename($relative))->isPreviewable());
        } finally {
            $originalDefault === null ? $environment->clear('FILESYSTEM_DISK') : $environment->set('FILESYSTEM_DISK', $originalDefault);
            $originalTemporary === null ? $environment->clear('LIVEWIRE_TEMPORARY_FILE_UPLOAD_DISK') : $environment->set('LIVEWIRE_TEMPORARY_FILE_UPLOAD_DISK', $originalTemporary);
        }
    }

    public function test_real_testing_upload_endpoint_can_store_before_any_storage_fake(): void
    {
        $this->assertTrue($this->app->runningUnitTests());
        $this->assertSame('tmp-for-tests', FileUploadConfiguration::disk());
        config(['filesystems.default' => 'public']);
        $this->actingAs($this->operator(true));
        $upload = UploadedFile::fake()->createWithContent('private-test-original.bin', CatalogArtifacts::BYTES);
        $url = URL::temporarySignedRoute('livewire.upload-file', now()->addMinutes(5), [], false);
        $signed = $this->post($url, ['files' => [$upload]])->assertOk()->json('paths.0');
        $temporary = TemporaryUploadedFile::createFromLivewire(TemporaryUploadedFile::extractPathFromSignedPath($signed));
        $this->assertStringStartsWith(storage_path('firmware-private/tmp/'), $temporary->getRealPath());
        $this->assertFileExists($temporary->getRealPath().'.json');
        $this->assertSame(CatalogArtifacts::BYTES, file_get_contents($temporary->getRealPath()));
        $this->assertSame([], Storage::disk('public')->allFiles('livewire-tmp'));
    }

    public function test_upload_endpoint_requires_an_administrator_and_signed_request(): void
    {
        $url = URL::temporarySignedRoute('livewire.upload-file', now()->addMinutes(5), [], false);
        $upload = UploadedFile::fake()->createWithContent('private-original.bin', CatalogArtifacts::BYTES);
        $this->postJson($url, ['files' => [$upload]])->assertUnauthorized();
        $this->actingAs($this->operator())->postJson($url, ['files' => [$upload]])->assertForbidden();
        $this->actingAs($this->operator(true))->postJson(strtok($url, '?'), ['files' => [$upload]])->assertUnauthorized();
        $this->assertDirectoryDoesNotExist(storage_path('firmware-private'));
    }

    public function test_production_intake_removes_temporary_bytes_and_filename_sidecar_on_success_and_failure(): void
    {
        $this->actingAs($this->operator(true));
        $this->app->instance('env', 'production');
        config(['filesystems.default' => 'public']);
        foreach (['policy', 'metadata', 'digest', 'admitted'] as $outcome) {
            $upload = UploadedFile::fake()->createWithContent('private-original.bin', CatalogArtifacts::BYTES);
            $relative = FileUploadConfiguration::storeTemporaryFile($upload, FileUploadConfiguration::disk());
            $path = FileUploadConfiguration::storage()->path($relative);
            $temporary = TemporaryUploadedFile::createFromLivewire(basename($relative));
            $component = new FirmwareCatalogView;
            $component->upload = $temporary;
            $manifest = CatalogArtifacts::manifest();
            if ($outcome === 'digest') {
                $manifest['sha256'] = str_repeat('0', 64);
            }
            $component->metadata = $outcome === 'metadata' ? '{broken' : json_encode($manifest);
            $component->authorized = $outcome !== 'policy';
            try {
                $component->intake(app(FirmwareCatalog::class));
                $this->assertSame('admitted', $outcome);
            } catch (ValidationException) {
                $this->assertNotSame('admitted', $outcome);
            }
            $this->assertFileDoesNotExist($path);
            $this->assertFileDoesNotExist($path.'.json');
            $this->assertNull($component->upload);
            $this->assertFalse($component->authorized);
            $this->assertSame([], FileUploadConfiguration::storage()->allFiles());
        }
        $this->assertSame([], Storage::disk('public')->allFiles('livewire-tmp'));
        $this->assertSame(1, DB::table('firmware_artifacts')->count());
        $this->assertSame(CatalogArtifacts::BYTES, file_get_contents(storage_path('firmware-private/'.$component->manifestId)));
    }

    public function test_production_intake_removes_temporary_bytes_and_metadata_when_authorization_is_lost(): void
    {
        $this->app->instance('env', 'production');
        $this->actingAs($this->operator());
        $upload = UploadedFile::fake()->createWithContent('private-original.bin', CatalogArtifacts::BYTES);
        $relative = FileUploadConfiguration::storeTemporaryFile($upload, FileUploadConfiguration::disk());
        $path = FileUploadConfiguration::storage()->path($relative);
        $component = new FirmwareCatalogView;
        $component->upload = TemporaryUploadedFile::createFromLivewire(basename($relative));
        try {
            $component->intake(app(FirmwareCatalog::class));
            $this->fail('A non-administrator was allowed to intake an upload.');
        } catch (AuthorizationException) {
            $this->assertFileDoesNotExist($path);
            $this->assertFileDoesNotExist($path.'.json');
            $this->assertSame(0, DB::table('firmware_artifacts')->count());
        }
    }
}
