<?php

namespace App\Application;

use App\Domain\DiscoveryScope;
use App\Domain\FirmwareTarget;
use App\Infrastructure\ApplianceNetwork;
use App\Infrastructure\DhcpNetwork;
use App\Infrastructure\MinerAgent\MinerDiscovery;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use stdClass;

class OperatorSetup
{
    public const STEPS = [
        'access' => 'Access and administrator',
        'site' => 'Site and timezone',
        'network' => 'Miner network',
        'slots' => 'Bench slots',
        'profile' => 'Default profile and firmware',
        'printer' => 'Printer',
        'updates' => 'Update policy',
        'review' => 'Review and launch',
    ];

    public const SETTINGS = ['site', 'network', 'slots', 'profile', 'printer'];

    public function control(): Builder
    {
        return DB::table('appliance_control')->where('id', 1);
    }

    public function pending(): bool
    {
        return config('development.appliance_mode') && $this->control()->value('setup_completed_at') === null;
    }

    public function validateAddress(string $address): void
    {
        $scope = $this->control()->value('miner_scope');
        if ($scope !== null && ! (new DiscoveryScope($scope, 30000))->overlaps(new DiscoveryScope($address, 30000))) {
            throw ValidationException::withMessages(['address' => 'Enter an address within the reviewed miner network.']);
        }
    }

    public function dhcpScope(): string
    {
        return app(DhcpNetwork::class)->scope((string) config('discovery.dhcp_lease_directory'), MinerDiscovery::MINIMUM_PREFIX);
    }

    public function connectedScope(): string
    {
        return ApplianceNetwork::read()?->suggestion(MinerDiscovery::MINIMUM_PREFIX) ?? '';
    }

    /** @return array<string, mixed> */
    public function draft(stdClass $control): array
    {
        return $control->setup_draft === null
            ? ['step' => 'access', 'revision' => 'new']
            : json_decode($control->setup_draft, true, flags: JSON_THROW_ON_ERROR);
    }

    public function site(stdClass $control): ?stdClass
    {
        return DB::table('sites')->where('id', $control->bench_site_id)->first();
    }

    public function settingsMatch(stdClass $control, mixed $revision, mixed $site): bool
    {
        return (is_string($revision) || is_int($revision))
            && (string) $revision === (string) $control->settings_revision
            && $site === $control->bench_site_id;
    }

