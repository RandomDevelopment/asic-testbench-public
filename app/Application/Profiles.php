<?php

namespace App\Application;

use App\Domain\TargetManifest;
use App\Domain\WorkflowFailure;
use App\Models\User;
use Illuminate\Cache\DatabaseLock;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class Profiles
{
    public const SCHEMA_VERSION = 3;

    /** @param array<string, mixed> $data */
    public static function validate(array $data, int $schemaVersion = self::SCHEMA_VERSION): void
    {
        if (! in_array($schemaVersion, [1, 2, 3], true)) {
            throw ValidationException::withMessages(['configuration' => 'Unsupported profile schema version.']);
        }
        Validator::make($data, ['test_policy' => 'required|array'])->validate();
        $legacy = $data;
        if ($schemaVersion >= 2) {
            self::validateTiming($data['test_policy'] ?? []);
            $legacy['test_policy'] = ['duration_seconds' => $data['test_policy']['duration_seconds']];
        }
        if ($schemaVersion === 3) {
            Validator::make($data, ['settings' => 'present|array'])->validate();
            if ($data['settings'] !== []) {
                try {
                    TargetManifest::payload('settings_apply', $data['settings']);
                } catch (WorkflowFailure) {
                    throw ValidationException::withMessages(['settings' => 'Replay settings accept only a boolean ignore_broken_sensors value.']);
                }
            }
            $legacy['settings'] = [];
        }
        self::validateVersionOne($legacy);
    }

    /** @param array<string, mixed> $data */
    private static function schemaVersion(array $data): int
    {
        if (array_keys($data['test_policy']) === ['duration_seconds']) {
            return 1;
        }

        return ($data['settings'] ?? []) === [] ? 2 : self::SCHEMA_VERSION;
    }

    /** @param array<string, mixed> $data */
    private static function validateVersionOne(array $data): void
    {
        $allowed = ['firmware_catalog', 'pools', 'worker_template', 'settings', 'report_template', 'test_policy', 'print_default', 'final_state'];
        if (array_diff(array_keys($data), $allowed)) {
            throw ValidationException::withMessages(['configuration' => 'Unsupported fields or embedded secrets are not allowed.']);
        }
        Validator::make($data, [
            'firmware_catalog' => 'present|array|list|max:20',
            'firmware_catalog.*' => 'string|regex:/^[a-zA-Z0-9._-]{1,100}\z/',
            'pools' => 'present|array|list|max:3',
            'pools.*' => 'array:url,worker_template,secret_reference',
            'pools.*.url' => ['required', 'string', 'regex:#^stratum\+(tcp|ssl)://(?:[a-zA-Z0-9.-]+|\[[a-fA-F0-9:]+\]):[0-9]{1,5}\z#'],
            'pools.*.worker_template' => 'required|string|max:100',
            'pools.*.secret_reference' => 'nullable|string|regex:/^pool:[a-zA-Z0-9._-]{1,100}\z/',
            'worker_template' => 'required|string|max:100',
            'settings' => 'present|array',
            'report_template' => 'required|in:standard',
            'test_policy' => 'required|array:duration_seconds',
            'test_policy.duration_seconds' => 'required|integer:strict|min:1800|max:86400',
            'print_default' => 'required|boolean:strict',
            'final_state' => 'required|in:paused,leave-running',
        ])->validate();
        foreach ($data['pools'] as $pool) {
            $host = parse_url($pool['url'], PHP_URL_HOST);
            if (! is_string($host) || (! filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) && ! filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME))) {
                throw ValidationException::withMessages(['pools' => 'Pool URLs require a valid hostname or IP address.']);
            }
            $port = parse_url($pool['url'], PHP_URL_PORT);
            if (! is_int($port) || $port < 1) {
                throw ValidationException::withMessages(['pools' => 'Pool ports must be between 1 and 65535.']);
            }
        }
        if ($data['settings'] !== []) {
            throw ValidationException::withMessages(['settings' => 'Firmware settings require an implemented compatibility contract.']);
        }
        foreach (array_merge([$data['worker_template']], array_column($data['pools'], 'worker_template')) as $template) {
            $literal = str_replace(['{{miner}}', '{{site}}', '{{slot}}'], 'safe', $template);
            if (! preg_match('/^[a-zA-Z0-9._-]+\z/', $literal)) {
                throw ValidationException::withMessages(['worker_template' => 'Use only letters, numbers, dots, underscores, hyphens, and miner/site/slot placeholders.']);
            }
        }
    }

    /** @param array<string, mixed> $policy */
    private static function validateTiming(array $policy): void
    {
        Validator::make(['policy' => $policy], [
            'policy' => 'required|array:version,duration_seconds,stabilization_seconds,startup_timeout_seconds,sample_seconds,max_gap_seconds,continuity,startup_gates,thresholds,shares_must_increase,terminal_faults',
            'policy.version' => 'required|in:timing-1.0',
            'policy.duration_seconds' => 'required|integer:strict|min:1800|max:86400',
            'policy.stabilization_seconds' => 'required|integer:strict|min:1|max:600',
            'policy.startup_timeout_seconds' => 'required|integer:strict|min:1|max:3600|gt:policy.stabilization_seconds',
            'policy.sample_seconds' => 'required|integer:strict|min:5|max:60',
            'policy.max_gap_seconds' => 'required|integer:strict|min:5|max:120|gte:policy.sample_seconds',
            'policy.continuity' => 'required|in:reset,contaminate',
            'policy.startup_gates' => 'required|array|list|size:4',
            'policy.startup_gates.*' => 'required|distinct|in:mining,not_paused,hashrate,power',
            'policy.thresholds' => 'required|array:min_hashrate_ths,min_average_hashrate_ths,min_final_hashrate_ths,min_power_w,max_temperature_c,min_fan_rpm,expected_boards,expected_chips_per_chain,chip_tolerance,min_required_fans,min_sensors_per_board',
            'policy.thresholds.min_hashrate_ths' => 'required|numeric|min:0.001|max:1000000',
            'policy.thresholds.min_average_hashrate_ths' => 'required|numeric|min:0.001|max:1000000',
            'policy.thresholds.min_final_hashrate_ths' => 'required|numeric|min:0.001|max:1000000',
            'policy.thresholds.min_power_w' => 'required|numeric|min:0.001|max:1000000',
            'policy.thresholds.max_temperature_c' => 'required|numeric|min:1|max:200',
            'policy.thresholds.min_fan_rpm' => 'required|integer:strict|min:1|max:100000',
            'policy.thresholds.expected_boards' => 'required|integer:strict|min:1|max:16',
            'policy.thresholds.expected_chips_per_chain' => 'required|integer:strict|min:1|max:10000',
            'policy.shares_must_increase' => 'required|boolean:strict',
            'policy.thresholds.chip_tolerance' => 'required|integer:strict|min:0|lt:policy.thresholds.expected_chips_per_chain',
            'policy.thresholds.min_sensors_per_board' => 'required|integer:strict|min:1|max:2',
            'policy.thresholds.min_required_fans' => 'required|integer:strict|min:1|max:64',
            'policy.terminal_faults' => 'present|array|list|max:6',
            'policy.terminal_faults.*' => 'required|distinct|in:dead_fan,dead_board,failed_chain,unsafe_temperature,dead_chip,no_start',
        ])->validate();
        $firstQualifyingSample = ((int) ceil($policy['stabilization_seconds'] / $policy['sample_seconds']) + 1) * $policy['sample_seconds'];
        if ($policy['startup_timeout_seconds'] <= $firstQualifyingSample) {
            throw ValidationException::withMessages(['test_policy' => 'Startup timeout must allow an initial cadence delay and exceed the sample boundary that proves stabilization.']);
        }
        if ((int) ceil($policy['startup_timeout_seconds'] / $policy['sample_seconds']) + (int) ceil($policy['duration_seconds'] / $policy['sample_seconds']) + 1 > 512) {
            throw ValidationException::withMessages(['test_policy' => 'Startup deadline, duration and cadence exceed the supported 512-sample evaluation window.']);
        }
    }

    public function installDefaults(User $actor): void
    {
        Gate::forUser($actor)->authorize('administrative-configuration');
        $lock = new DatabaseLock(DB::connection(), 'cache_locks', 'profile-default-installation', 30);
        $lock->block(5, function () use ($actor, $lock) {
            DB::transaction(function () use ($actor, $lock) {
                $claim = DB::table('cache_locks')->where('key', 'profile-default-installation')->lockForUpdate()->first();
                if ($claim === null || $claim->owner !== $lock->owner()) {
                    throw new RuntimeException('Profile defaults installation lost its lock before the transaction.');
                }
                foreach (config('profiles.names') as $name) {
                    if (! DB::table('profiles')->where('name', $name)->exists()) {
                        $this->create($actor, $name, config('profiles.defaults'));
                    }
                }
            });
        });
    }

    /** @param array<string, mixed> $data */
    public function create(User $actor, string $name, array $data): string
    {
        Gate::forUser($actor)->authorize('administrative-configuration');
        Validator::make(['name' => $name], ['name' => 'required|string|max:100|unique:profiles,name'])->validate();
        Validator::make($data, ['test_policy' => 'required|array'])->validate();
        self::validate($data, self::schemaVersion($data));

        try {
            return DB::transaction(function () use ($actor, $name, $data) {
                $id = (string) Str::ulid();
                DB::table('profiles')->insert(['id' => $id, 'name' => $name, 'created_by' => $actor->getKey()]);
                $this->publish($actor, $id, $data);

                return $id;
            });
        } catch (UniqueConstraintViolationException $exception) {
            if (str_contains($exception->errorInfo[2] ?? '', 'profiles_name_unique')) {
                throw ValidationException::withMessages(['name' => 'The name has already been taken.']);
            }
            throw $exception;
        }
    }

    /** @param array<string, mixed> $data */
    public function publish(User $actor, string $profile, array $data): string
    {
        Gate::forUser($actor)->authorize('administrative-configuration');
        Validator::make($data, ['test_policy' => 'required|array'])->validate();
        self::validate($data, self::schemaVersion($data));

        return DB::transaction(function () use ($actor, $profile, $data) {
            abort_unless(DB::table('profiles')->where('id', $profile)->lockForUpdate()->first() !== null, 404);
            app(FirmwareCatalog::class)->validateSelection($data['firmware_catalog']);
            $version = (int) DB::table('profile_versions')->where('profile_id', $profile)->max('version') + 1;
            $id = (string) Str::ulid();
            $document = json_encode($data, JSON_THROW_ON_ERROR);
            DB::table('profile_versions')->insert(['id' => $id, 'profile_id' => $profile, 'version' => $version, 'schema_version' => self::schemaVersion($data), 'configuration' => $document, 'content_hash' => hash('sha256', $document), 'created_by' => $actor->getKey()]);

            return $id;
        });
    }

    /** @return array<string, mixed> */
    public function configuration(string $version): array
    {
        $row = DB::table('profile_versions')->where('id', $version)->first();
        abort_unless($row !== null, 404);
        if (! hash_equals($row->content_hash, hash('sha256', $row->configuration))) {
            throw ValidationException::withMessages(['configuration' => 'Stored profile version failed integrity verification.']);
        }
        $data = json_decode($row->configuration, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($data)) {
            throw ValidationException::withMessages(['configuration' => 'Stored profile configuration must be an object.']);
        }
        self::validate($data, $row->schema_version);

        return $data;
    }

    public function select(User $actor, string $site, string $version): void
    {
        Gate::forUser($actor)->authorize('administrative-configuration');
        $configuration = $this->configuration($version);
        abort_unless(DB::table('sites')->where('id', $site)->exists(), 404);
        DB::transaction(function () use ($actor, $site, $version, $configuration) {
            $bench = DB::table('appliance_control')->where('id', 1);
            $bench->lockForUpdate()->first(['id']);
            $previous = DB::table('sites')->where('id', $site)->lockForUpdate()->first();
            abort_unless($previous !== null, 404);
            app(FirmwareCatalog::class)->validateSelection($configuration['firmware_catalog']);
            DB::table('sites')->where('id', $site)->update(['profile_version_id' => $version, 'updated_at' => now()]);
            DB::table('profile_selection_events')->insert(['id' => (string) Str::ulid(), 'site_id' => $site, 'from_version_id' => $previous->profile_version_id, 'to_version_id' => $version, 'actor_user_id' => $actor->getKey(), 'created_at' => now()]);
            $bench->where('bench_site_id', $site)->increment('settings_revision');
        });
    }
}
