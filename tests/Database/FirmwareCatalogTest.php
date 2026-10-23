<?php

namespace Tests\Database;

use App\Application\FirmwareCatalog;
use App\Application\Profiles;
use App\Domain\WorkflowFailure;
use App\Livewire\FirmwareCatalogView;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Support\CatalogArtifacts;
use Tests\Support\ReusesDatabaseSchema;
use Tests\TestCase;

class FirmwareCatalogTest extends TestCase
{
    use ReusesDatabaseSchema;

    public function test_profile_cannot_publish_unknown_or_unreviewed_manifest(): void
    {
        $actor = User::query()->create(['name' => 'Synthetic', 'email' => 'catalog@example.invalid', 'password' => 'synthetic-password-42', 'administrator' => true]);
        $configuration = config('profiles.defaults');
        $configuration['firmware_catalog'] = ['01ARZ3NDEKTSV4RRFFQ69G5FAV'];
        $this->expectException(ValidationException::class);
        app(Profiles::class)->create($actor, 'Unreviewed catalog', $configuration);
    }

    public function test_duplicate_catalog_choices_are_rejected_at_new_admission_boundaries(): void
    {
        [$actor, $id] = $this->intake();
        $profiles = app(Profiles::class);
        $version = $this->profile($actor, [$id]);
        $profile = DB::table('profile_versions')->where('id', $version)->value('profile_id');
        $configuration = $profiles->configuration($version);
        $configuration['firmware_catalog'] = [$id, $id];
        $document = json_encode($configuration, JSON_THROW_ON_ERROR);
        $legacy = (string) Str::ulid();
        DB::table('profile_versions')->insert(['id' => $legacy, 'profile_id' => $profile, 'version' => 2, 'schema_version' => 2, 'configuration' => $document, 'content_hash' => hash('sha256', $document), 'created_by' => $actor->getKey()]);
        $site = (string) Str::ulid();
        DB::table('sites')->insert(['id' => $site, 'name' => 'Synthetic', 'timezone' => 'UTC']);
        $profiles->select($actor, $site, $version);

        foreach ([
            fn () => app(FirmwareCatalog::class)->validateSelection([$id, $id]),
            fn () => $profiles->create($actor, 'Duplicate choices', $configuration),
            fn () => $profiles->publish($actor, $profile, $configuration),
            fn () => $profiles->select($actor, $site, $legacy),
        ] as $admit) {
            try {
                $admit();
                $this->fail('Duplicate catalog choices were admitted.');
            } catch (ValidationException $failure) {
                $this->assertArrayHasKey('firmware_catalog', $failure->errors());
            }
        }
        $this->assertSame(1, DB::table('profiles')->count());
        $this->assertSame(2, DB::table('profile_versions')->count());
        $this->assertSame($version, DB::table('sites')->where('id', $site)->value('profile_version_id'));
        $this->assertSame(1, DB::table('profile_selection_events')->count());
        $this->assertSame($configuration, $profiles->configuration($legacy));
    }

    private function actor(bool $administrator = true): User
    {
        return User::query()->create(['name' => 'Synthetic', 'email' => Str::ulid().'@example.invalid', 'password' => 'synthetic-password-42', 'administrator' => $administrator]);
    }

    private function intake(?array $metadata = null, ?string $bytes = null): array
    {
        $actor = $this->actor();
        $path = tempnam(sys_get_temp_dir(), 'catalog-text-');
        file_put_contents($path, $bytes ?? CatalogArtifacts::BYTES);
        try {
            $id = app(FirmwareCatalog::class)->intake($actor, $metadata ?? CatalogArtifacts::manifest(), $path, true);
        } finally {
            unlink($path);
        }

        return [$actor, $id];
    }

    private function profile(User $actor, array $ids): string
    {
        $configuration = config('profiles.defaults');
        $configuration['firmware_catalog'] = $ids;
        $id = app(Profiles::class)->create($actor, (string) Str::ulid(), $configuration);

        return DB::table('profile_versions')->where('profile_id', $id)->value('id');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(storage_path('firmware-private'));
        parent::tearDown();
    }