    /** @param array<string, mixed> $input */
    public function save(User $actor, string $step, array $input, bool $settings, bool $editing = false, bool $discoveredPrinter = false): bool
    {
        return DB::transaction(function () use ($actor, $step, $input, $settings, $editing, $discoveredPrinter): bool {
            DB::table('identity_registry')->where('id', 1)->lockForUpdate()->first();
            $control = $this->control()->lockForUpdate()->first();
            if ($settings) {
                abort_if(config('development.appliance_mode') && $control->setup_completed_at === null, 409);
                $siteId = $control->bench_site_id;
                $form = Validator::make($input, ['settings_revision' => 'required|integer|min:0', 'expected_site' => 'nullable|ulid'])->validate();
                abort_unless($this->settingsMatch($control, $form['settings_revision'], $form['expected_site'] ?? null), 409, 'Bench settings changed. Reload before saving.');
                $values = $this->validate($step, $input);
                abort_if($step === 'slots' && $siteId === null, 422, 'Save the site before adding bench slots.');
                if ($step === 'network') {
                    app(ApplianceBenchConfig::class)->assertNoActiveRuns();
                }
                $this->apply($actor, $step, $values, $siteId, $control);
                $this->control()->increment('settings_revision');

                return false;
            }

            abort_if($control->setup_completed_at !== null, 404);
            $draft = $this->draft($control);
            $steps = array_keys(self::STEPS);
            $index = array_search($step, $steps, true);
            abort_unless(($input['revision'] ?? null) === $draft['revision']
                && ($editing ? $index !== false && $index < array_search($draft['step'], $steps, true) : $step === $draft['step']), 409, 'Setup changed. Reload to continue.');
            if ($step === 'review') {
                Validator::make($input, ['reviewed' => 'accepted'])->validate();
                foreach (self::SETTINGS as $section) {
                    $settingsInput = $draft[$section];
                    $this->validate($section, $settingsInput);
                    $this->apply($actor, $section, $settingsInput, $control->bench_site_id, $control);
                }
                $updates = app(DevelopmentUpdatePreferences::class);
                if (array_key_exists('automatic', $draft['updates'])) {
                    abort_unless($updates->available(), 409, 'Update preferences are unavailable. Reset setup or try again when they are available.');
                    $reviewed = $this->validate('updates', $draft['updates']);
                    $updates->setAutomatic($reviewed['automatic']);
                }
                $this->control()->update(['setup_completed_at' => now(), 'setup_draft' => null]);

                return false;
            }

            $protect = $step === 'access' && $actor->getAttribute('appliance_local');
            unset($input['slot_renames']);
            $values = $this->validate($step, $input, $protect);
            abort_if($editing && $step === 'updates'
                && array_key_exists('automatic', $draft['updates'])
                && ! array_key_exists('automatic', $values), 409, 'Update preferences are unavailable. Reset setup or try again when they are available.');
            $protect = $protect && $values['access'] === 'protected';
            if ($protect) {
                app(Accounts::class)->protectAppliance($actor, $values['email'], $values['password']);
            }
            if ($step === 'printer' && $discoveredPrinter && filled($values['uri'] ?? null)) {
                $bridge = app(AppliancePrinterBridge::class);
                $host = trim((string) parse_url($values['uri'], PHP_URL_HOST), '[]');
                if ($bridge->available() && filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
                    throw ValidationException::withMessages(['uri' => 'The local CUPS bridge requires an IPv4 printer address.']);
                }
                if ($bridge->stagesDiscoveredUri($values['uri'])) {
                    if (filled($values['credential_ref'] ?? null)) {
                        throw ValidationException::withMessages(['credential_ref' => 'Local CUPS bridge queues cannot use an installation-managed printer credential.']);
                    }
                    try {
                        $printer = $bridge->stageDiscovered($actor, $values['printer_name'], $values['uri']);
                    } catch (ValidationException $failure) {
                        if ($failure->validator->errors()->has('bridgeTargetUri')) {
                            throw ValidationException::withMessages(['uri' => $failure->validator->errors()->first('bridgeTargetUri')]);
                        }

                        throw $failure;
                    }
                    $values = ['printer_id' => $printer, 'printer_reviewed' => '1'];
                }
            }
            $draft[$step] = $step === 'access' ? ['access' => $values['access']] : $values;
            if (! $editing) {
                $draft['step'] = $steps[$index + 1];
            }
            $draft['revision'] = (string) Str::ulid();
            $this->control()->update(['setup_draft' => json_encode($draft, JSON_THROW_ON_ERROR)]);

            return $protect;
        });
    }

    public function reset(string $revision): void
    {
        DB::transaction(function () use ($revision): void {
            $control = $this->control()->lockForUpdate()->first();
            abort_if($control->setup_completed_at !== null, 404);
            abort_unless($this->draft($control)['revision'] === $revision, 409, 'Setup changed. Reload to continue.');
            $this->control()->update(['setup_draft' => json_encode(['step' => 'access', 'revision' => (string) Str::ulid()], JSON_THROW_ON_ERROR)]);
        });
    }

