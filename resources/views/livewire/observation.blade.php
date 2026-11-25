<div wire:poll.10s>
<h2>Observe a miner</h2>
<p class="state">Development {{ config('development.version') }}. Observation only. Firmware flashing and miner controls are unsupported.</p>
<p>Configure pools and settings, resume mining and stop the miner yourself through its own interface. This application never claims a physical stop. A short diagnostic is not a qualifying PASS. A qualifying PASS requires 30 continuous healthy minutes under the full test profile.</p>
<x-feedback />
<form wire:submit="start">
    <label for="observation-mode">Data source</label>
    <select id="observation-mode" wire:model="mode"><option value="replay">Replay, clearly labeled sample data</option><option value="live">Live, experimental S21 read-only API</option></select>
    <p>Live reads use the miner's TCP port 4028. Stock Bitmain and VNish expose different fields. Missing fields remain unavailable. Compatibility is experimental until verified on your exact firmware.</p>
    <label for="observation-address">Exact miner IPv4 address, required for live access</label>
    <input id="observation-address" wire:model="address" inputmode="decimal" placeholder="192.168.1.21" maxlength="45">
    <label for="observation-minutes">Duration in minutes, 1 to 120</label>
    <input id="observation-minutes" wire:model="minutes" type="number" min="1" max="120" required>
    <label><input wire:model="authorized" type="checkbox"> I authorize read-only access to this exact miner, or I have selected sample replay. I will operate and stop the physical miner myself.</label>
    <button type="submit" wire:loading.attr="disabled">Start observation</button>
</form>
<p>Samples are retained about every 10 seconds while the appliance is running. Live failure records unavailable data and never switches to replay. A restarted appliance records gaps in the timestamps. Observation reports do not issue PASS.</p>
<h3>Saved observations</h3>
<form method="get" action="/observe/diagnostics" x-data="{ selectedRuns: [] }">
<p>Select at least one run to download diagnostics.</p>
<p>Diagnostics include only the selected observation runs and their safe sample responses. Device identifiers and network addresses may remain. Review the local archive before sharing it. Nothing is uploaded.</p>
<button type="submit" x-bind:disabled="selectedRuns.length === 0">Download diagnostics</button>
@forelse($runs as $run)
<article wire:key="observation-{{ $run->id }}">
<h4>{{ strtoupper($run->mode) }} {{ $run->address ?? 'Synthetic S21 sample' }}</h4>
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
@else<p role="status">{{ $latest[$run->id]['mode'] === 'unsupported' ? 'Unsupported model or API response.' : 'Live access unavailable.' }} No replay data was substituted. Check the miner's read-only API access on port 4028.</p>@endif
@else<p>Waiting for the first scheduled sample.</p>@endif
@if($run->state === 'active')<button type="button" wire:click="stop('{{ $run->id }}')">Stop collecting samples</button>@endif
@if($run->report)<p><a href="/observe/{{ $run->id }}/report?format=html">View report</a> · <a href="/observe/{{ $run->id }}/report?format=text">Download text report</a> · <a href="/observe/{{ $run->id }}/report">Download JSON evidence</a></p>@endif
<p>Miner stopped state: unverified. Manual stop required.</p>
</article>
@empty<p>No observations yet. Start a one-minute replay to try the interface without hardware.</p>@endforelse
</form>
<p><a href="/appliance">Appliance and update status</a>. Check installed and available versions, automatic update status and any activity blockers. The application keeps working when the update source is unavailable.</p>
</div>
