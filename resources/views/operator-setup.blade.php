<x-layouts.app :title="$settings ? 'Bench settings' : 'First-run setup'">
@unless($settings)
    @push('styles')
        <link rel="stylesheet" href="{{ asset('operator-setup.css') }}">
    @endpush
@endunless
<section class="{{ $settings ? 'setup-panel' : 'onboarding' }}" aria-labelledby="setup-title">
    @if($settings)
        <h2 id="setup-title">Bench settings</h2>
        <nav aria-label="Bench settings">
            @foreach($sections as $section)
                <a href="{{ route('operator-settings', ['step' => $section]) }}" @if($step === $section) aria-current="page" @endif>{{ $steps[$section] }}</a>
            @endforeach
            <a href="{{ route('profiles') }}">Profiles</a>
            <a href="{{ route('printers') }}">Printers</a>
            <a href="{{ route('firmware-planning') }}">Firmware planning</a>
            <a href="{{ route('firmware-catalog') }}">Firmware catalog</a>
            @can('report-export')
                <a href="{{ route('observation-diagnostics.settings') }}">Local diagnostics</a>
            @endcan
            <a href="{{ route('appliance') }}">Appliance status</a>
            <a href="{{ route('administration') }}">Administration</a>
        </nav>
        <h3 id="setup-step">{{ $steps[$step] }}</h3>
    @else
        <header class="setup-header">
            <div>
                <h2 id="setup-title">First-run setup</h2>
                <p>Step {{ $stepNumber }} of {{ count($steps) }}</p>
            </div>
            <progress value="{{ $stepNumber }}" max="{{ count($steps) }}" aria-label="Setup progress"></progress>
            <h3 id="setup-step">{{ $steps[$step] }}</h3>
            @if($step === 'access')
                <p>Saved steps survive a browser or appliance restart.</p>
            @endif
        </header>
    @endif
    <form method="post" aria-labelledby="setup-step" action="{{ route(
        $settings ? 'operator-settings.save' : 'operator-setup.save',
        ['step' => $step] + ($editing ? ['edit' => '1'] : []) + ($returnToReview ? ['return' => 'review'] : []),
    ) }}">
        @csrf
        @if($settings)
            <input type="hidden" name="settings_revision" value="{{ $settingsRevision }}">
            <input type="hidden" name="expected_site" value="{{ $expectedSite }}">
        @else
            <input type="hidden" name="revision" value="{{ $draft['revision'] }}">
        @endif
        @unless($settings)<div class="setup-fields">@endunless
        @switch($step)
            @case('access')
                <div class="setup-access-summary">
                    <dl>
                        <dt>Appliance address</dt><dd>{{ $applianceAddress['display'] }}</dd>
                        <dt>Service status</dt><dd>Web and database available</dd>
                        <dt>Miner network</dt><dd>{{ $dhcp !== '' ? "DHCP subnet $dhcp available to review." : ($connectedScope !== '' ? "Connected subnet $connectedScope available to review." : 'No single subnet detected. You can enter a range in Miner network.') }}</dd>
                    </dl>
                    @if($applianceAddress['url'] !== null)
                        <x-appliance-address-qr :url="$applianceAddress['url']" />
                    @endif
                </div>
                @if(auth()->user()->appliance_local)
                    <p>Open access gives anyone who can reach this appliance access to settings and saved results. Use a trusted LAN or require an administrator password.</p>
                    <fieldset x-data="{ mode: @js(old('access', $values['access'] ?? '')) }">
                        <legend>Appliance access</legend>
                        <label><input type="radio" name="access" value="open" x-model="mode" required> Keep access open</label>
                        <label><input type="radio" name="access" value="protected" x-model="mode" required> Require a password</label>
                        <div x-cloak x-show="mode === 'protected'">
                            <x-field name="email" label="Administrator email" type="email" autocomplete="username" :value="old('email')" />
                            <x-field name="password" label="Password, at least 16 characters" type="password" autocomplete="new-password" />
                            <x-field name="password_confirmation" label="Confirm password" type="password" autocomplete="new-password" />
                        </div>
                    </fieldset>
                @else
                    <p>Password protection is active. Signed in as {{ auth()->user()->email }}.</p>
                @endif
                @break
            @case('site')
                <div x-data="{ enhanced: false, error: @js($errors->first('timezone')), ...window.siteTimezone?.(@js(! $settings)) }">
                    @if($sites->isNotEmpty())
                        <label for="site_id">Existing site</label>
                        <select id="site_id" name="site_id" x-on:change="
                            const site = $event.target.selectedOptions[0];
                            if (site.value) $refs.siteName.value = site.dataset.name;
                            if (enhanced) chooseSiteTimezone(site);
                            else $refs.selection.value = site.value ? site.dataset.timezone : 'UTC';
                        ">
                            <option value="">Create a new site</option>
                            @foreach($sites as $site)
                                <option value="{{ $site->id }}" data-name="{{ $site->name }}" data-timezone="{{ $site->timezone }}" @selected(old('site_id', $values['site_id']) === $site->id)>{{ $site->name }}</option>
                            @endforeach
                        </select>
                    @endif
                    <x-field name="site_name" label="Site name" :value="old('site_name', $values['site_name'])" maxlength="255" required x-ref="siteName" />
                    <x-site-timezone :saved="$values['timezone']" />
                </div>
                @break
            @case('network')
                <p>Optional. Save a single IPv4 address, subnet or start-end range. The bench uses one exact address at a time.</p>
                <div x-data>
                    <x-field name="miner_scope" label="Miner address or range" :value="old('miner_scope', $values['miner_scope'])" maxlength="64" x-ref="scope" />
                    @if($dhcp !== '')
                        <button type="button" @class(['setup-secondary' => ! $settings]) x-on:click="$refs.scope.value = @js($dhcp)">Use DHCP subnet {{ $dhcp }}</button>
                    @elseif($connectedScope !== '')
                        <button type="button" @class(['setup-secondary' => ! $settings]) x-on:click="$refs.scope.value = @js($connectedScope)">Use connected subnet {{ $connectedScope }}</button>
                    @endif
                </div>
                <label><input type="checkbox" name="network_reviewed" value="1" @checked(old('network_reviewed'))> I have reviewed this miner network.</label>
                @break
            @case('slots')
                @if($settings)
                    @foreach($slots as $slot)
                        <label for="slot-{{ $slot->id }}">{{ $slot->name }}</label>
                        <input id="slot-{{ $slot->id }}" name="slot_renames[{{ $slot->id }}]" value="{{ old('slot_renames.'.$slot->id, $slot->name) }}" maxlength="255" required>
                        @php($verified = $placements[$slot->id])
                        @if($verified || $slot->bench_placement_run_id)
                            <label for="placement-{{ $slot->id }}">Miner placement for {{ $slot->name }}</label>
                            <select id="placement-{{ $slot->id }}" name="slot_placements[{{ $slot->id }}]">
                                <option value="">{{ $slot->bench_placement_run_id ? 'Leave saved placement' : 'No saved placement' }}</option>
                                @if($verified && $verified->id !== $slot->bench_placement_run_id)
                                    <option value="{{ $verified->id }}">Confirm {{ $verified->mac }}{{ $verified->serial ? ' · '.$verified->serial : '' }} in this slot</option>
                                @endif
                                @if($slot->bench_placement_run_id)
                                    <option value="clear">Clear saved placement</option>
                                @endif
                            </select>
                        @endif
                    @endforeach
                @elseif($slots->isNotEmpty())
                    <ul>@foreach($slots as $slot)<li>{{ $slot->name }}</li>@endforeach</ul>
                @endif
                <label for="slot_names">{{ $slots->isEmpty() ? 'Slot names' : 'Add slot names' }}</label>
                <textarea id="slot_names" name="slot_names" maxlength="2000" rows="4">{{ old('slot_names', $values['slot_names']) }}</textarea>
                <p>Enter one physical slot per line.</p>
                @break
            @case('profile')
                @if($settings && $expectedSite)
                    @php($keepMiningDefault = (string) old('keep_mining_default', $values['keep_mining_default']))
                    <label for="keep_mining_default">After a completed test</label>
                    <select id="keep_mining_default" name="keep_mining_default">
                        <option value="0" @selected($keepMiningDefault === '0')>Stop mining</option>
                        <option value="1" @selected($keepMiningDefault === '1')>Keep mining</option>
                    </select>
                @endif
                @php($selectedProfile = old('profile_version', $values['profile_version']))
                <label for="profile_version">Default test profile</label>
                <select id="profile_version" name="profile_version">
                    <option value="">{{ filled($currentProfileId) ? 'Keep current profile' : 'Choose later' }}</option>
                    @foreach($profiles as $profile)
                        <option value="{{ $profile->id }}" @selected($selectedProfile === $profile->id)>{{ $profile->name }} version {{ $profile->version }}</option>
                    @endforeach
                    @foreach(config('profiles.names') as $preset)
                        @if(! $profiles->contains('name', $preset) || $selectedProfile === 'preset:'.$preset)
                            <option value="preset:{{ $preset }}" @selected($selectedProfile === 'preset:'.$preset)>{{ $preset }} defaults</option>
                        @endif
                    @endforeach
                </select>
                <p>Bench observations record diagnostics. The profile is saved for profile-based testing.</p>
                <x-target-firmware name="target_firmware" :selected="old('target_firmware', $values['target_firmware'])" required />
                @break
            @case('printer')
                @if($settings)
                    <p>Choose a saved IPP printer or enter its URI.</p>
                    @if($printerBridgeAvailable)
                        <p>Manage local CUPS queues on <a href="{{ route('printers') }}">Printers</a>.</p>
                    @endif
                @else
                    <p>Optional. Choose a printer or enter its address manually. Setup sends no print jobs.</p>
                    <input type="hidden" name="discovered_uri" value="{{ old('discovered_uri') }}">
                    <input type="hidden" name="discovery_proof" value="{{ old('discovery_proof') }}">
                    @if($printerBridgeAvailable)
                        <p>Discovered IPv4 printers use the local CUPS bridge. Queues wait for the appliance printing policy before activation.</p>
                    @endif
                    <div data-printer-discovery="{{ route('operator-setup.discover-printers') }}" @if($printerBridgeAvailable) data-printer-bridge @endif hidden>
                        <label for="discovered-printer">Discovered printers</label>
                        <select id="discovered-printer" disabled></select>
                        <p role="status"></p>
                        <button type="button" class="setup-secondary">Rescan</button>
                    </div>
                    <script src="{{ asset('printer-discovery.js') }}" defer></script>
                @endif
                @unless($printerAvailable)
                    <p>This deployment can save a printer for later. Printing requires a reviewed installation with IPP network access enabled.</p>
                @endunless
                @if($printers->isNotEmpty())
                    <label for="printer_id">Saved printer</label>
                    <select id="printer_id" name="printer_id">
                        <option value="">None selected</option>
                        @foreach($printers as $printer)
                            <option value="{{ $printer->id }}" @selected(old('printer_id', $values['printer_id']) === $printer->id)>{{ $printer->name }}</option>
                        @endforeach
                    </select>
                @endif
                @unless($settings)
                    <details id="manual-printer" @if(filled(old('uri', $values['uri'] ?? null)) || $errors->hasAny(['printer_name', 'uri', 'credential_ref'])) open @endif>
                        <summary>Enter a printer manually</summary>
                @endunless
                <x-field name="printer_name" label="New printer name" :value="old('printer_name', $values['printer_name'] ?? null)" maxlength="255" />
                <x-field name="uri" label="Printer URI" :value="old('uri', $values['uri'] ?? null)" maxlength="1024" />
                <label for="credential_ref">Printer credential</label>
                <select id="credential_ref" name="credential_ref">
                    <option value="">None</option>
                    <option value="primary" @selected(old('credential_ref', $values['credential_ref'] ?? null) === 'primary')>Installation-managed credential (IPPS)</option>
                </select>
                @unless($settings)
                    </details>
                @endunless
                <label><input type="checkbox" name="printer_reviewed" value="1" @checked(old('printer_reviewed'))> I have reviewed the printer and authorize operator print requests.</label>
                @break
            @case('updates')
                @if($updatePreferencesAvailable)
                    <x-automatic-updates-switch :enabled="(bool) old('automatic', $values['automatic'])" staged />
                    <p>When enabled, the appliance waits for sustained idle and a verified backup before installing a GitHub development update.</p>
                    <label><input type="checkbox" name="update_reviewed" value="1" @checked(old('update_reviewed'))> I authorize automatic installation of development updates.</label>
                @else
                    <p>The appliance updater is unavailable.</p>
                @endif
                @break
            @case('review')
                <div class="setup-review">
                    @foreach(['access' => 'Access', 'site' => 'Site', 'network' => 'Miner network', 'slots' => 'Slots',
                        'profile' => 'Profile and firmware', 'printer' => 'Printer', 'updates' => 'Updates'] as $section => $label)
                        <section aria-labelledby="review-{{ $section }}">
                            <header>
                                <h4 id="review-{{ $section }}">{{ $label }}</h4>
                                <a href="{{ route('operator-setup', ['step' => $section, 'return' => 'review']) }}" aria-label="Edit {{ $label }}">Edit</a>
                            </header>
                            @switch($section)
                                @case('access')
                                    <p>{{ $draft['access']['access'] === 'open' ? 'Open' : 'Password protected' }}</p>
                                    @break
                                @case('site')
                                    <dl>
                                        <dt>Site name</dt><dd>{{ $draft['site']['site_name'] }}</dd>
                                        <dt>Site timezone</dt><dd>{{ $draft['site']['timezone'] }}</dd>
                                    </dl>
                                    @break
                                @case('network')
                                    <p>{{ $draft['network']['miner_scope'] ?? 'No saved range' }}</p>
                                    @break
                                @case('slots')
                                    @foreach(['Existing slots' => $slots->pluck('name')->all(), 'New slots' => $newSlotNames] as $group => $names)
                                        @if($names !== [])
                                            <ul class="setup-chips" aria-label="{{ $group }}" role="list">
                                                @foreach($names as $name)<li>{{ $name }}</li>@endforeach
                                            </ul>
                                        @endif
                                    @endforeach
                                    @if($slots->isEmpty() && $newSlotNames === [])<p>No slots configured</p>@endif
                                    @break
                                @case('profile')
                                    <dl>
                                        <dt>Default test profile</dt>
                                        <dd>
                                            @if($profile = $profiles->get($draft['profile']['profile_version'] ?? $currentProfileId ?? ''))
                                                {{ $profile->name }} version {{ $profile->version }}
                                            @elseif(str_starts_with($draft['profile']['profile_version'] ?? '', 'preset:'))
                                                {{ substr($draft['profile']['profile_version'], 7) }} defaults
                                            @else
                                                No profile selected
                                            @endif
                                        </dd>
                                        <dt>Firmware target</dt><dd>{{ \App\Domain\FirmwareTarget::options()[$draft['profile']['target_firmware']] }}</dd>
                                    </dl>
                                    @break
                                @case('printer')
                                    <p>{{ $draft['printer']['printer_name'] ?? $printers->get($draft['printer']['printer_id'] ?? '')?->name ?? 'No printer selected' }}</p>
                                    @break
                                @case('updates')
                                    <dl>
                                        <dt>Automatic development updates</dt>
                                        <dd>@if(! array_key_exists('automatic', $draft['updates'])) Unavailable @else {{ $draft['updates']['automatic'] ? 'On' : 'Off' }} @endif</dd>
                                    </dl>
                                    @break
                            @endswitch
                        </section>
                    @endforeach
                </div>
                <aside class="setup-callout" aria-labelledby="setup-authorization">
                    <h4 id="setup-authorization">Miner authorization</h4>
                    <p>Bench can look for miners using read-only probes on the reviewed network. Starting a test requires separate authorization for the exact miner.</p>
                </aside>
                <label><input type="checkbox" name="reviewed" value="1" required> I have reviewed these settings.</label>
                @break
        @endswitch
        @unless($settings)</div>@endunless
        @if($settings)
            <button type="submit">Save settings</button>
        @else
            <div class="setup-actions">
                @if($backStep)
                    <a class="setup-secondary" href="{{ route('operator-setup', ['step' => $backStep] + ($returnToReview ? ['return' => 'review'] : [])) }}">Back</a>
                @endif
                @if($returnToReview)
                    <a class="setup-secondary" href="{{ route('operator-setup') }}">Return to review</a>
                @endif
                <button class="setup-primary" type="submit">{{ $step === 'review' ? 'Launch bench' : 'Continue' }}</button>
            </div>
        @endif
    </form>
    @if($settings && $step === 'network' && $benchConfigAvailable)
        <section aria-labelledby="bench-credentials-title">
            <h4 id="bench-credentials-title">Live bench credentials and admission</h4>
            <p>Applied immediately to live observation-agent requests without recreating containers. Passwords and pool secrets are write-only and never displayed again.</p>
            <dl>
                <dt>VNish unlock password</dt><dd>{{ $benchConfig['password_configured'] ? 'Configured (write-only)' : 'Not configured' }}</dd>
                <dt>Agent bench network</dt><dd>{{ $benchConfig['bench_network'] !== '' ? $benchConfig['bench_network'] : 'Not configured' }}</dd>
                <dt>Agent denied networks</dt><dd>{{ $benchConfig['denied_networks'] !== [] ? implode(', ', $benchConfig['denied_networks']) : 'Not configured' }}</dd>
                <dt>Pool secret references</dt><dd>{{ $benchConfig['pool_secret_refs'] !== [] ? implode(', ', $benchConfig['pool_secret_refs']) : 'None' }}</dd>
            </dl>
            <form method="post" action="{{ route('operator-settings.bench-credentials') }}">
                @csrf
                <x-field name="bench_network" label="Agent bench network CIDR(s) (comma-separated)" :value="old('bench_network', $benchConfig['bench_network'])" maxlength="2048" />
                <x-field name="denied_networks" label="Agent denied networks (comma-separated CIDRs)" :value="old('denied_networks', $benchConfig['denied_networks'] !== [] ? implode(', ', $benchConfig['denied_networks']) : implode(', ', \App\Application\ApplianceBenchConfig::DEFAULT_DENIED_NETWORKS))" maxlength="1024" required />
                <x-field name="vnish_password" label="VNish unlock password (leave blank to keep existing)" type="password" autocomplete="new-password" maxlength="255" />
                <label><input type="checkbox" name="clear_vnish_password" value="1" @checked(old('clear_vnish_password'))> Clear saved VNish password</label>
                <x-field name="pool_secret_ref" label="Pool secret reference (e.g. pool:primary)" :value="old('pool_secret_ref')" maxlength="105" />
                <x-field name="pool_secret_value" label="Pool secret password" type="password" autocomplete="new-password" maxlength="255" />
                @if($benchConfig['pool_secret_refs'] !== [])
                    <label for="remove_pool_secret_ref">Remove pool secret reference</label>
                    <select id="remove_pool_secret_ref" name="remove_pool_secret_ref">
                        <option value="">Keep all configured pool secrets</option>
                        @foreach($benchConfig['pool_secret_refs'] as $ref)
                            <option value="{{ $ref }}" @selected(old('remove_pool_secret_ref') === $ref)>{{ $ref }}</option>
                        @endforeach
                    </select>
                @endif
                <button type="submit">Save bench credentials</button>
            </form>
        </section>
    @endif
    @if(! $settings && $draft['step'] !== 'access')
        <details class="setup-restart">
            <summary class="setup-secondary">Restart setup</summary>
            <p>Discard the saved setup steps. Any enabled password protection stays active.</p>
            <form method="post" action="{{ route('operator-setup.reset') }}">
                @csrf
                <input type="hidden" name="revision" value="{{ $draft['revision'] }}">
                <button class="setup-secondary" type="submit">Discard setup and restart</button>
            </form>
        </details>
    @endif
</section>
</x-layouts.app>
