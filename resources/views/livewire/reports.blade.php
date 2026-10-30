<div>
    <x-feedback />
    <h2>Reports</h2>
    <p>Issued versions retain their original data and download bytes. Corrections apply to report physical facts. They do not change inventory, evaluation or print jobs.</p>
    @forelse($runs as $run)
        <p>Run {{ $run->workflow_id }} <button wire:click="inspect('{{ $run->workflow_id }}')">View versions</button></p>
    @empty
        <p>No reports have been issued.</p>
    @endforelse
    {{ $runs->links() }}
    @if($workflow !== '')
        <h3>Current print history</h3>
        @forelse($printJobs as $printJob)<p>Version {{ $printJob->report_version }}, {{ $printJob->audience }}. Print {{ $printJob->id }}. {{ $printJob->state }}. {{ $printJob->reason }}. <a href="{{ route('printing.diagnostics', ['job' => $printJob->id]) }}">Print evidence</a></p>@empty<p>No print requests for this workflow.</p>@endforelse
        <h3>Version history</h3>
        <label for="report-printer">Printer for PDF submission</label>
        <select id="report-printer" wire:model="printer"><option value="">Choose a printer</option>@foreach($printers as $configuredPrinter)<option value="{{ $configuredPrinter->id }}">{{ $configuredPrinter->name }}{{ $configuredPrinter->backend === 'replay' ? ' (synthetic replay)' : '' }}</option>@endforeach</select>
        <p><a href="{{ route('printers') }}">View printer setup and submission history</a>. Printing does not change this frozen report.</p>
        @foreach(['customer', 'internal'] as $audience)
            <p><a href="{{ route('reports.history', ['workflow' => $workflow, 'audience' => $audience]) }}">Export {{ $audience }} version history</a></p>
        @endforeach
        @foreach($history as $entry)
            @php($data = $entry['snapshot'])
            <article>
                <h4>Version {{ $data['version'] }}. {{ $entry['current'] ? 'Current' : 'Superseded' }}{{ $entry['original'] ? ', original' : '' }}</h4>
                <p>Report {{ $data['report_id'] }} issued {{ $data['issued_at'] }}. Outcome {{ $data['run']['outcome'] }}. Safety {{ $data['safety']['state'] }} as recorded in this version. Print {{ $data['print']['state'] }} as recorded.</p>
                @if($data['supersedes_id'])<p>Supersedes {{ $data['supersedes_id'] }}.</p>@endif
                @if($entry['superseded_by_id'])<p>Superseded by {{ $entry['superseded_by_id'] }}.</p>@endif
                @foreach($data['physical_facts'] as $field => $value)<p>{{ ['sticker_model' => 'Sticker model', 'sticker_hashrate_ths' => 'Sticker rating', 'owner' => 'Owner or customer', 'visual_condition' => 'Visual condition'][$field] }}: {{ $value['state'] === 'known' ? $value['value'] : $value['state'] }}{{ $field === 'sticker_hashrate_ths' && $value['state'] === 'known' ? ' TH/s' : '' }}</p>@endforeach
                <p>Version reason: {{ $data['change']['reason'] }}.</p>
                @if($data['change']['actor'])<p>Correction by {{ $data['change']['actor']['name'] }} at {{ $data['change']['at'] }}. Changed {{ implode(', ', $data['change']['fields']) }}.</p>@endif
                @if(count($entry['artifacts']) === 2)
                    @foreach(['customer', 'internal'] as $audience)
                        @foreach(['text', 'pdf'] as $format)
                            <a href="{{ route('reports.download', ['report' => $data['report_id'], 'audience' => $audience, 'format' => $format]) }}">Download {{ $audience }} {{ $format }} version {{ $data['version'] }}</a>
                        @endforeach
                        <button wire:click="printReport('{{ $data['report_id'] }}', '{{ $audience }}')" wire:confirm="Submit this exact {{ $audience }} PDF version to the selected printer?" wire:loading.attr="disabled">Submit {{ $audience }} PDF version {{ $data['version'] }}</button>
                    @endforeach
                @else
                    <p>Exports are being prepared.</p>
                @endif
            </article>
        @endforeach
        <button wire:click="edit">Correct current report physical facts</button>
        @if($expectedCurrent !== '')
            <form wire:submit="correct">
                <p>Leave unknown values empty. This creates a successor to {{ $expectedCurrent }} and requests no printing.</p>
                <label for="report-model">Sticker model</label><input id="report-model" wire:model="stickerModel" maxlength="255">
                <label for="report-rating">Sticker rating in TH/s</label><input id="report-rating" type="number" step="0.000001" min="0" max="1000000" wire:model="stickerRating">
                <label for="report-owner">Owner or customer</label><input id="report-owner" wire:model="owner" maxlength="255">
                <label for="report-condition">Visual condition</label><input id="report-condition" wire:model="condition" maxlength="1000">
                <label for="report-reason">Correction evidence and reason</label><textarea id="report-reason" wire:model="reason" maxlength="1000" required></textarea>
                <label><input type="checkbox" wire:model="confirmed"> I confirm these physical facts from the unit or owner record.</label>
                <button type="submit">Issue corrected report version</button>
            </form>
        @endif
    @endif
</div>