    public function test_intake_resolves_only_exact_profile_entry_and_verifies_frozen_revision(): void
    {
        [$actor, $id] = $this->intake();
        $version = $this->profile($actor, [$id]);
        $resolved = app(FirmwareCatalog::class)->resolve($actor, $version, $id, 'S21', 'synthetic-board');
        $this->assertSame('firmware-artifacts/'.$id, $resolved['artifact']['ref']);
        $this->assertEquals(CatalogArtifacts::manifest(), $resolved['revision']['manifest']);
        $this->assertSame($resolved['revision'], app(FirmwareCatalog::class)->verify($resolved['artifact'], $resolved['revision']));
        $this->assertSame(0700, fileperms(storage_path('firmware-private')) & 0777);
        $this->assertSame(0600, fileperms(storage_path('firmware-private/'.$id)) & 0777);
        $this->assertFalse(str_starts_with(storage_path('firmware-private'), storage_path('app')));
        $this->assertSame(1, DB::table('firmware_artifacts')->count());
        $tampered = $resolved['artifact'];
        $tampered['provenance']['reviewed_by']++;
        $this->expectException(WorkflowFailure::class);
        app(FirmwareCatalog::class)->verify($tampered, $resolved['revision']);
    }

    public function test_changed_revision_and_undeclared_artifact_fields_are_rejected(): void
    {
        [$actor, $id] = $this->intake();
        $resolved = app(FirmwareCatalog::class)->resolve($actor, $this->profile($actor, [$id]), $id, 'S21', 'synthetic-board');
        $revision = $resolved['revision'];
        $revision['manifest']['notices'] = 'changed';
        try {
            app(FirmwareCatalog::class)->verify($resolved['artifact'], $revision);
            $this->fail('Changed frozen catalog revision was accepted.');
        } catch (WorkflowFailure $failure) {
            $this->assertSame('changed_plan', $failure->getMessage());
        }
        $this->expectException(WorkflowFailure::class);
        app(FirmwareCatalog::class)->verify($resolved['artifact'] + ['token' => 'secret']);
    }

    public function test_profile_membership_and_target_compatibility_are_required(): void
    {
        [$actor, $id] = $this->intake();
        $version = $this->profile($actor, []);
        try {
            app(FirmwareCatalog::class)->resolve($actor, $version, $id, 'S21', 'synthetic-board');
            $this->fail('Unselected artifact was accepted.');
        } catch (WorkflowFailure $failure) {
            $this->assertSame('invalid_destination', $failure->getMessage());
        }
        $version = $this->profile($actor, [$id]);
        $this->expectException(WorkflowFailure::class);
        app(FirmwareCatalog::class)->resolve($actor, $version, $id, 'S21', 'wrong-board');
    }

    public function test_wrong_and_truncated_intake_bytes_leave_no_files_or_metadata(): void
    {
        foreach (['wrong', substr(CatalogArtifacts::BYTES, 0, -1)] as $bytes) {
            try {
                $this->intake(bytes: $bytes);
                $this->fail('Incorrect intake bytes were accepted.');
            } catch (ValidationException $failure) {
                $this->assertArrayHasKey('artifact', $failure->errors());
            }
            $this->assertSame(0, DB::table('firmware_artifacts')->count());
            $this->assertSame([], glob(storage_path('firmware-private/*')) ?: []);
        }
    }

    public function test_replaced_truncated_and_missing_stored_bytes_fail_each_use(): void
    {
        [$actor, $id] = $this->intake();
        $resolved = app(FirmwareCatalog::class)->resolve($actor, $this->profile($actor, [$id]), $id, 'S21', 'synthetic-board');
        $path = storage_path('firmware-private/'.$id);
        foreach ([str_repeat('x', strlen(CatalogArtifacts::BYTES)), substr(CatalogArtifacts::BYTES, 0, -1), null] as $bytes) {
            if ($bytes === null) {
                unlink($path);
            } else {
                file_put_contents($path, $bytes);
            }
            try {
                app(FirmwareCatalog::class)->verify($resolved['artifact'], $resolved['revision']);
                $this->fail('Replaced, truncated or missing stored artifact was accepted.');
            } catch (WorkflowFailure $failure) {
                $this->assertSame('invalid_destination', $failure->getMessage());
            }
        }
    }

