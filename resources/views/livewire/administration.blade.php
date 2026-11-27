<div>
    <x-feedback />
    <h2>Administration</h2>
    <section id="access-protection" aria-labelledby="access-heading">
        <h3 id="access-heading">Access protection</h3>
        @if(config('development.appliance_mode') && auth()->user()->appliance_local)
        <p>Password protection is optional. Open appliance access shares one local operator identity across everyone on the reachable network. It does not enable miner access or controls.</p>
        <p>To require login, choose an email and a unique password. This keeps saved data and account history, ends automatic sessions and requires login on every browser. It stays enabled after restart.</p>
        <form method="post" action="/appliance/access">
            @csrf
            <x-field name="email" label="Login email" type="email" autocomplete="username" required />
            <x-field name="password" label="New password, at least 16 characters" type="password" autocomplete="new-password" minlength="16" maxlength="72" required />
            <x-field name="password_confirmation" label="Confirm password" type="password" autocomplete="new-password" minlength="16" maxlength="72" required />
            <button type="submit">Enable password protection</button>
        </form>
        @else
        <p>Password protection is enabled. Automatic appliance access is disabled. Account recovery requires authorized local console access.</p>
        @endif
    </section>
    @unless(app()->environment('testing'))
        <p><a href="{{ route('operator-settings', ['step' => 'slots']) }}">Manage bench slots in Settings</a>.</p>
    @else
        <p>Configure sites and physical positions for replay testing.</p>
    <h3>Firmware settings</h3>
<form method="post" action="{{ route('target-firmware.settings') }}">
    @csrf
    <x-target-firmware name="target_firmware" :selected="old('target_firmware', $targetFirmware ?? \App\Domain\FirmwareTarget::DEFAULT->value)" required />
    <button type="submit">Save target firmware</button>
</form>
<h3>Add a site</h3>
    <form wire:submit="createSite">
        <label for="site-name">Site name</label><input id="site-name" wire:model="siteName" maxlength="255" required>
        <label for="site-timezone">Site timezone</label><input id="site-timezone" wire:model="timezone" maxlength="255" required aria-describedby="timezone-help">
        <p id="timezone-help">Use an IANA timezone such as America/Chicago or UTC.</p>
        <button type="submit" wire:loading.attr="disabled">Create site</button>
    </form>
    <h3>Add a physical slot</h3>
    <form wire:submit="createSlot">
        <label for="slot-site">Site for the slot</label>
        <select id="slot-site" wire:model="siteId" required>
            <option value="">Select a site</option>
            @foreach($sites as $site)<option value="{{ $site->id }}">{{ $site->name }}. {{ $site->timezone }}</option>@endforeach
        </select>
        <label for="slot-name">Slot name</label><input id="slot-name" wire:model="slotName" maxlength="255" required>
        <button type="submit" wire:loading.attr="disabled">Create slot</button>
    </form>
    <h3>Configured slots</h3>
    @forelse($benchSlots as $slot)<p>{{ $slot->site_name }}. {{ $slot->name }}. {{ $slot->active_miner_id === null ? 'Empty' : 'Assigned' }}.</p>@empty<p>No slots configured.</p>@endforelse
    <p><a href="/bench/replay">View bench</a>. Review and assign miners in <a href="/inventory">Inventory</a>.</p>
    @endunless
</div>
