<?php

namespace App\Application;

use App\Domain\CanonicalJson;
use App\Domain\FirmwareArtifact;
use App\Domain\FirmwarePlan;
use App\Domain\WorkflowFailure;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class FirmwareCatalog
{
    /** @param array<string, mixed> $manifest */
    public function intake(User $actor, array $manifest, string $localFile, bool $authorized = false): string
    {
        Gate::forUser($actor)->authorize('administrative-configuration');
        if (! $authorized) {
            throw ValidationException::withMessages(['authorized' => 'Review the metadata and explicitly authorize its SHA-256 verification policy.']);
        }
        try {
            FirmwareArtifact::validate($manifest);
            if ($manifest['acquired_at'] > now()->utc()->format('Y-m-d\TH:i:s\Z')) {
                throw new WorkflowFailure('invalid_destination');
            }
        } catch (WorkflowFailure) {
            throw ValidationException::withMessages(['metadata' => 'Use complete non-secret catalog metadata and a supported verification policy.']);
        }
        $id = (string) Str::ulid();
        $path = $this->path($id);
        $source = null;
        $destination = null;
        $created = false;
        try {
            $this->directory();
            if (str_contains($localFile, '://') || is_link($localFile) || ! is_file($localFile)) {
                throw new WorkflowFailure('invalid_destination');
            }
            $source = @fopen($localFile, 'rb');
            if ($source === false) {
                throw new WorkflowFailure('invalid_destination');
            }
            $mask = umask(0077);
            try {
                $destination = @fopen($path, 'x+b');
            } finally {
                umask($mask);
            }
            if ($destination === false) {
                throw new WorkflowFailure('invalid_destination');
            }
            $created = true;
            if (! chmod($path, 0600)) {
                throw new WorkflowFailure('invalid_destination');
            }
            $copied = stream_copy_to_stream($source, $destination, FirmwareArtifact::MAX_BYTES + 1);
            if ($copied !== $manifest['size_bytes'] || ! fflush($destination)) {
                throw new WorkflowFailure('invalid_destination');
            }
            $this->bytes($id, $manifest);
            $document = CanonicalJson::encode(['schema_version' => FirmwareArtifact::VERSION, 'id' => $id, 'manifest' => $manifest, 'review' => ['reviewed_by' => $actor->getKey(), 'approved' => true, 'reviewed_at' => now()->utc()->format('Y-m-d\TH:i:s\Z')]]);
            DB::table('firmware_artifacts')->insert(['id' => $id, 'sha256' => $manifest['sha256'], 'release_identity' => $this->releaseIdentity($manifest), 'document' => $document, 'content_hash' => hash('sha256', $document), 'signature' => $this->signature($document), 'created_by' => $actor->getKey(), 'created_at' => now()]);
        } catch (WorkflowFailure|UniqueConstraintViolationException) {
            if ($created && is_file($path)) {
                unlink($path);
            }
            throw ValidationException::withMessages(['artifact' => 'Artifact bytes, storage, digest or immutable release identity failed verification. Duplicate content is not admitted.']);
        } catch (\Throwable $failure) {
            if ($created && is_file($path)) {
                unlink($path);
            }
            throw $failure;
        } finally {
            if (is_resource($source)) {
                fclose($source);
            }
            if (is_resource($destination)) {
                fclose($destination);
            }
        }

        return $id;
    }

    /** @return array<string, mixed> */
    public function resolve(User $actor, string $profileVersionId, string $manifestId, string $model, string $controlBoard): array
    {
        Gate::forUser($actor)->authorize('workflow-approval');
        $profile = app(Profiles::class)->configuration($profileVersionId);
        if (! in_array($manifestId, $profile['firmware_catalog'], true)) {
            throw new WorkflowFailure('invalid_destination');
        }
        $revision = $this->revision($manifestId);
        $manifest = $revision['manifest'];
        if (! in_array($model, $manifest['models'], true) || ! in_array($controlBoard, $manifest['control_boards'], true)) {
            throw new WorkflowFailure('unsupported');
        }
        $artifact = $this->driverArtifact($revision, $model, $controlBoard);

        return ['artifact' => $artifact, 'revision' => $revision];
    }

    /** @param array<string, mixed> $artifact
     * @param  array<string, mixed>|null  $revision
     * @return array<string, mixed>
     */
    public function verify(array $artifact, ?array $revision = null): array
    {
        $ref = $artifact['ref'] ?? null;
        if (! is_string($ref) || preg_match('#^firmware-artifacts/([0-9A-HJKMNP-TV-Z]{26})$#D', $ref, $match) !== 1) {
            throw new WorkflowFailure('invalid_destination');
        }
        $stored = $this->revision($match[1]);
        $expected = $this->driverArtifact($stored, $artifact['model'] ?? '', $artifact['control_board'] ?? '');
        if (CanonicalJson::encode($expected) !== CanonicalJson::encode($artifact)) {
            throw new WorkflowFailure('invalid_destination');
        }
        if ($revision !== null && CanonicalJson::encode($revision) !== CanonicalJson::encode($stored)) {
            throw new WorkflowFailure('changed_plan');
        }

        return $stored;
    }

    /** @return array{model: string, board: string, version: string, sha256: string}|null */
    public function latestMegaMinerRelease(string $model, string $board): ?array
    {
        return DB::transaction(function () use ($model, $board): ?array {
            $candidates = [];
            $rows = DB::table('firmware_artifacts')->where('document->manifest->kind', 'firmware')
                ->where('document->manifest->source_class', 'user-supplied')
                ->whereRaw("LOWER(JSON_UNQUOTE(JSON_EXTRACT(document, '$.manifest.distributor'))) = ?", ['megaminer'])
                ->where('document->manifest->family', 'vnish')
                ->whereNotExists(fn ($query) => $query->from('firmware_artifact_revocations')->whereColumn('firmware_artifact_revocations.artifact_id', 'firmware_artifacts.id'))
                ->get(['id', 'document']);
            foreach ($rows as $row) {
                try {
                    $manifest = CanonicalJson::decode($row->document)['manifest'] ?? null;
                    if (! is_array($manifest)) {
                        throw new WorkflowFailure('invalid_destination');
                    }
                    FirmwareArtifact::validate($manifest);
                } catch (\JsonException) {
                    throw new WorkflowFailure('invalid_destination');
                }
                if (! in_array($model, array_map(FirmwareTransitionPlanner::model(...), $manifest['models']), true)
                    || ! in_array($board, array_map(FirmwareTransitionPlanner::board(...), $manifest['control_boards']), true)
                    || ! in_array('stock', $manifest['transition_requirements']['source_families'], true)
                    || preg_match('/^[0-9]+\.[0-9]+\.[0-9]+$/D', $manifest['version']) !== 1) {
                    continue;
                }
                $candidates[$manifest['version']][$row->id] = $manifest['sha256'];
            }
            if ($candidates === []) {
                return null;
            }

            uksort($candidates, static fn (string $a, string $b): int => version_compare($b, $a));
            $version = array_key_first($candidates);
            $latest = $candidates[$version];
            if (count(array_unique($latest)) !== 1) {
                throw new WorkflowFailure('invalid_destination');
            }
            $manifest = $this->revision(array_key_first($latest))['manifest'];

            return ['model' => $model, 'board' => $board, 'version' => $version, 'sha256' => $manifest['sha256']];
        });
    }

    /** @return array<string, mixed> */
    public function revision(string $manifestId): array
    {
        $this->path($manifestId);
        $row = DB::table('firmware_artifacts')->where('id', $manifestId)->lockForUpdate()->first();
        if ($row === null || ! hash_equals($row->content_hash, hash('sha256', $row->document)) || ! hash_equals($row->signature, $this->signature($row->document)) || DB::table('firmware_artifact_revocations')->where('artifact_id', $manifestId)->lockForUpdate()->first() !== null) {
            throw new WorkflowFailure('invalid_destination');
        }
        try {
            $revision = CanonicalJson::decode($row->document);
            if (! is_array($revision) || array_diff(array_keys($revision), ['schema_version', 'id', 'manifest', 'review']) || ($revision['schema_version'] ?? null) !== FirmwareArtifact::VERSION || ($revision['id'] ?? null) !== $manifestId || ! is_array($revision['manifest'] ?? null) || ! is_array($revision['review'] ?? null)) {
                throw new WorkflowFailure('invalid_destination');
            }
            FirmwareArtifact::validate($revision['manifest']);
            $review = $revision['review'];
            if (array_diff(array_keys($review), ['reviewed_by', 'approved', 'reviewed_at']) || ($review['reviewed_by'] ?? null) !== $row->created_by || ($review['approved'] ?? null) !== true || ! is_string($review['reviewed_at'] ?? null) || $revision['manifest']['sha256'] !== $row->sha256 || $this->releaseIdentity($revision['manifest']) !== $row->release_identity) {
                throw new WorkflowFailure('invalid_destination');
            }
        } catch (\JsonException) {
            throw new WorkflowFailure('invalid_destination');
        }
        $this->bytes($manifestId, $revision['manifest']);

        return $revision + ['manifest_hash' => $row->content_hash];
    }

    /** @param list<string> $ids */
    public function validateSelection(array $ids): void
    {
        if (count($ids) !== count(array_unique($ids))) {
            throw ValidationException::withMessages(['firmware_catalog' => 'Select each catalog manifest only once.']);
        }
        sort($ids, SORT_STRING);
        foreach ($ids as $id) {
            try {
                $this->revision($id);
            } catch (WorkflowFailure) {
                throw ValidationException::withMessages(['firmware_catalog' => 'Select only admitted, reviewed, unrevoked catalog manifest IDs with verified private bytes.']);
            }
        }
    }

    public function revoke(User $actor, string $manifestId, string $reason): void
    {
        Gate::forUser($actor)->authorize('administrative-configuration');
        if (trim($reason) === '' || strlen($reason) > 500 || preg_match('/(?:password|token|secret|authorization)\s*[:=]/i', $reason)) {
            throw ValidationException::withMessages(['reason' => 'Enter a non-secret withdrawal reason of at most 500 characters.']);
        }
        DB::transaction(function () use ($actor, $manifestId, $reason) {
            abort_unless(DB::table('firmware_artifacts')->where('id', $manifestId)->lockForUpdate()->exists(), 404);
            if (! DB::table('firmware_artifact_revocations')->where('artifact_id', $manifestId)->exists()) {
                DB::table('firmware_artifact_revocations')->insert(['id' => (string) Str::ulid(), 'artifact_id' => $manifestId, 'reason' => $reason, 'created_by' => $actor->getKey(), 'created_at' => now()]);
            }
        });
    }

    public function purge(User $actor, string $manifestId): void
    {
        Gate::forUser($actor)->authorize('administrative-configuration');
        DB::transaction(function () use ($actor, $manifestId) {
            abort_unless(DB::table('firmware_artifacts')->where('id', $manifestId)->lockForUpdate()->exists(), 404);
            if (! DB::table('firmware_artifact_revocations')->where('artifact_id', $manifestId)->exists()) {
                throw ValidationException::withMessages(['artifact' => 'Revoke an artifact before removing its private bytes.']);
            }
            $path = $this->path($manifestId);
            $this->directory();
            if ((file_exists($path) || is_link($path)) && ! unlink($path)) {
                throw ValidationException::withMessages(['artifact' => 'Private artifact cleanup failed. Retry cleanup.']);
            }
            if (! DB::table('firmware_artifact_purges')->where('artifact_id', $manifestId)->exists()) {
                DB::table('firmware_artifact_purges')->insert(['id' => (string) Str::ulid(), 'artifact_id' => $manifestId, 'created_by' => $actor->getKey(), 'created_at' => now()]);
            }
        });
    }

    public function cleanupOrphans(User $actor): int
    {
        Gate::forUser($actor)->authorize('administrative-configuration');
        $this->directory();
        $removed = 0;
        $names = scandir(storage_path('firmware-private'));
        if ($names === false) {
            throw ValidationException::withMessages(['artifact' => 'Private artifact cleanup could not read its directory.']);
        }
        foreach ($names as $name) {
            if (preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/D', $name) !== 1) {
                continue;
            }
            $path = $this->path($name);
            if (! is_file($path) || is_link($path) || filemtime($path) >= now()->getTimestamp() - 3600 || DB::table('firmware_artifacts')->where('id', $name)->exists()) {
                continue;
            }
            if (! unlink($path)) {
                throw ValidationException::withMessages(['artifact' => 'Private orphan cleanup failed. Retry cleanup.']);
            }
            $removed++;
        }

        return $removed;
    }

    /** @param array<string, mixed> $revision
     * @return array<string, mixed>
     */
    private function driverArtifact(array $revision, mixed $model, mixed $board): array
    {
        $manifest = $revision['manifest'];
        $requirements = ['source_families' => ['stock', 'braiins', 'vnish'], 'requires_stock' => true, 'credentials' => [], 'physical_preparation' => []];
        if ($manifest['kind'] !== 'firmware' || $manifest['source_class'] !== 'synthetic' || $manifest['support_status'] !== 'synthetic-only' || ! in_array($model, $manifest['models'], true) || ! in_array($board, $manifest['control_boards'], true) || CanonicalJson::encode($manifest['transition_requirements']) !== CanonicalJson::encode($requirements)) {
            throw new WorkflowFailure('unsupported');
        }
        $artifact = ['schema_version' => FirmwarePlan::VERSION, 'ref' => 'firmware-artifacts/'.$revision['id'], 'sha256' => $manifest['sha256'], 'family' => $manifest['family'], 'distributor' => $manifest['distributor'], 'version' => $manifest['version'], 'source_class' => $manifest['source_class'], 'model' => $model, 'control_board' => $board, 'provenance' => ['origin_ref' => $manifest['origin_ref'], 'notices_ref' => $manifest['notices_ref'], 'reviewed_by' => $revision['review']['reviewed_by'], 'policy' => $manifest['verification_policy'], 'approved' => true]];
        FirmwarePlan::artifact($artifact);
        if (! (($artifact['family'] === 'vnish' && $artifact['version'] === 'synthetic-2.0') || ($artifact['family'] === 'stock' && $artifact['version'] === 'synthetic-stock-1.0'))) {
            throw new WorkflowFailure('unsupported');
        }

        return $artifact;
    }

    /** @param array<string, mixed> $manifest */
    private function bytes(string $id, array $manifest): void
    {
        $this->directory();
        $path = $this->path($id);
        clearstatcache(true, $path);
        if (is_link($path) || ! is_file($path) || (fileperms($path) & 0777) !== 0600 || filesize($path) !== $manifest['size_bytes']) {
            throw new WorkflowFailure('invalid_destination');
        }
        $digest = hash_file('sha256', $path);
        if ($digest === false || ! hash_equals($manifest['sha256'], $digest)) {
            throw new WorkflowFailure('invalid_destination');
        }
    }

    private function directory(): void
    {
        $directory = storage_path('firmware-private');
        if (is_link($directory) || (! is_dir($directory) && ! @mkdir($directory, 0700)) || (fileperms($directory) & 0777) !== 0700) {
            throw new WorkflowFailure('invalid_destination');
        }
    }

    private function path(string $id): string
    {
        if (preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/D', $id) !== 1) {
            throw new WorkflowFailure('invalid_destination');
        }

        return storage_path('firmware-private/'.$id);
    }

    /** @param array<string, mixed> $manifest */
    private function releaseIdentity(array $manifest): string
    {
        $models = $manifest['models'];
        $boards = $manifest['control_boards'];
        sort($models, SORT_STRING);
        sort($boards, SORT_STRING);

        return hash('sha256', CanonicalJson::encode([$manifest['kind'], $manifest['family'], $manifest['distributor'], $manifest['version'], $models, $boards]));
    }

    private function signature(string $document): string
    {
        $key = config('app.key');
        if (! is_string($key) || strlen($key) < 32) {
            throw new WorkflowFailure('invalid_destination');
        }

        return hash_hmac('sha256', $document, $key);
    }
}