    public function test_duplicate_digest_and_reassigned_release_identity_are_rejected(): void
    {
        $this->intake();
        foreach ([array_replace(CatalogArtifacts::manifest(), ['version' => 'synthetic-2.1']), array_replace(CatalogArtifacts::manifest(), ['sha256' => hash('sha256', 'other bytes'), 'size_bytes' => 11])] as $index => $manifest) {
            try {
                $this->intake($manifest, $index === 0 ? null : 'other bytes');
                $this->fail('Duplicate content or reassigned immutable release was accepted.');
            } catch (ValidationException $failure) {
                $this->assertArrayHasKey('artifact', $failure->errors());
            }
        }
        $this->assertSame(1, DB::table('firmware_artifacts')->count());
        $this->assertCount(1, glob(storage_path('firmware-private/*')));
    }

    public function test_user_supplied_intake_is_private_reviewed_and_cannot_widen_driver_support(): void
    {
        $manifest = array_replace(CatalogArtifacts::manifest(), ['source_class' => 'user-supplied', 'distributor' => 'operator', 'version' => 'operator-1.0', 'verification_policy' => 'operator-sha256-1.0', 'support_status' => 'unsupported']);
        [$actor, $id] = $this->intake($manifest);
        $revision = app(FirmwareCatalog::class)->revision($id);
        $this->assertEquals($manifest, $revision['manifest']);
        $this->assertSame($actor->getKey(), $revision['review']['reviewed_by']);
        $this->expectException(WorkflowFailure::class);
        $this->expectExceptionMessage('unsupported');
        app(FirmwareCatalog::class)->resolve($actor, $this->profile($actor, [$id]), $id, 'S21', 'synthetic-board');
    }

    public function test_revocation_blocks_frozen_plan_and_selection_then_cleanup_retains_history(): void
    {
        [$actor, $id] = $this->intake();
        $version = $this->profile($actor, [$id]);
        $resolved = app(FirmwareCatalog::class)->resolve($actor, $version, $id, 'S21', 'synthetic-board');
        app(FirmwareCatalog::class)->revoke($actor, $id, 'Synthetic test withdrawal');
        try {
            app(FirmwareCatalog::class)->verify($resolved['artifact'], $resolved['revision']);
            $this->fail('Revoked artifact was accepted.');
        } catch (WorkflowFailure $failure) {
            $this->assertSame('invalid_destination', $failure->getMessage());
        }
        try {
            $this->profile($actor, [$id]);
            $this->fail('Revoked catalog selection was accepted.');
        } catch (ValidationException $failure) {
            $this->assertArrayHasKey('firmware_catalog', $failure->errors());
        }
        $this->assertSame([$id], app(Profiles::class)->configuration($version)['firmware_catalog']);
        app(FirmwareCatalog::class)->purge($actor, $id);
        app(FirmwareCatalog::class)->purge($actor, $id);
        $this->assertFileDoesNotExist(storage_path('firmware-private/'.$id));
        $this->assertSame(1, DB::table('firmware_artifacts')->count());
        $this->assertSame(1, DB::table('firmware_artifact_revocations')->count());
        $this->assertSame(1, DB::table('firmware_artifact_purges')->count());
    }

