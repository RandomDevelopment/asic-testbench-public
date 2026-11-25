<div>
    <x-feedback />
    <h2>Bench</h2>
    <section wire:poll.5s aria-label="Physical bench slots">
        @if(count($benchSlots) === 0)
            <p>No slots configured</p>
            <p>Add physical bench slots in Administration.</p>
        @else
            <div class="slots">
                @foreach($benchSlots as $slot)
                    <article wire:key="slot-{{ $slot->id }}">
                        <h3>{{ $slot->site_name }}. {{ $slot->name }}</h3>
                        @if($slot->active_miner_id === null)
                            <p>No miner assigned.</p>
                            <a href="/inventory">Review and assign a miner</a>
                        @else
                            <p>Miner {{ $slot->active_miner_id }}. Model {{ $slot->model ?? 'Unknown' }}.</p>
                            <p>MAC {{ $slot->mac_address ?? 'Unknown' }}. Recorded IP {{ $slot->ip_address ?? 'Unknown' }}.</p>
                            @if($slot->conflicted)<p role="alert">Identity requires review. Assignment does not authorize a miner operation.</p>@else<p>Reviewed identity recorded.</p>@endif
                            <a href="/inventory?candidate={{ $slot->candidate_id }}">Review identity and test intake</a>
                        @endif
                        @php($slotRun = $slotRuns->get($slot->id))
                        @if($slotRun && $slotRun->current_target)
                            <p>Current assigned miner workflow. Stage {{ $slotRun->state }}. Result {{ $slotRun->outcome ?? 'Not determined' }}.</p>
                            <a href="/workflows?run={{ $slotRun->id }}">View workflow progress</a>
                            <p @if($slotRun->safety_state === 'attention_required') role="alert" @endif>Safety {{ $slotRun->safety_state }}.</p>
                            <a href="/workflows?run={{ $slotRun->id }}#workflow-safety">View safety state and evidence</a>
                        @else
                            @if($slot->active_miner_id !== null)<p>Current assigned miner stopped state is unknown.</p>@else<p>No current miner stop evidence for this slot. Stopped state is unknown.</p>@endif
                            @if($slotRun)
                                <p>Historical workflow for miner {{ $slotRun->miner_id }}. Stage {{ $slotRun->state }}. Result {{ $slotRun->outcome ?? 'Not determined' }}. Historical safety {{ $slotRun->safety_state }}.</p>
                                <a href="/workflows?run={{ $slotRun->id }}">View previous occupant or assignment history</a>
                            @endif
                        @endif
                    </article>
                @endforeach
            </div>
        @endif
    </section>
    <h3>Read-only discovery</h3>
    <p>Replay mode uses synthetic miners. No network scan occurs.</p>
    <form wire:submit="startDiscovery">
        <label for="discovery-scope">Discovery address or range</label>
        <input id="discovery-scope" wire:model="scope" required size="33" maxlength="64" placeholder="10.0.0.20-10.0.1.50" aria-describedby="scope-help">
        <p id="scope-help">Defaults to the appliance's DHCP subnet when available. You can change this range. If empty, enter an IPv4 address, a subnet such as 10.0.0.1/27, or a range such as 10.0.0.20-10.0.1.50 or 10.0.0.20-50. Both range endpoints are included. CIDR notation uses the containing subnet.</p>
        <p>The sample miners are at 192.0.2.1 and 192.0.2.2. Large ranges may reach the timeout before every address is checked.</p>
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
    <section wire:poll.5s aria-label="Workflow leases">
        <h3>Workflow leases</h3>
        @if(count($leases) === 0)<p>No workflow leases recorded.</p>@endif
        @foreach($leases as $lease)
            <article>
                <h4>{{ $lease->slot_name }}</h4>
                <p>Workflow {{ $lease->workflow_id }}. Owner {{ $lease->actor_name }}. MAC {{ $lease->mac_address }}.</p>
                <p>{{ $lease->state }}. Age {{ max(0, (int) \Illuminate\Support\Carbon::parse($lease->acquired_at)->diffInSeconds(now())) }} seconds. Expires {{ $lease->expires_at }}.</p>
            </article>
        @endforeach
        @can('administrative-configuration')
            @if(count($leases))
                <form wire:submit="recoverLease">
                    <label for="lease-claim">Expired lease to recover</label>
                    <select id="lease-claim" wire:model="leaseClaim" required>
                        <option value="">Select an expired active lease</option>
                        @foreach($leases as $lease)
                            @if($lease->state === 'active' && \Illuminate\Support\Carbon::parse($lease->expires_at)->lessThanOrEqualTo(now()))<option value="{{ $lease->id }}">{{ $lease->slot_name }} {{ $lease->workflow_id }}</option>@endif
                        @endforeach
                    </select>
                    <label for="lease-reason">Lease recovery reason</label><input id="lease-reason" wire:model="leaseReason" maxlength="1000" required>
                    <button type="submit">Recover expired lease</button>
                </form>
            @endif
        @endcan
    </section>
    @if($run)
        <section @if(in_array($run->state, ['pending', 'running'])) wire:poll.2s="refreshProgress" @endif aria-label="Discovery progress">
            <p role="status">Discovery {{ $run->state }}. {{ $run->processed }} of {{ $total }} addresses checked. {{ $run->previously_found + $run->found }} found.</p>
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
            @if($remaining)
                <p>Unchecked addresses</p>
                <ul>
                    @foreach($remaining as $range)
                        <li>{{ $range['start'] === $range['end'] ? $range['start'] : $range['start'].' to '.$range['end'] }}</li>
                    @endforeach
                </ul>
                <button wire:click="resumeDiscovery" wire:loading.attr="disabled">Resume discovery</button>
                @error('resume') <p role="alert">{{ $message }}</p> @enderror
            @endif
            @foreach($candidates as $candidate)
                @php($observation = json_decode($candidate->observation, true))
                <p>{{ $candidate->address }}: {{ $observation['model'] ?? 'Unknown model' }}. Identity awaits review.</p>
            @endforeach
            @foreach($discoveryErrors as $error)<p>{{ $error->address }}: {{ $error->code }}</p>@endforeach
            @if($run->state === 'completed' && $run->previously_found + $run->found === 0)<p>No candidates found.</p>@endif
        </section>
    @endif
    <p wire:loading role="status">Loading bench...</p>
</div>
