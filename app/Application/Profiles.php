<?php

namespace App\Application;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class Profiles
{
    /** @param array<string, mixed> $data */
    public static function validate(array $data): void
    {
        $allowed = array_keys(config('profiles.defaults'));
        if (array_diff(array_keys($data), $allowed)) {
            throw ValidationException::withMessages(['configuration' => 'Unsupported fields or embedded secrets are not allowed.']);
        }
        Validator::make($data, [
            'firmware_catalog' => 'present|array|max:20',
            'firmware_catalog.*' => 'string|regex:/^[a-zA-Z0-9._-]{1,100}$/',
            'pools' => 'present|array|max:3',
            'pools.*' => 'array:url,worker_template,secret_reference',
            'pools.*.url' => ['required', 'string', 'regex:#^stratum\+(tcp|ssl)://[a-zA-Z0-9.-]+:[0-9]{1,5}$#'],
            'pools.*.worker_template' => 'required|string|max:100',
            'pools.*.secret_reference' => 'nullable|string|regex:/^pool:[a-zA-Z0-9._-]{1,100}$/',
            'worker_template' => 'required|string|max:100',
            'settings' => 'present|array',
            'report_template' => 'required|in:standard',
            'test_policy' => 'required|array:duration_seconds',
            'test_policy.duration_seconds' => 'required|integer|min:1800|max:86400',
            'print_default' => 'required|boolean',
            'final_state' => 'required|in:paused,leave-running',
        ])->validate();
        if ($data['settings'] !== []) {
            throw ValidationException::withMessages(['settings' => 'Firmware settings require an implemented compatibility contract.']);
        }
        foreach (array_merge([$data['worker_template']], array_column($data['pools'], 'worker_template')) as $template) {
            $literal = str_replace(['{{miner}}', '{{site}}', '{{slot}}'], 'safe', $template);
            if (! preg_match('/^[a-zA-Z0-9._-]+$/', $literal)) {
                throw ValidationException::withMessages(['worker_template' => 'Use only letters, numbers, dots, underscores, hyphens, and miner/site/slot placeholders.']);
            }
        }
    }

    public function installDefaults(User $actor): void
    {
        Gate::forUser($actor)->authorize('administrative-configuration');
        DB::transaction(function () use ($actor) {
            foreach (config('profiles.names') as $name) {
                if (! DB::table('profiles')->where('name', $name)->exists()) {
                    $this->create($actor, $name, config('profiles.defaults'));
                }
            }
        });
    }

    /** @param array<string, mixed> $data */
    public function create(User $actor, string $name, array $data): string
    {
        Gate::forUser($actor)->authorize('administrative-configuration');
        Validator::make(['name' => $name], ['name' => 'required|string|max:100|unique:profiles,name'])->validate();
        self::validate($data);

        return DB::transaction(function () use ($actor, $name, $data) {
            $id = (string) Str::ulid();
            DB::table('profiles')->insert(['id' => $id, 'name' => $name, 'created_by' => $actor->getKey()]);
            $this->publish($actor, $id, $data);

            return $id;
        });
    }

    /** @param array<string, mixed> $data */
    public function publish(User $actor, string $profile, array $data): string
    {
        Gate::forUser($actor)->authorize('administrative-configuration');
        self::validate($data);

        return DB::transaction(function () use ($actor, $profile, $data) {
            abort_unless(DB::table('profiles')->where('id', $profile)->lockForUpdate()->first() !== null, 404);
            $version = (int) DB::table('profile_versions')->where('profile_id', $profile)->max('version') + 1;
            $id = (string) Str::ulid();
            $document = json_encode($data, JSON_THROW_ON_ERROR);
            DB::table('profile_versions')->insert(['id' => $id, 'profile_id' => $profile, 'version' => $version, 'configuration' => $document, 'content_hash' => hash('sha256', $document), 'created_by' => $actor->getKey()]);

            return $id;
        });
    }

    public function select(User $actor, string $site, string $version): void
    {
        Gate::forUser($actor)->authorize('administrative-configuration');
        abort_unless(DB::table('profile_versions')->where('id', $version)->exists(), 404);
        abort_unless(DB::table('sites')->where('id', $site)->exists(), 404);
        DB::table('sites')->where('id', $site)->update(['profile_version_id' => $version]);
    }
}
