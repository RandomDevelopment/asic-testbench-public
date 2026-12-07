<div wire:poll.10s>
    <h2>Bench</h2>
    <x-feedback />
    @if($site)
        <p>{{ $site->name }} · {{ $site->timezone }}</p>
    @endif

    <section aria-labelledby="miner-discovery-heading" @if($discoveryDisabled === null) wire:init="discover" wire:poll.120s.visible="discover" @endif>
        <h3 id="miner-discovery-heading">Miner discovery</h3>
        @if($scope)<p>Reviewed miner network: {{ $scope }}.</p>@endif
        @if($discoveryDisabled !== null)
            <p role="status">Discovery is disabled. {{ $discoveryDisabled }}</p>
        @else
            @php($scanning = ($discoveryScan['deadline'] ?? null) !== null)
            <button type="button" wire:click="discover(true)" wire:loading.attr="disabled" wire:target="discover" @disabled($scanning)>Rescan</button>
            <div wire:key="bench-discovery-{{ $scanning ? 'pending' : 'result' }}" @if($scanning) wire:poll.2s.visible @endif>
                @if($scanning)
                    <p role="status">Scanning the reviewed miner network…</p>
                @elseif($discoveryScan === null)
                    <p role="status">Waiting to scan the reviewed network.</p>
                @else
                    @if($discoveryScan['at'] !== null)
                        @php($scannedAt = \Illuminate\Support\Carbon::createFromTimestamp($discoveryScan['at'], $site->timezone ?? 'UTC'))
                        <p>Last scanned <time datetime="{{ $scannedAt->toIso8601String() }}">{{ $scannedAt->format('Y-m-d H:i:s T') }}</time>.</p>
                    @endif
                    @if($discoveryScan['error'] !== null)
                        <p role="alert">Scan failed. {{ $discoveryScan['error'] }}</p>
                    @elseif(! in_array(true, array_column($discoveryScan['miners'], 'reachable'), true))
                        <p role="status">No miners found. Check that the miner is online and that the appliance can reach the miner LAN.</p>
                    @endif
                    @if($discoveryScan['miners'] !== [])
                        <ul>
                            @foreach($discoveryScan['miners'] as $miner)
                                <li wire:key="discovered-{{ $miner['address'] }}">
                                    <strong>{{ $miner['model'] }}</strong> · {{ $miner['firmware'] }} {{ $miner['version'] }}<br>
                                    {{ $miner['address'] }} · MAC {{ $miner['mac'] ?? 'Unavailable' }} · Hostname {{ $miner['hostname'] ?? 'Unavailable' }}<br>
                                    @if($miner['reachable'])
                                        Reachable · <button type="button" wire:click="selectDiscovered('{{ $miner['address'] }}')" wire:loading.attr="disabled">Use {{ $miner['address'] }}</button>
                                    @else
                                        Unreachable at last scan
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    @endif
                @endif
            </div>
        @endif
    </section>

    <h3>Start a test</h3>
    <p>Connect an Antminer S21 or S19j Pro running MegaMiner VNish. Bench replaces its pools, tests it, then verifies that mining has stopped.</p>
    @unless($benchEnabled)
        <p role="status">Live bench controls are unavailable. @can('administrative-configuration')<a href="{{ route('operator-settings', ['step' => 'network']) }}">Network settings</a>.@endcan</p>
    @endunless
    @if($benchSlots->isEmpty())
        <p>Configure a physical bench slot before starting a test.</p>
    @endif
    <form wire:submit="start">
        <div class="bench-actions">
            <div>
                <label for="observation-address">Exact miner IPv4 address</label>
                <input id="observation-address" wire:model.blur="address" inputmode="decimal" maxlength="15" required>
                <small>You can enter the IPv4 address manually.</small>
            </div>
            <div>
                <label for="bench-slot">Physical bench slot</label>
                <select id="bench-slot" wire:model="slot" required>
                    <option value="">Select a slot</option>
                    @foreach($benchSlots as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
                </select>
            </div>
            <div>
                <label for="observation-minutes">Duration in minutes</label>
                <input id="observation-minutes" wire:model="minutes" type="number" min="30" max="1440" required>
            </div>
            <div>
                <label for="bench-rating">Sticker TH/s</label>
                <input id="bench-rating" wire:model="rating" type="number" min="0.01" max="10000" step="0.01">
            </div>
            <div>
                <label for="bench-owner">Owner</label>
                <input id="bench-owner" wire:model="owner" maxlength="80">
            </div>
        </div>
        <p>Printing requires the miner serial, sticker TH/s, and owner.</p>
        <p><label><input wire:model="authorized" type="checkbox" required> I confirm this address belongs to the miner in the selected slot and authorize the test.</label></p>
        <p><label><input wire:model="keepRunning" type="checkbox"> Keep mining after a completed test</label></p>
        <button type="submit" wire:loading.attr="disabled" wire:target="start,recall" @disabled(! $benchEnabled || $benchSlots->isEmpty())>Start</button>
        <button type="button" wire:click="recall" wire:loading.attr="disabled" wire:target="start,recall" @disabled(! $benchEnabled)>Read saved details</button>
        <span wire:loading wire:target="start,recall" role="status">Checking miner…</span>
        @if($identityPreview !== null)
            <p>{{ $identityPreview['label'] }} · {{ strtoupper($identityPreview['mac']) }} · Serial {{ $identityPreview['serial'] ?? 'unavailable' }}</p>
        @endif
    </form>

    <h3>Runs and reports</h3>
    @if($printer && $printerAvailable)
        <p>Printer: {{ $printer }}.</p>
    @else
        <p>Printing is unavailable. @can('administrative-configuration')<a href="{{ route('operator-settings', ['step' => 'printer']) }}">Printer settings</a>.@endcan</p>
    @endif
    @forelse($runs as $run)
        <article wire:key="observation-{{ $run->id }}" class="bench-run">
            <h4>{{ $run->unit['label'] ?? $run->test['installed']['label'] ?? $latest[$run->id]['data']['model'] ?? 'Miner' }} · {{ $run->address }}</h4>
            <p>Run <code>{{ $run->id }}</code>. Started {{ $run->started_at }} UTC.</p>
            @if($run->test !== null)
                @if($run->state === 'active')
                    <p role="status">{{ match ($run->stage) {
                        'identify' => 'Verifying miner identity',
                        'pools' => 'Replacing and verifying pools',
                        'sensors', 'restart', 'reboot', 'verify_preparation' => 'Verifying pre-test settings',
                        'resume' => 'Resuming mining',
                        'warm_up' => 'Warming up and checking stability',
                        'measuring' => 'Measuring hashrate',
                        'pause', 'verify_stop' => 'Verifying mining has stopped',
                        default => 'Test in progress',
                    } }}.</p>
                    @if($run->stage === 'measuring')
                        <progress aria-label="Measured test progress" value="{{ $run->test['elapsed'] ?? 0 }}" max="{{ $run->duration_seconds }}"></progress>
                        <p>{{ intdiv($run->test['elapsed'] ?? 0, 60) }} of {{ intdiv($run->duration_seconds, 60) }} measured minutes.</p>
                    @endif
                    @if(! isset($run->test['outcome']) && ! ($run->test['abort'] ?? false))
                        <button type="button" wire:click="stop('{{ $run->id }}')" wire:loading.attr="disabled">Stop test</button>
                    @endif
                @else
                    <p role="status">{{ $run->report_status ?? ($run->test['outcome'] === 'UNSUPPORTED' ? 'Not supported yet.' : $run->test['outcome']) }}
                        @if($run->test['outcome'] !== 'UNSUPPORTED' && $run->test['reason'] !== '') {{ $run->test['reason'] }} @endif
                    </p>
                @endif
                @if($unit = $run->unit ?? $run->test['installed'] ?? null)
                    <p>Firmware: {{ trim(($unit['brand'] === 'megaminer' ? 'MegaMiner VNish' : ($unit['family'] ?? 'Unknown')).' '.($unit['version'] ?? '')) }}.
                        @if($run->unit !== null) MAC {{ strtoupper($unit['mac']) }} · Serial {{ $unit['serial'] ?? 'unavailable' }}.@endif
                    </p>
                @endif
                @if(($run->test['safety'] ?? null) === 'verified_stopped')
                    <p>Mining stopped. Readback confirmed zero hashrate.</p>
                @elseif(($run->test['safety'] ?? null) === 'left_running')
                    <p>Mining left running as requested.</p>
                @elseif($run->state === 'safety_attention')
                    <p role="alert">Safety attention required. Bench could not verify the miner stopped. Check the physical miner.</p>
                    <button type="button" wire:click="verifyStopped('{{ $run->id }}')" wire:loading.attr="disabled">Verify stopped state</button>
                @endif
                @can('administrative-configuration')
                    <a href="{{ route('appliance.debug-logs', ['run' => $run->id]) }}">Download run debug log</a>
                @endcan
            @else
                <p>{{ $run->state === 'active' ? 'Read-only observation in progress.' : ($run->report_status ?? 'Read-only observation complete.') }}</p>
            @endif
            @if($reading = $latest[$run->id]['data'] ?? null)
                <p>Last reading {{ $latest[$run->id]['at'] }} UTC. Hashrate {{ $reading['hashrate_ths'] ?? 'unavailable' }} TH/s. Power {{ $reading['power_w'] ?? 'unavailable' }} W.</p>
            @endif
            @if($run->has_report)
                @can('report-export')
                    <a href="/observe/{{ $run->id }}/report?format=html">View report</a>
                    @if($job = $printJobs->get($run->id)?->first())
                        <p role="status">{{ $job->state === 'completed' ? 'Printed. The printer confirmed job completion.' : 'Print job '.$job->state.'. '.str_replace('_', ' ', $job->reason).'.' }}</p>
                    @elseif($printer && $printerAvailable && ($run->bench_slot_id === null || $run->print_ready))
                        <button type="button" wire:click="printReport('{{ $run->id }}')" wire:loading.attr="disabled" wire:target="printReport">Print</button>
                    @elseif($run->bench_slot_id !== null && ! $run->print_ready)
                        <p>Print unavailable. A completed result, confirmed closeout, serial, sticker TH/s, and owner are required.</p>
                    @endif
                    <details>
                        <summary>Exports</summary>
                        <a href="/observe/{{ $run->id }}/report?format=text">Download text report</a>
                        <a href="/observe/{{ $run->id }}/report">Download JSON evidence</a>
                    </details>
                @endcan
            @endif
        </article>
    @empty
        <p>No runs recorded.</p>
    @endforelse
</div>
