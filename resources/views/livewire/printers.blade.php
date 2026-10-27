<div>
    <x-feedback />
    <h2>Printers</h2>
    <p>Printing uses a saved PDF version. Accepted means the printer returned a job ID. It does not prove that a page printed. Replay printers simulate responses and never print.</p>
    @can('administrative-configuration')
        <form wire:submit="save">
            <h3>Add printer configuration</h3>
            <p>Saved configurations retain their original destination. Add a new configuration when a destination changes.</p>
            <label for="printer-name">Name</label><input id="printer-name" wire:model="name" maxlength="255" required>
            <label for="printer-backend">Backend</label><select id="printer-backend" wire:model="backend"><option value="replay">Replay, synthetic</option><option value="direct_ipp">Direct IPP</option></select>
            <label for="printer-uri">Printer URI with explicit IP address and port</label><input id="printer-uri" wire:model="uri" maxlength="1024" required>
            <label for="printer-credential">Credential reference</label><select id="printer-credential" wire:model="credentialRef"><option value="">None</option><option value="primary">Primary IPPS credential</option></select>
            <label for="printer-scenario">Replay response</label><select id="printer-scenario" wire:model="replayScenario">@foreach(['ready', 'unavailable', 'rejected', 'malformed', 'timeout'] as $scenario)<option value="{{ $scenario }}">{{ $scenario }}</option>@endforeach</select>
            <p>Live printing requires installation configuration. Enter no password in this form. Direct IPP uses the ready scenario.</p>
            <button type="submit">Save printer</button>
        </form>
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
    <p>Refresh this page to see queued submissions. Failed and unknown requests do not resubmit automatically. Completion tracking and authorized reprints are not available yet.</p>
    @forelse($jobs as $job)
        <article>
            <h4>Request {{ $job->id }}</h4>
            <p>{{ $job->printer_name }}, {{ $job->backend === 'replay' ? 'synthetic replay' : 'direct IPP' }}. {{ $job->kind }}. State {{ $job->state }}. Reason {{ $job->reason }}.</p>
            <p>Artifact {{ $job->artifact_id ?? 'fixed test page' }}. SHA256 {{ $job->document_hash }}. {{ $job->byte_count }} bytes.</p>
            @if($job->external_job_id !== null)<p>External job {{ $job->external_job_id }}. Physical completion remains unverified.</p>@endif
        </article>
    @empty
        <p>No print requests recorded.</p>
    @endforelse
    {{ $jobs->links() }}
</div>
