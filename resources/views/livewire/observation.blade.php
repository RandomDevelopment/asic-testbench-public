<div wire:poll.10s>
<h2>Observe a miner</h2>
<p class="state">Development {{ config('development.version') }}. Firmware planning and observation use read-only access.</p>
<x-feedback />
@if($needsFirmwareSetup)
    @can('administrative-configuration')
        <h3>First-run setup</h3>
        <form method="post" action="{{ route('target-firmware.setup') }}">
            @csrf
            <x-target-firmware id="setup-target-firmware" name="target_firmware" :selected="old('target_firmware', $savedTarget)" required />
            <button type="submit">Save preference</button>
        </form>
        <h3>Firmware planning</h3>
    @endcan
@endif
<form wire:submit="start">
    <label for="observation-address">Exact miner IPv4 address</label>
    <input id="observation-address" wire:model="address" inputmode="decimal" maxlength="15" required>
    <x-target-firmware id="run-target-firmware" wire:model="targetOverride" :default-label="$firmwareOptions[$savedTarget]" />
    <label><input wire:model="authorized" type="checkbox" required> I authorize read-only access to this miner.</label>
    <button type="submit" wire:loading.attr="disabled">Start</button>
</form>
@if($firmwarePlan !== null)
<article aria-label="Firmware plan" role="status">
    <h3>Firmware plan {{ $firmwarePlan['status'] === 'keep' ? '· Keep installed firmware' : '· '.ucfirst($firmwarePlan['status']) }}</h3>
    <p>{{ $firmwarePlan['model'] ?? 'Model unconfirmed' }} at {{ $firmwarePlan['address'] }}.
        {{ $firmwareOptions[$firmwarePlan['source'] ?? ''] ?? (($firmwarePlan['source'] ?? null) === 'other-vnish' ? 'Other or unbranded VNish' : 'Source unconfirmed') }}
        {{ $firmwarePlan['version'] ?? '' }} → {{ $firmwareOptions[$firmwarePlan['target']] }}.</p>
    @if(($firmwarePlan['path']['status'] ?? null) === 'verified')
        <p>Verified procedure. {{ $firmwarePlan['path']['procedure'] }}</p>
        <p>Required package: {{ $firmwarePlan['path']['package'] }}.</p>
    @endif
    @if(isset($firmwarePlan['package']))
        <p>Catalog release candidate. {{ $firmwarePlan['package']['model'] }}, {{ $firmwarePlan['package']['board'] }}, version {{ $firmwarePlan['package']['version'] }}.
            SHA-256 <code>{{ $firmwarePlan['package']['sha256'] }}</code>.</p>
    @endif
    <p>{{ $firmwarePlan['message'] }}</p>
    <p>Run {{ $firmwarePlan['run'] }} · <time datetime="{{ $firmwarePlan['recorded_at'] }}">{{ $firmwarePlan['recorded_at'] }}</time></p>
</article>
@endif
<h3>Read-only observation</h3>
<p>Observation uses the address and authorization above. Configure the miner, resume mining, and stop it through its own interface. The observation report describes the samples and cannot issue a qualifying PASS.</p>
<label for="observation-minutes">Duration in minutes, 1 to 120</label>
<input id="observation-minutes" wire:model="minutes" type="number" min="1" max="120" required>
<button type="button" wire:click="observe" wire:loading.attr="disabled">Start observation</button>
<p>Samples are retained about every 10 seconds while the appliance is running.</p>
<h3>Saved observations</h3>
<form method="get" action="/observe/diagnostics" x-data="{ selectedRuns: [] }">
<p>Select at least one run to download diagnostics.</p>
<p>Diagnostics include only the selected observation runs and their safe sample responses. Device identifiers and network addresses may remain. Review the local archive before sharing it. Nothing is uploaded.</p>
<button type="submit" x-bind:disabled="selectedRuns.length === 0">Download diagnostics</button>
@forelse($runs as $run)
<article wire:key="observation-{{ $run->id }}">
<h4>{{ strtoupper($run->mode) }} {{ $run->address }}</h4>
<label><input type="checkbox" name="runs[]" value="{{ $run->id }}" x-model="selectedRuns"> Include {{ $run->id }} in diagnostics</label>
<p>State: {{ $run->state }}. Started {{ $run->started_at }} UTC. Requested {{ $run->duration_seconds / 60 }} minutes.</p>
@if($latest[$run->id])
<p>Last sample {{ $latest[$run->id]['at'] }} UTC. Source: {{ strtoupper($latest[$run->id]['mode']) }}.</p>
@if($latest[$run->id]['data'])
@php($reading = $latest[$run->id]['data'])
<p>{{ $reading['model'] ?? 'Model unavailable' }}. Firmware: {{ $reading['firmware_version'] ?? 'unavailable' }}.</p>
<p>MAC: {{ $reading['mac'] ?? 'unavailable' }}. Serial: {{ $reading['serial'] ?? 'unavailable' }}.</p>
<p>Hashrate: {{ $reading['hashrate_ths'] ?? 'unavailable' }} TH/s. Power: {{ $reading['power_w'] ?? 'unavailable' }} W. Accepted: {{ $reading['accepted'] ?? 'unavailable' }}. Rejected: {{ $reading['rejected'] ?? 'unavailable' }}.</p>
<details><summary>Boards, fans and safe sample response</summary><pre>{{ json_encode($reading, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre></details>
@else<p role="status">{{ $latest[$run->id]['mode'] === 'unsupported' ? 'Unsupported model or API response.' : 'Live access unavailable.' }} Check the miner's read-only API access on port 4028.</p>@endif
@else<p>Waiting for the first scheduled sample.</p>@endif
@if($run->state === 'active')<button type="button" wire:click="stop('{{ $run->id }}')">Stop collecting samples</button>@endif
@if($run->report)<p><a href="/observe/{{ $run->id }}/report?format=html">View report</a> · <a href="/observe/{{ $run->id }}/report?format=text">Download text report</a> · <a href="/observe/{{ $run->id }}/report">Download JSON evidence</a></p>@endif
<p>Miner stopped state: unverified. Manual stop required.</p>
</article>
@empty<p>No live observations yet.</p>@endforelse
</form>
<p><a href="/appliance">Appliance and update status</a>. Check installed and available versions, automatic update status and any activity blockers. The application keeps working when the update source is unavailable.</p>
</div>
