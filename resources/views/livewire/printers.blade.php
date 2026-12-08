<div>
    <x-feedback />
    <h2>Printers</h2>
    <p>Printing uses a saved PDF version. Accepted means the printer returned a job ID. It does not prove that a page printed.</p>
    @can('administrative-configuration')
        <form wire:submit="save">
            <h3>Add printer configuration</h3>
            <p>Saved configurations retain their original destination. Add a new configuration when a destination changes.</p>
            <label for="printer-name">Name</label><input id="printer-name" wire:model="name" maxlength="255" required>
            @if(app()->environment('testing'))
            <label for="printer-backend">Backend</label><select id="printer-backend" wire:model="backend"><option value="replay">Replay, synthetic</option><option value="direct_ipp">Direct IPP</option></select>
            @endif
            <label for="printer-uri">Printer URI with explicit IP address and port</label><input id="printer-uri" wire:model="uri" maxlength="1024" required>
            <label for="printer-credential">Credential reference</label><select id="printer-credential" wire:model="credentialRef"><option value="">None</option><option value="primary">Primary IPPS credential</option></select>
            @if(app()->environment('testing'))
            <label for="printer-scenario">Replay response</label><select id="printer-scenario" wire:model="replayScenario">@foreach(['ready', 'unavailable', 'rejected', 'malformed', 'timeout', 'stalled', 'processing', 'canceled', 'aborted', 'missing', 'restarted'] as $scenario)<option value="{{ $scenario }}">{{ $scenario }}</option>@endforeach</select>
            @endif
            <p>Live printing requires installation configuration. Use the managed credential for a printer that requires authentication.</p>
            <button type="submit">Save printer</button>
        </form>
        @if($printerBridgeAvailable)
            <section aria-labelledby="cups-bridge-title">
                <h3 id="cups-bridge-title">Local CUPS printer bridge</h3>
                <p>Forwards print jobs from the isolated appliance network to an IPP-Everywhere printer on your LAN. Queue names are immutable once assigned; choose a new queue name when changing printer targets.</p>
                @if(! $printerLiveEnabled)
                    <p>Live printing is disabled until the installation configures <code>PRINT_LIVE_ENABLED=true</code>, <code>PRINT_TOPOLOGY_REVIEWED=true</code>, and site <code>PRINT_DENIED_NETWORKS</code> in <code>instance.env</code> and restarts <code>testbench.service</code>.</p>
                @endif
                <dl>
                    <dt>Bridge status</dt><dd>{{ $printerBridge['state'] === 'pending_policy' ? 'Pending printing policy' : $printerBridge['state'] }}@if($printerBridge['error']) ({{ str_replace('_', ' ', $printerBridge['error']) }})@endif</dd>
                    @if($printerBridge['queues'] !== [])
                        @foreach($printerBridge['queues'] as $queueName => $queueInfo)
                            <dt>CUPS queue {{ $queueName }}</dt><dd>{{ $queueInfo['target_uri'] }} — {{ $queueInfo['state'] === 'pending_policy' ? 'Pending printing policy' : $queueInfo['state'] }}@if($queueInfo['error']) ({{ str_replace('_', ' ', $queueInfo['error']) }})@endif</dd>
                        @endforeach
                    @endif
                </dl>
                <form wire:submit="saveBridge">
                    <label for="bridge-name">Bridge printer display name</label><input id="bridge-name" wire:model="bridgeName" maxlength="255" required>
                    <label for="bridge-queue">Local CUPS queue name</label><input id="bridge-queue" wire:model="bridgeQueue" maxlength="64" required>
                    <label for="bridge-target-uri">LAN IPP-Everywhere printer URI</label><input id="bridge-target-uri" wire:model="bridgeTargetUri" maxlength="1024" placeholder="ipp://192.0.2.20:631/ipp/print" required>
                    <button type="submit">Save CUPS bridge</button>
                </form>
            </section>
        @endif
    @endcan
    <h3>Configured printers</h3>
    @forelse($printers as $printer)
        <article>
            <h4>{{ $printer->name }}</h4>
            <p>{{ $printer->backend === 'replay' ? 'Synthetic replay' : 'Direct IPP' }}</p>
            @can('administrative-configuration')
                <p>{{ $printer->uri }}</p>
                <button wire:click="check('{{ $printer->id }}')" wire:loading.attr="disabled">Check capabilities</button>
                <button wire:click="testPage('{{ $printer->id }}')" wire:confirm="Submit one printer test page?" wire:loading.attr="disabled">Submit test page</button>
            @endcan
            @if(isset($checks[$printer->id]))
                @php($check = json_decode($checks[$printer->id]->document, true))
                <p>Last check {{ $checks[$printer->id]->recorded_at }}: {{ $check['result']['reason'] }}.</p>
            @else
                <p>No capability check recorded.</p>
            @endif
        </article>
    @empty
        <p>No printers configured. An administrator can add one.</p>
    @endforelse
    <h3>Submission history</h3>
    <p>Refresh this page to see queued submissions. Unknown requests do not resubmit automatically. Inspect the physical printer before requesting a reprint.</p>
    <label for="print-reason">Recovery reason or physical confirmation evidence</label><textarea id="print-reason" wire:model="reason" maxlength="1000"></textarea>
    <label for="alternate-printer">Printer for an explicit reprint</label><select id="alternate-printer" wire:model="alternatePrinter"><option value="">Original printer</option>@foreach($printers as $printer)<option value="{{ $printer->id }}">{{ $printer->name }}</option>@endforeach</select>
    @forelse($jobs as $job)
        <article>
            <h4>Request {{ $job->id }}</h4>
            <p>{{ $job->printer_name }}, {{ $job->backend === 'replay' ? 'synthetic replay' : 'direct IPP' }}. {{ $job->kind }}. State {{ $job->state }}. Reason {{ $job->reason }}.</p>
            @if(in_array($job->state, ['unknown', 'timed_out']))<p>Inspect the output tray and the exact printer queue before requesting another copy. Retry status when an external job ID is available. An empty queue does not prove completion.</p>@endif
            @if($job->reason === 'document_integrity_failed')<p>The saved document failed integrity verification. Preserve the history and restore verified storage before printing.</p>@elseif($job->state === 'failed')<p>Check printer power, paper, toner and queue status. Resolve the fault before authorizing a linked reprint.</p>@endif
            @if($job->state === 'manually_confirmed')<p>An operator confirmed physical printing. Prior automated observations are retained.</p>@endif
            <p>Artifact {{ $job->observation_run_id ?? $job->artifact_id ?? 'fixed test page' }}. SHA256 {{ $job->document_hash }}. {{ $job->byte_count }} bytes.</p>
            @if($job->external_job_id !== null)<p>External job {{ $job->external_job_id }}. {{ $job->state === 'completed' ? 'Completion was reported by this exact printer job.' : 'See the recorded state and physical printer.' }}</p>@endif
            @if($job->parent_id)<p>Linked prior attempt {{ $job->parent_id }}.</p>@endif
            <p>{{ $job->copies }} copies. Policy {{ $job->policy }}.</p>
            <a href="{{ route('printing.diagnostics', ['job' => $job->id]) }}">Download redacted print diagnostics</a>
            @if($job->artifact_id || $job->observation_run_id)
                <a href="{{ route('printing.artifact', ['job' => $job->id]) }}">Download the exact PDF</a>
            @endif
            @if(in_array($job->state, ['accepted','processing','unknown','timed_out']))
                @if($job->external_job_id)
                    <button wire:click="retryStatus('{{ $job->id }}')">Retry status</button>
                    <button wire:click="cancel('{{ $job->id }}')" wire:confirm="Request cancellation of this exact external job?">Request cancellation</button>
                @endif
            @endif
            @if(in_array($job->state, ['accepted','processing','unknown','timed_out','failed','canceled']))
                <button wire:click="confirm('{{ $job->id }}')" wire:confirm="Have you physically verified this exact document printed?">Confirm physical printing</button>
            @endif
            <button wire:click="reprint('{{ $job->id }}')" wire:confirm="This can print an additional copy. Have you checked the original printer and entered a reason?" wire:loading.attr="disabled">Request explicit reprint</button>
        </article>
    @empty
        <p>No print requests recorded.</p>
    @endforelse
    {{ $jobs->links() }}
</div>
