<?php

namespace App\Application;

use App\Domain\BackupArchive;
use App\Domain\CanonicalJson;
use App\Infrastructure\TestDatabaseGuard;
use App\Models\User;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class Backups
{
    private const array EXCLUDED = ['jobs', 'failed_jobs', 'cache', 'cache_locks', 'sessions'];

    private const int CREATE_SECONDS = 30;

    public function create(User $actor, string $reason, ?string $maintenanceOwner = null, ?int $maintenanceFence = null): string
    {
        Gate::forUser($actor)->authorize('administrative-configuration');
        Validator::make(['reason' => $reason], ['reason' => 'required|string|max:1000'])->validate();
        $id = (string) Str::ulid();
        $owner = $maintenanceOwner ?? $id;
        [$fence, $metadata] = DB::transaction(function () use ($id, $owner, $maintenanceFence, $actor, $reason): array {
            $fence = $maintenanceFence ?? app(Maintenance::class)->acquire($owner, 0);
            if ($fence < 1) {
                throw new RuntimeException('backup_requires_exclusive_idle_state');
            }
            $control = $this->lockedControl($owner, $fence);
            $metadata = ['schema_version' => 'backup-metadata-1.0', 'reason' => $reason, 'actor_id' => $actor->getKey(), 'source_database' => hash('sha256', DB::connection()->getDatabaseName()), 'installed_manifest' => $control->installed_manifest, 'application_version' => $control->installed_version, 'schema_hash' => $this->schemaHash(), 'scope' => 'database_private_artifacts_and_instance_configuration', 'point_in_time_recovery' => false];
            $document = CanonicalJson::encode($metadata);
            DB::table('appliance_backups')->insert(['id' => $id, 'state' => 'creating', 'document' => $document, 'content_hash' => hash('sha256', $document), 'created_by' => $actor->getKey(), 'created_at' => now(), 'updated_at' => now()]);

            return [$fence, $metadata];
        });
        $path = null;
        try {
            $pdo = DB::connection()->getPdo();
            $stringify = $pdo->getAttribute(\PDO::ATTR_STRINGIFY_FETCHES);
            $pdo->setAttribute(\PDO::ATTR_STRINGIFY_FETCHES, true);
            try {
                $snapshot = DB::transaction(function () use ($metadata): array {
                    $tables = [];
                    $estimatedBytes = 0;
                    foreach ($this->tables() as $table) {
                        $definitions = DB::connection()->getSchemaBuilder()->getColumns($table);
                        $columns = array_column($definitions, 'name');
                        $rows = DB::table($table)->count();
                        if ($rows > 100000) {
                            throw new RuntimeException('backup_size_limit');
                        }
                        $grammar = DB::connection()->getQueryGrammar();
                        $lengths = array_map(fn ($column) => 'COALESCE(OCTET_LENGTH('.$grammar->wrap($column).'),0)', $columns);
                        $bytes = DB::table($table)->selectRaw('COALESCE(SUM('.implode('+', $lengths).'),0) AS bytes')->value('bytes');
                        $estimatedBytes += (int) $bytes * 2 + $rows * count($columns) * 128;
                        // ponytail: reject large snapshots before buffering; use streaming backups above this bound.
                        if ($estimatedBytes > 67108864) {
                            throw new RuntimeException('backup_size_limit');
                        }
                        $query = DB::table($table);
                        foreach ($definitions as $definition) {
                            $column = $definition['name'];
                            if (in_array($definition['type_name'], ['float', 'double', 'real', 'decimal', 'numeric'], true)) {
                                $query->selectRaw('CAST('.$grammar->wrap($column).' AS CHAR) AS '.$grammar->wrap($column));
                            } else {
                                $query->addSelect($column);
                            }
                        }
                        $tables[$table] = $query->get()->map(function ($row): array {
                            $result = [];
                            foreach ((array) $row as $column => $value) {
                                $result[$column] = $value === null ? null : base64_encode((string) $value);
                            }

                            return $result;
                        })->all();
                    }

                    $files = [];
                    foreach ($tables['firmware_artifacts'] ?? [] as $artifact) {
                        $id = base64_decode($artifact['id'], true);
                        $hash = base64_decode($artifact['sha256'], true);
                        $path = storage_path('firmware-private/'.$id);
                        if (! preg_match('/^[0-7][0-9A-HJKMNP-TV-Z]{25}$/D', $id) || ! is_file($path) || is_link($path) || filesize($path) > 33554432 || ! hash_equals($hash, hash_file('sha256', $path))) {
                            throw new RuntimeException('backup_artifact_unavailable');
                        }
                        $size = filesize($path);
                        $estimatedBytes += intdiv($size + 2, 3) * 4 + 256;
                        if ($estimatedBytes > 67108864) {
                            throw new RuntimeException('backup_size_limit');
                        }
                        $bytes = file_get_contents($path, length: $size + 1);
                        if ($bytes === false || strlen($bytes) !== $size || hash('sha256', $bytes) !== $hash) {
                            throw new RuntimeException('backup_artifact_changed');
                        }
                        $files[$id] = ['sha256' => $hash, 'payload' => base64_encode($bytes)];
                    }

                    return ['schema_version' => 'database-snapshot-1.0', 'metadata' => $metadata, 'tables' => $tables, 'files' => $files, 'configuration' => ['app_key' => config('app.key'), 'printing_credentials' => config('printing.credentials')]];
                });
            } finally {
                $pdo->setAttribute(\PDO::ATTR_STRINGIFY_FETCHES, $stringify);
            }
            $this->assertSafeSnapshot($snapshot);
            $archive = BackupArchive::seal($snapshot);
            if (CanonicalJson::encode(BackupArchive::open($archive)) !== CanonicalJson::encode($snapshot)) {
                throw new RuntimeException('backup_verification_failed');
            }
            $root = (string) config('appliance.backup_root');
            if (! is_dir($root) && ! mkdir($root, 0700, true)) {
                throw new RuntimeException('backup_storage_unavailable');
            }
            if (is_link($root) || ! is_dir($root)) {
                throw new RuntimeException('backup_storage_unavailable');
            }
            $path = $root.'/'.$id.'.bin';
            $file = fopen($path, 'xb');
            if ($file === false) {
                throw new RuntimeException('backup_storage_unavailable');
            }
            try {
                if (! chmod($path, 0600) || fwrite($file, $archive) !== strlen($archive) || ! fflush($file) || ! fsync($file)) {
                    throw new RuntimeException('backup_storage_incomplete');
                }
            } finally {
                fclose($file);
            }
            if (! hash_equals(hash('sha256', $archive), hash_file('sha256', $path))) {
                throw new RuntimeException('backup_storage_incomplete');
            }
            $archiveHash = hash('sha256', $archive);
            DB::transaction(function () use ($id, $owner, $fence, $archiveHash, $metadata): void {
                $this->lockedControl($owner, $fence);
                $backup = DB::table('appliance_backups')->where('id', $id)->where('state', 'creating')->where('created_at', '>', now()->subSeconds(self::CREATE_SECONDS))->lockForUpdate()->first();
                if ($backup === null) {
                    throw new RuntimeException('backup_creation_expired');
                }
                DB::table('appliance_backups')->where('id', $id)->update(['state' => 'verified', 'archive_hash' => $archiveHash, 'storage_path' => $id.'.bin', 'updated_at' => now()]);
                app(ApplianceEvidence::class)->record($id, 'backup_verified', $metadata + ['archive_hash' => $archiveHash]);
            });

            return $id;
        } catch (Throwable) {
            DB::table('appliance_backups')->where('id', $id)->where('state', 'creating')->update(['state' => 'failed', 'updated_at' => now()]);
            if ($path !== null && is_file($path)) {
                unlink($path);
            }
            app(ApplianceEvidence::class)->record($id, 'backup_failed', ['reason' => 'backup_failed']);
            throw new RuntimeException('backup_failed');
        } finally {
            if ($maintenanceOwner === null) {
                app(Maintenance::class)->release($owner, $fence);
            }
        }
    }

    public function reconcile(): void
    {
        DB::transaction(function (): void {
            $control = DB::table('appliance_control')->where('id', 1)->lockForUpdate()->first();
            $expired = DB::table('appliance_backups')->where('state', 'creating')->where('created_at', '<=', now()->subSeconds(self::CREATE_SECONDS))->orderBy('id')->limit(100)->lockForUpdate()->get();
            foreach ($expired as $backup) {
                DB::table('appliance_backups')->where('id', $backup->id)->update(['state' => 'interrupted', 'updated_at' => now()]);
                app(ApplianceEvidence::class)->record($backup->id, 'backup_interrupted', ['reason' => 'creation_deadline_expired']);
                if ($control->state === 'maintenance' && $control->owner_id === $backup->id) {
                    app(Maintenance::class)->release($backup->id, $control->fence);
                }
            }
        });
    }

    private function lockedControl(string $owner, int $fence): \stdClass
    {
        $control = DB::table('appliance_control')->where('id', 1)->lockForUpdate()->first();
        if ($control->owner_id !== $owner || $control->fence !== $fence || $control->state !== 'maintenance') {
            throw new RuntimeException('backup_requires_exclusive_idle_state');
        }

        return $control;
    }

    /** @return array<string, mixed> */
    public function verify(string $id): array
    {
        $backup = DB::table('appliance_backups')->where('id', $id)->whereIn('state', ['verified', 'needs_verification'])->first();
        if ($backup === null || $backup->storage_path !== $id.'.bin') {
            throw new RuntimeException('backup_unavailable');
        }
        $path = config('appliance.backup_root').'/'.$backup->storage_path;
        if (! is_file($path) || is_link($path) || filesize($path) > 67108864 || ! hash_equals($backup->archive_hash, hash_file('sha256', $path))) {
            throw new RuntimeException('backup_integrity_failed');
        }
        $document = BackupArchive::open(file_get_contents($path));
        if (CanonicalJson::encode($document['metadata']) !== $backup->document || hash('sha256', $backup->document) !== $backup->content_hash || $document['metadata']['schema_hash'] !== $this->schemaHash()) {
            throw new RuntimeException('backup_schema_or_metadata_mismatch');
        }
        $this->assertSafeSnapshot($document);
        if ($backup->state === 'needs_verification') {
            DB::table('appliance_backups')->where('id', $id)->update(['state' => 'verified', 'updated_at' => now()]);
            app(ApplianceEvidence::class)->record($id, 'retained_backup_reverified', ['archive_hash' => $backup->archive_hash]);
        }

        return $document;
    }

    /** Restore only into a fresh, separately guarded disposable test database. */
    public function restoreIsolated(User $actor, string $id, Connection $target, string $testToken, string $restoreDirectory): void
    {
        Gate::forUser($actor)->authorize('administrative-configuration');
        TestDatabaseGuard::assertSafe($target->getConfig(), $testToken);
        if (! app()->environment('testing') || $target->getDatabaseName() === DB::connection()->getDatabaseName()) {
            throw new RuntimeException('restore_requires_fresh_isolated_database');
        }
        $snapshot = $this->verify($id);
        if (file_exists($restoreDirectory) || is_link($restoreDirectory) || realpath(dirname($restoreDirectory)) !== realpath(sys_get_temp_dir())) {
            throw new RuntimeException('restore_requires_new_isolated_directory');
        }
        $expectedMigrations = DB::table('migrations')->orderBy('migration')->pluck('migration')->all();
        if ($target->table('migrations')->orderBy('migration')->pluck('migration')->all() !== $expectedMigrations) {
            throw new RuntimeException('restore_schema_mismatch');
        }
        $tables = $this->tables();
        if (array_keys($snapshot['tables']) !== $tables) {
            throw new RuntimeException('backup_schema_mismatch');
        }
        foreach ($tables as $table) {
            if (! in_array($table, ['migrations', 'identity_registry', 'discovery_registry', 'appliance_control'], true) && $target->table($table)->exists()) {
                throw new RuntimeException('restore_target_not_empty');
            }
        }
        $target->statement('SET FOREIGN_KEY_CHECKS=0');
        try {
            $target->transaction(function () use ($target, $snapshot, $id): void {
                foreach ($snapshot['tables'] as $table => $rows) {
                    if (in_array($table, ['migrations', 'identity_registry', 'discovery_registry', 'appliance_control'], true)) {
                        continue;
                    }
                    foreach ($rows as $row) {
                        $target->table($table)->insert(array_map(fn ($v) => $v === null ? null : base64_decode($v, true), $row));
                    }
                }
                $target->table('appliance_backups')->where('state', 'verified')->update(['state' => 'needs_verification', 'updated_at' => now()]);
                $target->table('appliance_backups')->where('state', 'creating')->update(['state' => 'interrupted', 'updated_at' => now()]);
                $target->table('appliance_updates')->whereNotIn('state', ['complete_replay', 'rolled_back_replay', 'rejected'])->update(['state' => 'recovery_required', 'step_token' => null, 'step_deadline' => null, 'updated_at' => now()]);
                $control = array_map(fn ($v) => $v === null ? null : base64_decode($v, true), $snapshot['tables']['appliance_control'][0]);
                $target->table('appliance_control')->where('id', 1)->update(array_replace($control, ['state' => 'recovery_required', 'owner_id' => null, 'fence' => (int) $control['fence'] + 1, 'idle_since' => null]));
                $event = CanonicalJson::encode(['at' => now()->format('Y-m-d H:i:s.v'), 'detail' => ['backup_id' => $id, 'reason' => 'isolated_restore', 'reactivation_authorized' => false, 'unfinished_operations' => 'interrupted_or_recovery_required']]);
                $target->table('appliance_events')->insert(['id' => (string) Str::ulid(), 'operation_id' => $id, 'kind' => 'restored_control', 'document' => $event, 'content_hash' => hash('sha256', $event), 'recorded_at' => now()]);
                foreach ($target->select('SELECT TABLE_NAME, COLUMN_NAME, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL') as $foreign) {
                    $missing = $target->table($foreign->TABLE_NAME.' as child')->leftJoin($foreign->REFERENCED_TABLE_NAME.' as parent', 'child.'.$foreign->COLUMN_NAME, '=', 'parent.'.$foreign->REFERENCED_COLUMN_NAME)->whereNotNull('child.'.$foreign->COLUMN_NAME)->whereNull('parent.'.$foreign->REFERENCED_COLUMN_NAME)->exists();
                    if ($missing) {
                        throw new RuntimeException('restore_reference_verification_failed');
                    }
                }
            });
        } finally {
            $target->statement('SET FOREIGN_KEY_CHECKS=1');
        }
        if (! mkdir($restoreDirectory, 0700)) {
            throw new RuntimeException('restore_storage_unavailable');
        }
        foreach ($snapshot['files'] as $name => $file) {
            if (! preg_match('/^[0-7][0-9A-HJKMNP-TV-Z]{25}$/D', $name)) {
                throw new RuntimeException('restore_artifact_invalid');
            }
            $bytes = base64_decode($file['payload'], true);
            if ($bytes === false || hash('sha256', $bytes) !== $file['sha256']) {
                throw new RuntimeException('restore_artifact_invalid');
            }
            $path = $restoreDirectory.'/'.$name;
            if (file_put_contents($path, $bytes, LOCK_EX) !== strlen($bytes) || ! chmod($path, 0600) || hash_file('sha256', $path) !== $file['sha256']) {
                throw new RuntimeException('restore_storage_incomplete');
            }
        }
        $configuration = CanonicalJson::encode($snapshot['configuration']);
        $path = $restoreDirectory.'/configuration.json';
        if (file_put_contents($path, $configuration, LOCK_EX) !== strlen($configuration) || ! chmod($path, 0600) || hash_file('sha256', $path) !== hash('sha256', $configuration)) {
            throw new RuntimeException('restore_configuration_incomplete');
        }
        app(ApplianceEvidence::class)->record($id, 'isolated_restore_verified', ['actor_id' => $actor->getKey(), 'target_database' => hash('sha256', $target->getDatabaseName()), 'reactivation_authorized' => false]);
    }

    /** @param array<string, mixed> $snapshot */
    private function assertSafeSnapshot(array $snapshot): void
    {
        $keys = array_keys($snapshot);
        sort($keys, SORT_STRING);
        if ($keys !== ['configuration', 'files', 'metadata', 'schema_version', 'tables'] || ! is_array($snapshot['tables']) || ! is_array($snapshot['files']) || ! is_array($snapshot['configuration']) || array_keys($snapshot['tables']) !== $this->tables()) {
            throw new RuntimeException('backup_snapshot_shape_invalid');
        }
        foreach ($snapshot['tables'] as $table => $rows) {
            if (! is_array($rows) || ! array_is_list($rows)) {
                throw new RuntimeException('backup_rows_invalid');
            }
            $columns = DB::connection()->getSchemaBuilder()->getColumnListing($table);
            sort($columns, SORT_STRING);
            foreach ($rows as $row) {
                $names = array_keys($row);
                sort($names, SORT_STRING);
                if ($names !== $columns) {
                    throw new RuntimeException('backup_columns_invalid');
                }
                foreach ($row as $value) {
                    if ($value !== null && (! is_string($value) || base64_decode($value, true) === false)) {
                        throw new RuntimeException('backup_value_invalid');
                    }
                }
            }
        }
        foreach ($snapshot['files'] as $name => $file) {
            $bytes = base64_decode($file['payload'], true);
            if (! preg_match('/^[0-7][0-9A-HJKMNP-TV-Z]{25}$/D', $name) || $bytes === false || hash('sha256', $bytes) !== $file['sha256']) {
                throw new RuntimeException('backup_artifact_integrity_failed');
            }
        }
        foreach (['observation_runs' => ['state' => ['active', 'safety_attention']], 'workflow_lease_claims' => ['state' => ['active']], 'workflow_actions' => ['state' => ['pending', 'running', 'unknown']], 'print_jobs' => ['state' => ['requested', 'submitting', 'accepted', 'processing', 'unknown', 'timed_out']]] as $table => $rules) {
            foreach ($snapshot['tables'][$table] ?? [] as $row) {
                foreach ($rules as $column => $unsafe) {
                    if (in_array(base64_decode($row[$column], true), $unsafe, true)) {
                        throw new RuntimeException('backup_contains_unsafe_activity');
                    }
                }
            }
        }
        foreach ($snapshot['tables']['workflow_runs'] ?? [] as $row) {
            if (base64_decode($row['state'], true) !== 'complete' || base64_decode($row['safety_state'], true) !== 'verified_stopped') {
                throw new RuntimeException('backup_contains_unsafe_workflow');
            }
        }
    }

    /** @return list<string> */
    private function tables(): array
    {
        $names = array_column(DB::select("SELECT TABLE_NAME AS name FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME"), 'name');

        $names = array_values(array_diff($names, self::EXCLUDED));
        sort($names, SORT_STRING);

        return $names;
    }

    private function schemaHash(): string
    {
        return hash('sha256', CanonicalJson::encode(DB::table('migrations')->orderBy('migration')->pluck('migration')->all()));
    }
}
