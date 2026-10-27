<div>
    <x-feedback />
    <h2>Administration</h2>
    <p>Configure sites and physical positions for replay testing. This setup does not enable hardware access.</p>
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
    <p><a href="/bench">View bench</a>. Review and assign miners in <a href="/inventory">Inventory</a>.</p>
</div>