    /** @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function validate(string $step, array $input, bool $local = false): array
    {
        $values = Validator::make($input, match ($step) {
            'access' => $local ? [
                'access' => 'required|in:open,protected',
                'email' => 'exclude_unless:access,protected|required|email|max:255',
                'password' => 'exclude_unless:access,protected|required|string|min:16|max:72|confirmed',
            ] : [],
            'site' => ['site_id' => 'nullable|ulid|exists:sites,id', 'site_name' => 'required|string|max:255', 'timezone' => 'required|timezone'],
            'network' => ['miner_scope' => 'nullable|string|max:64', 'network_reviewed' => 'nullable|required_with:miner_scope|in:1'],
            'slots' => [
                'slot_names' => 'nullable|string|max:2000',
                'slot_renames' => 'sometimes|array|max:100',
                'slot_renames.*' => 'required|string|max:255|distinct:ignore_case',
                'slot_placements' => 'sometimes|array|max:100',
                'slot_placements.*' => ['nullable', 'string', 'max:26'],
            ],
            'profile' => ['keep_mining_default' => 'sometimes|boolean', 'profile_version' => 'nullable|string|max:100', 'target_firmware' => ['required', Rule::enum(FirmwareTarget::class)]],
            'printer' => [
                'printer_id' => ['nullable', 'ulid', Rule::exists('printers', 'id')->where('backend', 'direct_ipp')],
                'printer_name' => 'nullable|required_with:uri|string|max:255',
                'uri' => 'nullable|required_with:printer_name|string|max:1024',
                'credential_ref' => 'nullable|in:primary',
                'printer_reviewed' => 'nullable|required_with:printer_id,uri|in:1',
            ],
            'updates' => app(DevelopmentUpdatePreferences::class)->available()
                ? ['automatic' => 'required|boolean', 'update_reviewed' => 'nullable|in:1']
                : [],
            default => throw new InvalidArgumentException('Unknown setup step.'),
        })->validate();

        if ($step === 'access' && ! $local) {
            return ['access' => 'protected'];
        }
        if ($step === 'network' && filled($values['miner_scope'] ?? null)) {
            try {
                new DiscoveryScope($values['miner_scope'], 30000);
            } catch (InvalidArgumentException $error) {
                throw ValidationException::withMessages(['miner_scope' => $error->getMessage()]);
            }
            app(ApplianceBenchConfig::class)->validateMinerScope($values['miner_scope']);
        }
        if ($step === 'slots') {
            Validator::make(['slots' => $this->slotNames($values['slot_names'] ?? '')], ['slots' => 'array|max:32', 'slots.*' => 'string|max:255|distinct:ignore_case'])->validate();
        }
        if ($step === 'printer') {
            if (filled($values['uri'] ?? null)) {
                $this->printerConfiguration($values);
            }
            if (filled($values['uri'] ?? null) && filled($values['printer_id'] ?? null)) {
                throw ValidationException::withMessages(['printer_id' => 'Choose a saved printer or enter a new printer.']);
            }
        }
        if ($step === 'profile' && filled($values['profile_version'] ?? null)) {
            $version = $values['profile_version'];
            if (str_starts_with($version, 'preset:')) {
                Validator::make(['profile_version' => substr($version, 7)], ['profile_version' => Rule::in(config('profiles.names'))])->validate();
            } else {
                Validator::make($values, ['profile_version' => 'ulid|exists:profile_versions,id'])->validate();
                app(FirmwareCatalog::class)->validateSelection(app(Profiles::class)->configuration($version)['firmware_catalog']);
            }
        }
        if (array_key_exists('automatic', $values)) {
            $values['automatic'] = (bool) $values['automatic'];
            if ($values['automatic']) {
                Validator::make($values, ['update_reviewed' => 'accepted'])->validate();
            }
        }

        return $values;
    }

    /** @return list<string> */
    public function slotNames(string $text): array
    {
        return array_values(array_filter(array_map(trim(...), preg_split('/\R/', $text) ?: []), fn ($name) => $name !== ''));
    }

