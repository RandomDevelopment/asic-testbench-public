<?php

namespace App\Http\Controllers;

use App\Application\ApplianceAddress;
use App\Application\ApplianceBenchConfig;
use App\Application\AppliancePrinterBridge;
use App\Application\BenchTests;
use App\Application\DevelopmentUpdatePreferences;
use App\Application\OperatorSetup;
use App\Domain\FirmwareTarget;
use App\Infrastructure\Printing\DirectIpp;
use App\Infrastructure\Printing\PrinterDiscovery;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OperatorSetupController
{
    public function show(
        Request $request,
        OperatorSetup $setup,
        DevelopmentUpdatePreferences $updates,
        ApplianceBenchConfig $benchConfig,
        AppliancePrinterBridge $printerBridge,
        ApplianceAddress $applianceAddress,
        ?string $step = null,
    ): mixed {
        $settings = $request->routeIs('operator-settings');
        $control = $setup->control()->first();
        if (! $settings) {
            abort_unless($setup->pending(), 404);
        } elseif ($setup->pending()) {
            return to_route('operator-setup');
        }
        $oldInput = $request->old();
        if ($settings && $oldInput !== [] && ! isset($oldInput['_bench_credentials'])
            && ! $setup->settingsMatch($control, $oldInput['settings_revision'] ?? null, $oldInput['expected_site'] ?? null)) {
            $request->session()->forget(['_old_input', 'errors']);
            abort(409, 'Bench settings changed. Reload before editing again.');
        }
        $draft = $setup->draft($control);
        if (! $settings && isset($oldInput['revision']) && $oldInput['revision'] !== $draft['revision']) {
            $request->session()->forget(['_old_input', 'errors']);
            abort(409, 'Setup changed. Reload to continue.');
        }
        $steps = array_keys(OperatorSetup::STEPS);
        if ($settings) {
            $step ??= 'site';
            abort_unless(in_array($step, OperatorSetup::SETTINGS, true), 404);
        } else {
            $step = $request->query('step', $draft['step']);
            $index = array_search($step, $steps, true);
            abort_unless($index !== false && $index <= array_search($draft['step'], $steps, true), 404);
        }
        $sites = DB::table('sites')->orderBy('name')->get()->keyBy('id');
        $site = isset($draft['site'])
            ? $sites->get($draft['site']['site_id'] ?? '')
            : ($sites->get($control->bench_site_id ?? '') ?? ($settings ? null : $sites->first()));
        $slots = $site === null ? collect() : DB::table('bench_slots')->where('site_id', $site->id)->orderBy('name')->get();
        $placements = $settings && $step === 'slots'
            ? $slots->mapWithKeys(fn ($slot) => [$slot->id => app(BenchTests::class)->latestVerifiedRun($slot->id)])
            : collect();
        $defaults = match ($step) {
            'site' => ['site_id' => $site->id ?? '', 'site_name' => $site->name ?? '', 'timezone' => $site->timezone ?? ($settings ? 'UTC' : null)],
            'network' => ['miner_scope' => $control->miner_scope ?? ''],
            'slots' => ['slot_names' => ! $settings && ($draft['site']['site_id'] ?? null) === null ? 'Slot 1' : ''],
            'profile' => ['keep_mining_default' => (int) ($site->keep_mining_default ?? false), 'profile_version' => $site->profile_version_id ?? '', 'target_firmware' => $control->target_firmware ?? FirmwareTarget::DEFAULT->value],
            'printer' => ['printer_id' => $control->bench_printer_id],
            'updates' => ['automatic' => $updates->automatic()],
            default => [],
        };

        return view('operator-setup', [
            'settings' => $settings, 'settingsRevision' => $control->settings_revision, 'expectedSite' => $control->bench_site_id, 'step' => $step, 'steps' => OperatorSetup::STEPS, 'sections' => OperatorSetup::SETTINGS,
            'stepNumber' => isset($index) ? $index + 1 : null, 'backStep' => $steps[($index ?? 0) - 1] ?? null,
            'editing' => ! $settings && $step !== $draft['step'],
            'returnToReview' => ! $settings && $step !== 'review' && $draft['step'] === 'review' && $request->query('return') === 'review',
            'newSlotNames' => $step === 'review' ? $setup->slotNames($draft['slots']['slot_names'] ?? '') : [], 'currentProfileId' => $site->profile_version_id ?? null,
            'draft' => $draft, 'values' => ($draft[$step] ?? []) + $defaults, 'sites' => $sites, 'slots' => $slots, 'placements' => $placements,
            'dhcp' => $setup->dhcpScope(), 'connectedScope' => $setup->connectedScope(),
            'applianceAddress' => $applianceAddress->resolve($request),
            'printerAvailable' => DirectIpp::enabled(), 'updatePreferencesAvailable' => $updates->available(),
            'benchConfigAvailable' => $benchConfig->available(), 'benchConfig' => $benchConfig->status(),
            'printerBridgeAvailable' => $printerBridge->available(),
            'profiles' => DB::table('profile_versions')->join('profiles', 'profiles.id', '=', 'profile_versions.profile_id')->select('profile_versions.id', 'profiles.name', 'profile_versions.version')->orderBy('profiles.name')->orderByDesc('profile_versions.version')->get()->keyBy('id'),
            'printers' => DB::table('printers')->where('backend', 'direct_ipp')->orderBy('name')->get()->keyBy('id'),
        ]);
    }

    public function discoverPrinters(Request $request, OperatorSetup $setup, PrinterDiscovery $discovery): JsonResponse
    {
        abort_unless($setup->pending(), 404);
        $steps = array_keys(OperatorSetup::STEPS);
        abort_if(array_search($setup->draft($setup->control()->sole())['step'], $steps, true) < array_search('printer', $steps, true), 404);

        $result = $discovery->scan();
        foreach ($result['printers'] as &$printer) {
            $printer['proof'] = $this->printerDiscoveryProof($request, $printer['uri']);
        }
        unset($printer);

        return response()->json($result)->header('Cache-Control', 'no-store');
    }

    private function printerDiscoveryProof(Request $request, string $uri): string
    {
        return hash_hmac('sha256', $request->session()->token()."\n".$uri, (string) config('app.key'));
    }

    public function saveBenchCredentials(Request $request, OperatorSetup $setup, ApplianceBenchConfig $benchConfig): RedirectResponse
    {
        abort_if($setup->pending(), 409);
        try {
            $benchConfig->save($request->all());
        } catch (ValidationException $failure) {
            if ($request->expectsJson()) {
                throw $failure;
            }

            return to_route('operator-settings', ['step' => 'network'])
                ->withErrors($failure->errors())
                ->withInput($request->except(['vnish_password', 'pool_secret_value']) + ['_bench_credentials' => '1']);
        }

        return to_route('operator-settings', ['step' => 'network'])->with('status', 'Bench credentials and network admission saved.');
    }

    public function store(Request $request, OperatorSetup $setup, string $step): RedirectResponse
    {
        $settings = $request->routeIs('operator-settings.save');
        abort_unless($settings ? in_array($step, OperatorSetup::SETTINGS, true) : config('development.appliance_mode') && isset(OperatorSetup::STEPS[$step]), 404);
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);
        $editing = ! $settings && $request->query('edit') === '1';
        $input = $request->all();
        $discovered = ! $settings && $step === 'printer' && is_string($input['discovered_uri'] ?? null)
            && $input['discovered_uri'] === ($input['uri'] ?? null);
        $verifiedDiscovery = $discovered && is_string($input['discovery_proof'] ?? null)
            && hash_equals($this->printerDiscoveryProof($request, $input['discovered_uri']), $input['discovery_proof']);
        if ($discovered && ! $verifiedDiscovery && app(AppliancePrinterBridge::class)->available()) {
            throw ValidationException::withMessages(['uri' => 'Rescan and choose the discovered printer again.']);
        }
        $protect = $setup->save($actor, $step, $input, $settings, $editing, $verifiedDiscovery);
        if ($protect) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->guest(route('login'))->with('url.intended', route('operator-setup'))
                ->with('status', 'Password protection enabled. Log in to continue setup.');
        }
        if ($settings) {
            return to_route('operator-settings', ['step' => $step])->with('status', 'Settings saved.');
        }
        if ($editing && $request->query('return') !== 'review') {
            $steps = array_keys(OperatorSetup::STEPS);

            return to_route('operator-setup', ['step' => $steps[array_search($step, $steps, true) + 1]]);
        }

        return to_route($step === 'review' ? 'bench' : 'operator-setup');
    }

    public function reset(Request $request, OperatorSetup $setup): RedirectResponse
    {
        abort_unless($setup->pending(), 404);
        $input = $request->validate(['revision' => 'required|string|max:26']);
        $setup->reset($input['revision']);

        return to_route('operator-setup')->with('status', 'Setup restarted.');
    }

    public function postUpdate(OperatorSetup $setup, DevelopmentUpdatePreferences $updates): mixed
    {
        if ($setup->pending()) {
            return to_route('operator-setup');
        }
        $revision = $updates->postUpdateRevision();
        abort_if($revision === null, 404);

        return view('post-update-setup', ['revision' => $revision, 'automatic' => $updates->automatic()]);
    }

    public function acknowledge(Request $request, DevelopmentUpdatePreferences $updates): RedirectResponse
    {
        $input = $request->validate(['revision' => 'required|regex:/^[a-f0-9]{40}$/D', 'reviewed' => 'accepted']);
        $updates->acknowledge($input['revision']);

        return to_route('bench');
    }
}
