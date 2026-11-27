<div wire:poll.10s>
    <h2>Bench</h2>
    <x-feedback />
    @if($site)
        <p>{{ $site->name }} · {{ $site->timezone }}</p>
        @if($benchSlots->isNotEmpty())<p>Bench slots: {{ $benchSlots->join(', ') }}.</p>@endif
    @endif

    <h3>Start an observation</h3>
    <p>Enter one miner address per observation. Results describe recorded telemetry and faults. Configure, resume and stop the miner through its own interface.</p>
    @if($scope)<p>Reviewed miner network: {{ $scope }}.</p>@endif
    @unless($liveEnabled)<p role="status">Live miner access is disabled in this deployment.</p>@endunless
    <form wire:submit="start">
        <div class="bench-actions">
            <div>
                <label for="observation-address">Exact miner IPv4 address</label>
                <input id="observation-address" wire:model="address" inputmode="decimal" maxlength="15" required>
            </div>
            <div>
                <label for="observation-minutes">Duration in minutes</label>
                <input id="observation-minutes" wire:model="minutes" type="number" min="1" max="120" required>
            </div>
        </div>
        <p><label><input wire:model="authorized" type="checkbox" required> I authorize read-only access to this miner.</label></p>
        <button type="submit" wire:loading.attr="disabled" wire:target="start" @disabled(! $liveEnabled)>Start</button>
        <span wire:loading wire:target="start" role="status">Starting observation…</span>
    </form>

    <h3>Observations and reports</h3>
    @if($printer && $printerAvailable)
        <p>Printer: {{ $printer }}.</p>
    @else
        <p>Printing is unavailable. @can('administrative-configuration')<a href="{{ route('operator-settings', ['step' => 'printer']) }}">Printer settings</a>.@endcan</p>
    @endif
    <form method="get" action="/observe/diagnostics" id="observation-diagnostics"></form>
    @forelse($runs as $run)
        <article wire:key="observation-{{ $run->id }}" class="bench-run">
            <h4>{{ $latest[$run->id]['data']['model'] ?? 'Miner address' }} · {{ $run->address }}</h4>
            <p>Run <code>{{ $run->id }}</code>. Started {{ $run->started_at }} UTC.</p>
            @if($run->state === 'active')
                <p role="status">Observing. {{ $run->elapsed_seconds }} of {{ $run->duration_seconds }} seconds elapsed.</p>
                <progress aria-label="Observation progress" value="{{ min($run->elapsed_seconds, $run->duration_seconds) }}" max="{{ $run->duration_seconds }}"></progress>
                <button type="button" wire:click="stop('{{ $run->id }}')" wire:loading.attr="disabled">Stop observation</button>
            @else
                <p>{{ $run->state === 'stopped' ? 'Observation stopped' : 'Observation complete' }}. {{ $run->report_status ?? 'See the report for details.' }}</p>
            @endif
            @if($reading = $latest[$run->id]['data'] ?? null)
                <p>Last reading {{ $latest[$run->id]['at'] }} UTC. Hashrate {{ $reading['hashrate_ths'] ?? 'unavailable' }} TH/s. Power {{ $reading['power_w'] ?? 'unavailable' }} W.</p>
                <details><summary>Miner telemetry</summary><pre>{{ json_encode($reading, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre></details>
            @elseif($last = $latest[$run->id])
                <p>Last read {{ $last['at'] }} UTC. {{ $last['mode'] === 'unsupported' ? 'Miner response unsupported.' : 'Miner telemetry unavailable.' }}</p>
            @elseif($run->state === 'active')
                <p>Waiting for the first reading.</p>
            @endif
            @if($run->has_report)
                @can('report-export')
                    <a href="/observe/{{ $run->id }}/report?format=html">View report</a>
                    @if($job = $printJobs->get($run->id)?->first())
                        <p role="status">{{ $job->state === 'completed' ? 'Printed. The printer confirmed job completion.' : 'Print job '.$job->state.'. '.str_replace('_', ' ', $job->reason).'.' }}</p>
                    @elseif($printer && $printerAvailable)
                        <button type="button" wire:click="printReport('{{ $run->id }}')" wire:loading.attr="disabled" wire:target="printReport">Print</button>
                    @endif
                    <details>
                        <summary>Exports</summary>
                        <a href="/observe/{{ $run->id }}/report?format=text">Download text report</a>
                        <a href="/observe/{{ $run->id }}/report">Download JSON evidence</a>
                        <label><input form="observation-diagnostics" type="checkbox" name="runs[]" value="{{ $run->id }}"> Include run {{ $run->id }} in diagnostics</label>
                    </details>
                @endcan
            @endif
        </article>
    @empty
        <p>No observations recorded.</p>
    @endforelse
    @if($runs->contains('has_report', true))
        <button type="submit" form="observation-diagnostics">Download selected diagnostics</button>
    @endif
</div>