    public function test_authorization_and_explicit_review_are_mandatory(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'catalog-text-');
        file_put_contents($path, CatalogArtifacts::BYTES);
        try {
            foreach ([false, true] as $admin) {
                try {
                    app(FirmwareCatalog::class)->intake($this->actor($admin), CatalogArtifacts::manifest(), $path);
                    $this->fail('Artifact intake needs an administrator and explicit authorization.');
                } catch (AuthorizationException|ValidationException $failure) {
                    $this->assertTrue(true);
                }
            }
        } finally {
            unlink($path);
        }
        $this->assertSame(0, DB::table('firmware_artifacts')->count());
    }

    public function test_private_permissions_and_symlinks_cannot_bypass_byte_verification(): void
    {
        [$actor, $id] = $this->intake();
        $resolved = app(FirmwareCatalog::class)->resolve($actor, $this->profile($actor, [$id]), $id, 'S21', 'synthetic-board');
        $path = storage_path('firmware-private/'.$id);
        chmod($path, 0644);
        try {
            app(FirmwareCatalog::class)->verify($resolved['artifact']);
            $this->fail('Publicly readable private bytes were accepted.');
        } catch (WorkflowFailure $failure) {
            $this->assertSame('invalid_destination', $failure->getMessage());
        }
        unlink($path);
        $source = tempnam(sys_get_temp_dir(), 'catalog-text-');
        file_put_contents($source, CatalogArtifacts::BYTES);
        try {
            symlink($source, $path);
            $this->expectException(WorkflowFailure::class);
            app(FirmwareCatalog::class)->verify($resolved['artifact']);
        } finally {
            unlink($path);
            unlink($source);
        }
    }

    public function test_cleanup_removes_only_old_unregistered_private_intake_files(): void
    {
        [$actor, $id] = $this->intake();
        $old = storage_path('firmware-private/'.Str::ulid());
        $recent = storage_path('firmware-private/'.Str::ulid());
        $unknown = storage_path('firmware-private/operator-note');
        foreach ([$old, $recent, $unknown] as $path) {
            file_put_contents($path, CatalogArtifacts::BYTES);
        }
        foreach ([$old, $unknown, storage_path('firmware-private/'.$id)] as $path) {
            touch($path, time() - 7200);
        }
        $this->assertSame(1, app(FirmwareCatalog::class)->cleanupOrphans($actor));
        $this->assertFileDoesNotExist($old);
        $this->assertFileExists($recent);
        $this->assertFileExists($unknown);
        $this->assertFileExists(storage_path('firmware-private/'.$id));
    }

    public function test_purge_requires_revocation_and_does_not_expose_bytes(): void
    {
        [$actor, $id] = $this->intake();
        $this->expectException(ValidationException::class);
        try {
            app(FirmwareCatalog::class)->purge($actor, $id);
        } finally {
            $this->assertFileExists(storage_path('firmware-private/'.$id));
        }
    }

    public function test_database_rejects_manifest_and_revocation_updates_or_deletion(): void
    {
        [$actor, $id] = $this->intake();
        app(FirmwareCatalog::class)->revoke($actor, $id, 'Synthetic revocation');
        app(FirmwareCatalog::class)->purge($actor, $id);
        foreach (['firmware_artifacts', 'firmware_artifact_revocations', 'firmware_artifact_purges'] as $table) {
            foreach (['update', 'delete'] as $operation) {
                try {
                    $query = DB::table($table);
                    $operation === 'delete' ? $query->delete() : $query->update(['created_at' => now()]);
                    $this->fail('Immutable catalog history changed.');
                } catch (QueryException $failure) {
                    $this->assertSame('45000', $failure->errorInfo[0]);
                }
            }
        }
    }

    public function test_livewire_intake_selection_and_revocation_are_authorized_and_keep_profile_versions(): void
    {
        $actor = $this->actor();
        $version = $this->profile($actor, []);
        $upload = UploadedFile::fake()->createWithContent('harmless.txt', CatalogArtifacts::BYTES);
        $component = Livewire::actingAs($actor)->test(FirmwareCatalogView::class)
            ->set('metadata', json_encode(CatalogArtifacts::manifest()))->set('upload', $upload)
            ->set('authorized', true)->call('intake')->assertHasNoErrors()->assertSee('Artifact admitted');
        $id = DB::table('firmware_artifacts')->value('id');
        $component->set('profileVersion', $version)->set('manifestId', $id)->call('selectForProfile')->assertHasNoErrors()->assertSee('New profile version');
        $this->assertSame([], app(Profiles::class)->configuration($version)['firmware_catalog']);
        $newVersion = $component->get('profileVersion');
        $this->assertSame([$id], app(Profiles::class)->configuration($newVersion)['firmware_catalog']);
        $component->set('reason', 'Synthetic revoked')->call('revoke')->assertHasNoErrors()->assertSee('Revoked');
        Livewire::actingAs($this->actor(false))->test(FirmwareCatalogView::class)->assertForbidden();
    }
}
