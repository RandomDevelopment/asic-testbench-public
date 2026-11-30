<x-layouts.app :title="$settings ? 'Bench settings' : 'First-run setup'">
<section class="setup-panel" aria-labelledby="setup-title">
    <h2 id="setup-title">{{ $settings ? 'Bench settings' : 'First-run setup' }}</h2>
    @if($settings)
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
    @else
        <p>Step {{ array_search($step, array_keys($steps), true) + 1 }} of {{ count($steps) }}. Saved steps survive a browser or appliance restart.</p>
    @endif
    <h3>{{ $steps[$step] }}</h3>
    <form method="post" action="{{ route($settings ? 'operator-settings.save' : 'operator-setup.save', ['step' => $step]) }}">
        @csrf
        @if($settings)
            <input type="hidden" name="settings_revision" value="{{ $settingsRevision }}">
            <input type="hidden" name="expected_site" value="{{ $expectedSite }}">
        @else
            <input type="hidden" name="revision" value="{{ $draft['revision'] }}">
        @endif
        @switch($step)
            @case('access')
                <dl>
                    <dt>Appliance address</dt><dd>{{ request()->getSchemeAndHttpHost() }}</dd>
                    <dt>Service status</dt><dd>Web and database available</dd>
                    <dt>Miner network</dt><dd>{{ $dhcp === '' ? 'No supported DHCP subnet detected.' : 'DHCP subnet available to review.' }}</dd>
                </dl>
                @if(auth()->user()->appliance_local)
                    <p>Open access gives anyone who can reach this appliance access to settings and saved results. Use a trusted LAN or require an administrator password.</p>
                    <div x-data="{ mode: @js(old('access', '')) }">
                        <label><input type="radio" name="access" value="open" x-model="mode" required> Keep access open</label>
                        <label><input type="radio" name="access" value="protected" x-model="mode" required> Require a password</label>
                        <div x-cloak x-show="mode === 'protected'">
                            <x-field name="email" label="Administrator email" type="email" autocomplete="username" :value="old('email')" />
                            <x-field name="password" label="Password, at least 16 characters" type="password" autocomplete="new-password" />
                            <x-field name="password_confirmation" label="Confirm password" type="password" autocomplete="new-password" />
                        </div>
                    </div>
                @else
                    <p>Password protection is active. Signed in as {{ auth()->user()->email }}.</p>
                @endif
                @break
            @case('site')
                @if($sites->isNotEmpty())
                    <label for="site_id">Existing site</label>
                    <select id="site_id" name="site_id" x-data x-on:change="if ($event.target.value) {
                        document.getElementById('site_name').value = $event.target.selectedOptions[0].dataset.name;
                        document.getElementById('timezone').value = $event.target.selectedOptions[0].dataset.timezone;
                    }">
                        <option value="">Create a new site</option>
                        @foreach($sites as $site)
                            <option value="{{ $site->id }}" data-name="{{ $site->name }}" data-timezone="{{ $site->timezone }}" @selected(old('site_id', $values['site_id']) === $site->id)>{{ $site->name }}</option>
                        @endforeach
                    </select>
                @endif
                <x-field name="site_name" label="Site name" :value="old('site_name', $values['site_name'])" maxlength="255" required />
                <x-field name="timezone" label="Site timezone" :value="old('timezone', $values['timezone'])" maxlength="100" required />
                <p>Use a timezone such as America/Chicago or UTC.</p>
                @break
            @case('network')
                <p>Optional. Save a single IPv4 address, subnet or start-end range. The bench uses one exact address at a time.</p>
                <div x-data>
                    <x-field name="miner_scope" label="Miner address or range" :value="old('miner_scope', $values['miner_scope'])" maxlength="64" x-ref="scope" />
                    @if($dhcp !== '')
                        <button type="button" x-on:click="$refs.scope.value = @js($dhcp)">Use DHCP subnet {{ $dhcp }}</button>
                    @endif
                </div>
                <label><input type="checkbox" name="network_reviewed" value="1" @checked(old('network_reviewed'))> I have reviewed this miner network.</label>
                @break
            @case('slots')
                @if($settings)
                    @foreach($slots as $slot)
                        <label for="slot-{{ $slot->id }}">{{ $slot->name }}</label>
                        <input id="slot-{{ $slot->id }}" name="slot_renames[{{ $slot->id }}]" value="{{ old('slot_renames.'.$slot->id, $slot->name) }}" maxlength="255" required>
                    @endforeach
                @elseif($slots->isNotEmpty())
                    <ul>@foreach($slots as $slot)<li>{{ $slot->name }}</li>@endforeach</ul>
                @endif
                <label for="slot_names">{{ $slots->isEmpty() ? 'Slot names' : 'Add slot names' }}</label>
                <textarea id="slot_names" name="slot_names" maxlength="2000" rows="4">{{ old('slot_names', $values['slot_names']) }}</textarea>
                <p>Enter one physical slot per line.</p>
                @break
            @case('profile')
                <label for="profile_version">Default test profile</label>
                <select id="profile_version" name="profile_version">
                    <option value="">{{ filled($values['profile_version']) ? 'Keep current profile' : 'Choose later' }}</option>
                    @foreach($profiles as $profile)
                        <option value="{{ $profile->id }}" @selected(old('profile_version', $values['profile_version']) === $profile->id)>{{ $profile->name }} version {{ $profile->version }}</option>
                    @endforeach
                    @foreach(array_diff(config('profiles.names'), $profiles->pluck('name')->all()) as $preset)
                        <option value="preset:{{ $preset }}" @selected(old('profile_version') === 'preset:'.$preset)>{{ $preset }} defaults</option>
                    @endforeach
                </select>
                <p>Bench observations record diagnostics. The profile is saved for profile-based testing.</p>
                <x-target-firmware name="target_firmware" :selected="old('target_firmware', $values['target_firmware'])" required />
                @break
            @case('printer')
                <p>Optional. Choose a saved IPP printer or enter a new one. Setup sends no printer requests.</p>
                @if($printerBridgeAvailable)
                    <p>Local CUPS printer bridge is available for IPP-Everywhere LAN printers.@if($settings) Manage it on <a href="{{ route('printers') }}">Printers</a>.@else Configure it on Printers after setup.@endif</p>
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
                <p>For CUPS, use the queue name HP_DeskJet_2700 with the CUPS server IP and its queue path.</p>
                <x-field name="printer_name" label="New printer name" :value="old('printer_name')" maxlength="255" />
                <x-field name="uri" label="Printer URI" :value="old('uri')" maxlength="1024" />
                <label for="credential_ref">Printer credential</label>
                <select id="credential_ref" name="credential_ref">
                    <option value="">None</option>
                    <option value="primary" @selected(old('credential_ref') === 'primary')>Installation-managed credential (IPPS)</option>
                </select>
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
                <dl>
                    <dt>Access</dt><dd>{{ ucfirst($draft['access']['access']) }}</dd>
                    <dt>Site</dt><dd>{{ $draft['site']['site_name'] }} ({{ $draft['site']['timezone'] }})</dd>
                    <dt>Miner network</dt><dd>{{ $draft['network']['miner_scope'] ?? 'No saved range' }}</dd>
                    <dt>New slots</dt><dd>{{ $draft['slots']['slot_names'] ?? 'None' }}</dd>
                    <dt>Default profile</dt><dd>@if($profile = $profiles->get($draft['profile']['profile_version'] ?? '')){{ $profile->name }} version {{ $profile->version }}@elseif(str_starts_with($draft['profile']['profile_version'] ?? '', 'preset:')){{ substr($draft['profile']['profile_version'], 7) }} defaults @else No new selection @endif</dd>
                    <dt>Firmware target</dt><dd>{{ \App\Domain\FirmwareTarget::options()[$draft['profile']['target_firmware']] }}</dd>
                    <dt>Printer</dt><dd>{{ $draft['printer']['printer_name'] ?? $printers->get($draft['printer']['printer_id'] ?? '')?->name ?? 'None' }}</dd>
                    <dt>Automatic development updates</dt><dd>{{ ($draft['updates']['automatic'] ?? false) ? 'On' : 'Off' }}</dd>
                </dl>
                <p>Starting an observation requires separate authorization for the exact miner. Setup leaves discovery, firmware changes and miner controls disabled.</p>
                <label><input type="checkbox" name="reviewed" value="1" required> I have reviewed these settings.</label>
                @break
        @endswitch
        <button type="submit">{{ $settings ? 'Save settings' : ($step === 'review' ? 'Launch bench' : 'Continue') }}</button>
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
    @if(! $settings && $step !== 'access')
        <details>
            <summary>Restart setup</summary>
            <p>Discard the saved setup steps. Any enabled password protection stays active.</p>
            <form method="post" action="{{ route('operator-setup.reset') }}">
                @csrf
                <input type="hidden" name="revision" value="{{ $draft['revision'] }}">
                <button type="submit">Discard setup and restart</button>
            </form>
        </details>
    @endif
</section>
</x-layouts.app>
