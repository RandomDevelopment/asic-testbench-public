<div>
    <x-feedback />
    <h2>Workflows</h2>
    <p>Workflow stages and safety verification are recorded separately from the test result.</p>
    @if(count($runs) === 0)<p>No workflows recorded.</p>@endif
    <form wire:submit="loadRun">
        <label for="workflow-run">Workflow to inspect</label>
        <select id="workflow-run" wire:model="selectedRun" required>
            <option value="">Select a workflow</option>
            @foreach($runs as $previous)<option value="{{ $previous->id }}">{{ $previous->created_at }} {{ $previous->state }} {{ $previous->outcome ?? 'No result' }}</option>@endforeach
        </select>
        <button type="submit">View workflow</button>
    </form>
    @if($run)
        <section wire:poll.5s aria-label="Workflow progress">
            <h3>Current workflow</h3>
            @php($target = json_decode($run->target_snapshot, true))
            <p>Site {{ $targetSlot?->site_name ?? 'Unknown' }}. Bench slot {{ $targetSlot?->name ?? $run->slot_id }}.</p>
            <p>Miner {{ $run->miner_id }}. MAC {{ $target['identity']['mac_address'] }}. Serial {{ $target['identity']['serial_number'] ?? 'Unknown' }}. Model {{ $target['identity']['model'] ?? 'Unknown' }}. Recorded IP {{ $target['ip_address'] }}.</p>
            @if($run->safety_state === 'attention_required')<p role="alert">This miner's stopped state is unresolved. Check the identified miner and bench slot.</p>@endif
            <p role="status">Stage {{ $run->state }}. Result {{ $run->outcome ?? 'Not determined' }}. Safety {{ $run->safety_state }}.</p>
            <p>Profile version {{ $run->profile_version_id }}. Started {{ $run->created_at }}.</p>
            @if($run->outcome === null)<button wire:click="abortRun" wire:loading.attr="disabled">Abort workflow</button>@endif
            <h3>Workflow timeline</h3>
            <ol>
                @foreach($events as $event)
                    <li>{{ $event->recorded_at }}. {{ $event->from_state }} to {{ $event->to_state }}. {{ $event->accepted ? 'Recorded' : 'Rejected' }}. {{ $event->reason }}. {{ $event->actor_id === null ? 'Application job' : 'Operator '.$event->actor_id }}.
                        @foreach(json_decode($event->evidence, true) as $artifact)<p>Evidence {{ $artifact['ref'] }}. SHA-256 {{ $artifact['sha256'] }}.</p>@endforeach
                    </li>
                @endforeach
            </ol>
        </section>
    @endif
</div>
