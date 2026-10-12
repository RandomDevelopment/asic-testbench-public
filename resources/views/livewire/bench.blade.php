<div>
    <x-feedback />
    <h2>Bench</h2>
    <p>No slots configured</p>
    <p>Add physical bench slots during administrator setup.</p>
    <x-state value="unknown" />
    <h3>Read-only discovery</h3>
    <p>Replay mode uses synthetic miners. No network scan occurs.</p>
    <form wire:submit="startDiscovery">
        <label for="discovery-scope">Discovery address or CIDR range</label>
        <input id="discovery-scope" wire:model="scope" required aria-describedby="scope-help">
        <p id="scope-help">At most 16 addresses. The sample miners are at 192.0.2.1 and 192.0.2.2.</p>
        <label for="discovery-timeout">Timeout in milliseconds</label>
        <input id="discovery-timeout" type="number" min="1" max="30000" wire:model="timeoutMs" required>
        <button type="submit" wire:loading.attr="disabled">Start read-only discovery</button>
    </form>
    @if(count($history))
        <form wire:submit="loadDiscovery">
            <label for="discovery-history">Recent discovery run</label>
            <select id="discovery-history" wire:model="selectedRun">
                <option value="">Select a run</option>
                @foreach($history as $previous)<option value="{{ $previous->id }}">{{ $previous->requested_at }} {{ $previous->scope }} {{ $previous->state }}</option>@endforeach
            </select>
            <button type="submit">View discovery</button>
        </form>
    @endif
    @if($run)
        <section @if(in_array($run->state, ['pending', 'running'])) wire:poll.2s="refreshProgress" @endif aria-label="Discovery progress">
            <p role="status">Discovery {{ $run->state }}. {{ $run->processed }} of {{ count(json_decode($run->addresses, true)) }} addresses checked.</p>
            @if($run->failure_code === 'incompatible_version')
                <p>The saved discovery versions are incompatible. Start a new discovery run.</p>
            @elseif($run->failure_code === 'internal_error')
                <p>Discovery could not finish because of an internal error. Start a new discovery run.</p>
            @endif
            @if($run->finished_at !== null)
                @if($run->started_at !== null)
                    <p>Duration {{ number_format(max(0, \Carbon\Carbon::parse($run->started_at)->diffInMilliseconds(\Carbon\Carbon::parse($run->finished_at))) / 1000, 3, '.', '') }} seconds.</p>
                @else
                    <p>Duration unavailable. Discovery did not start.</p>
                @endif
            @endif
            @if(in_array($run->state, ['pending', 'running']))<button wire:click="cancelDiscovery">Cancel discovery</button>@endif
            @foreach($candidates as $candidate)
                @php($observation = json_decode($candidate->observation, true))
                <p>{{ $candidate->address }}: {{ $observation['model'] ?? 'Unknown model' }}. Identity awaits review.</p>
            @endforeach
            @foreach($errors as $error)<p>{{ $error->address }}: {{ $error->code }}</p>@endforeach
            @if($run->state === 'completed' && count($candidates) === 0)<p>No candidates found.</p>@endif
        </section>
    @endif
    <p wire:loading role="status">Loading bench...</p>
</div>
