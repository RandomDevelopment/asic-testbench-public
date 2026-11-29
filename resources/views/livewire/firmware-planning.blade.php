<div>
    <h2>Firmware planning</h2>
    <x-feedback />
    @cannot('administrative-configuration')
        @can('report-export')
            <p><a href="{{ route('observation-diagnostics.settings') }}">Local diagnostics</a></p>
        @endcan
    @endcannot
    <p>Review a transition for an exact miner address using read-only access.</p>
    <form wire:submit="plan">
        <label for="firmware-address">Exact miner IPv4 address</label>
        <input id="firmware-address" wire:model="address" inputmode="decimal" maxlength="15" required>
        <x-target-firmware id="run-target-firmware" wire:model="targetOverride" :default-label="$firmwareOptions[$savedTarget]" />
        <p><label><input wire:model="authorized" type="checkbox" required> I authorize read-only access to this miner.</label></p>
        <button type="submit" wire:loading.attr="disabled">Plan firmware</button>
    </form>
    @if($firmwarePlan !== null)
        @include('appliance.firmware-plan')
    @endif
</div>