    /** @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    private function printerConfiguration(array $values): array
    {
        return app(Printing::class)->configuration([
            'name' => $values['printer_name'], 'backend' => 'direct_ipp', 'uri' => $values['uri'],
            'credential_ref' => $values['credential_ref'] ?? null, 'replay_scenario' => 'ready',
        ]);
    }

    /** @param array<string, mixed> $values */
    private function apply(User $actor, string $step, array $values, ?string $siteId, stdClass $control): void
    {
        switch ($step) {
            case 'site':
                $selected = $values['site_id'] ?? null;
                if ($selected === null) {
                    $selected = app(Benches::class)->createSite($actor, $values['site_name'], $values['timezone']);
                } else {
                    DB::table('sites')->where('id', $selected)->update(['name' => $values['site_name'], 'timezone' => $values['timezone'], 'updated_at' => now()]);
                }
                $control->bench_site_id = $selected;
                $this->control()->update(['bench_site_id' => $selected]);
                break;
            case 'network':
                $scope = $values['miner_scope'] ?? null;
                $this->control()->update(['miner_scope' => $scope]);
                app(ApplianceBenchConfig::class)->syncFromMinerScope(is_string($scope) ? $scope : null);
                break;
            case 'slots':
                foreach ($values['slot_renames'] ?? [] as $id => $name) {
                    $slots = DB::table('bench_slots')->where('site_id', $siteId);
                    abort_unless(Str::isUlid($id) && (clone $slots)->where('id', $id)->exists(), 422);
                    Validator::make(['slot_name' => $name], [
                        'slot_name' => Rule::unique('bench_slots', 'name')->where('site_id', $siteId)->ignore($id),
                    ])->validate();
                    $slots->where('id', $id)->update(['name' => $name, 'updated_at' => now()]);
                }
                foreach (array_filter($values['slot_placements'] ?? []) as $id => $placement) {
                    $slot = DB::table('bench_slots')->where(['site_id' => $siteId, 'id' => $id]);
                    abort_unless(Str::isUlid($id) && $slot->exists(), 422);
                    if ($placement !== 'clear' && app(BenchTests::class)->latestVerifiedRun($id)?->id !== $placement) {
                        throw ValidationException::withMessages(['slot_placements' => 'The latest verified miner changed. Reload Settings and confirm the physical placement again.']);
                    }
                    $slot->update(['bench_placement_run_id' => $placement === 'clear' ? null : $placement, 'updated_at' => now()]);
                    $logId = $placement === 'clear' ? (string) Str::ulid() : $placement;
                    DB::afterCommit(fn () => BenchLog::record('slot placement updated', $logId, [
                        'operator_id' => $actor->getKey(), 'slot' => $id, 'cleared' => $placement === 'clear',
                    ]));
                }
                foreach ($this->slotNames($values['slot_names'] ?? '') as $name) {
                    if (! DB::table('bench_slots')->where('site_id', $siteId)->where('name', $name)->exists()) {
                        app(Benches::class)->createSlot($actor, $siteId, $name);
                    }
                }
                break;
            case 'profile':
                if (filled($values['profile_version'] ?? null)) {
                    abort_if($siteId === null, 422, 'Save the site before choosing a profile.');
                    $profiles = app(Profiles::class);
                    $version = $values['profile_version'];
                    if (str_starts_with($version, 'preset:')) {
                        $profiles->installDefaults($actor);
                        $version = DB::table('profile_versions')->join('profiles', 'profiles.id', '=', 'profile_versions.profile_id')
                            ->where('profiles.name', substr($version, 7))->orderBy('profile_versions.version')->value('profile_versions.id');
                    }
                    $profiles->select($actor, $siteId, $version);
                }
                if ($siteId !== null && isset($values['keep_mining_default'])) {
                    DB::table('sites')->where('id', $siteId)->update(['keep_mining_default' => $values['keep_mining_default'], 'updated_at' => now()]);
                }
                $this->control()->update(['target_firmware' => $values['target_firmware']]);
                break;
            case 'printer':
                $printer = filled($values['uri'] ?? null)
                    ? app(Printing::class)->configure($actor, $this->printerConfiguration($values))
                    : ($values['printer_id'] ?? null);
                $this->control()->update(['bench_printer_id' => $printer]);
                break;
        }
    }
}
