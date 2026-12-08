<div wire:poll.3s>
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
                                        Reachable
                                        @if(isset($miner['mac']) || isset($miner['serial']))
                                            · <button type="button" wire:click="selectDiscovered('{{ $miner['address'] }}', '{{ $discoveryScan['run'] }}')" wire:loading.attr="disabled">Use {{ $miner['address'] }}</button>
                                        @else
                                            · Identity unavailable. Enter the address manually.
                                        @endif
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
    <p>Bench identifies the miner first. On an Antminer S21 or S19j Pro running MegaMiner VNish, it replaces the pools, runs the test, and verifies that mining has stopped.</p>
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
                <input id="observation-address" wire:model.live.blur="address" inputmode="decimal" maxlength="15" required>
                <small>You can enter the IPv4 address manually.</small>
            </div>
            <div>
                <label for="bench-slot">Physical bench slot</label>
                <select id="bench-slot" wire:model.live.change="slot" required>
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
        @if($printer && (! ($identityPreview['serial'] ?? $discoveredSerial) || $rating === '' || $owner === ''))
            <p>Printing requires the miner serial, sticker TH/s, and owner.</p>
        @endif
        @if($requiresConfirmation)
            <p><label><input wire:model="authorized" type="checkbox" wire:loading.attr="disabled" wire:target="address,slot,selectDiscovered" required> I confirm this address belongs to the miner in the selected slot and authorize the test.</label></p>
        @endif
        <p>
            <label for="bench-keep-mining">After a completed test</label>
            <select id="bench-keep-mining" wire:model="keepMining">
                <option value="site">Site default ({{ ($site->keep_mining_default ?? false) ? 'keep mining' : 'stop mining' }})</option>
                <option value="stop">Stop mining</option>
                <option value="keep">Keep mining</option>
            </select>
        </p>
        <button type="submit" wire:loading.attr="disabled" wire:target="start,recall,address,slot,selectDiscovered" @disabled(! $benchEnabled || $benchSlots->isEmpty())>Start</button>
        <button type="button" wire:click="recall" wire:loading.attr="disabled" wire:target="start,recall,address,slot,selectDiscovered" @disabled(! $benchEnabled)>Read saved details</button>
        <span wire:loading wire:target="start,recall" role="status">Checking miner…</span>
        @if($identityPreview !== null)
            <p>{{ \App\Domain\BenchTimeline::detected($identityPreview) }}. Serial {{ $identityPreview['serial'] ?? 'unavailable' }}.</p>
        @elseif($discoveredSerial !== null)
            <p>Serial {{ $discoveredSerial }}.</p>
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
            <h4>{{ $run->unit['label'] ?? $latest[$run->id]['data']['model'] ?? 'Miner' }} · {{ $run->address }}</h4>
            <p>Run <code>{{ $run->id }}</code>. Started {{ $run->started_at }} UTC.</p>
            @if($run->test !== null)
                @if($run->timeline !== [])
                    <ol aria-label="Run timeline">
                        @foreach($run->timeline as $step)
                            @php($label = \App\Domain\BenchTimeline::label($step['stage']))
                            <li @if($step['status'] === 'In progress') aria-current="step" @endif>
                                {{ $label }}. {{ $step['status'] }}.
                                @if(isset($step['started_at']))
                                    {{ number_format(max(0, ($step['finished_at'] ?? now()->getTimestampMs()) - $step['started_at']) / 1000, 1) }} s.
                                @endif
                                @if(isset($run->stage_progress[$step['stage']]))
                                    @php([$value, $max, $unit] = $run->stage_progress[$step['stage']])
                                    <progress aria-label="{{ $label }} progress" value="{{ min($value, $max) }}" max="{{ $max }}"></progress>
                                    <span>{{ $value }} of {{ $max }} {{ $unit }}.</span>
                                @elseif($step['status'] === 'In progress')
                                    <progress aria-label="{{ $label }} in progress"></progress>
                                @endif
                            </li>
                        @endforeach
                    </ol>
                @endif
                @if(isset($run->test['outcome']))
                    @php($unidentified = $run->test['outcome'] === 'UNSUPPORTED' && empty($run->unit['family']))
                    <p role="status">{{ $unidentified ? 'Identification incomplete' : $run->test['outcome'] }}.
                        @if(isset($run->test['error_code'])) <code>{{ $run->test['error_code'] }}</code>. @endif
                        @if($unidentified)
                            No firmware identity was recorded. Start a new run to retry identification.
                        @elseif(($run->test['reason'] ?? '') === 'Not supported yet.')
                            Detected {{ \App\Domain\BenchTimeline::detected($run->unit) }}.
                        @else
                            {{ $run->test['reason'] ?? '' }}
                        @endif
                    </p>
                @elseif(! ($run->test['abort'] ?? false) && $run->state === 'active')
                    <button type="button" wire:click="stop('{{ $run->id }}')" wire:loading.attr="disabled">Stop test</button>
                @endif
                @if($run->unit !== null)
                    <p>Detected {{ \App\Domain\BenchTimeline::detected($run->unit) }}.
                        @if(isset($run->unit['mac'])) MAC {{ strtoupper($run->unit['mac']) }}.@endif
                        Serial {{ $run->unit['serial'] ?? 'unavailable' }}.
                    </p>
                @endif
                @if(($run->test['safety'] ?? null) === 'verified_stopped')
                    <p>Mining stopped. Readback confirmed zero hashrate.</p>
                @elseif(($run->test['safety'] ?? null) === 'left_running')
                    <p>Mining left running as requested.</p>
                @elseif(($run->test['safety'] ?? null) === 'no_effect')
                    <p>Bench made no changes to the miner.</p>
                @elseif($run->state === 'safety_attention')
                    <p role="alert">Safety attention required. Bench could not verify the miner stopped. Check the physical miner.</p>
                    @if(isset($run->test['safety_error_code']))
                        <p><code>{{ $run->test['safety_error_code'] }}</code>. {{ \App\Domain\BenchTimeline::failureReason($run->test['safety_error_code']) }}</p>
                    @endif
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
