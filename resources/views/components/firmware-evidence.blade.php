@props(['detection', 'planning' => false])
<section aria-label="{{ $planning ? 'Firmware planning evidence' : 'Intake firmware evidence' }}">
    <h4>{{ $planning ? 'Firmware planning evidence' : 'Firmware detection' }}</h4>
    @if($detection === null)
        <p role="alert">Saved firmware evidence is unavailable. Review the source before planning a transition.</p>
    @else
        <dl>
            <dt>Firmware family</dt><dd>{{ $detection['family'] ?? 'Unknown' }}</dd>
            <dt>Distributor</dt><dd>{{ $detection['distributor'] ?? 'Unknown' }}</dd>
            <dt>Firmware version</dt><dd>{{ $detection['version'] ?? 'Unknown' }}</dd>
            <dt>Detection confidence</dt><dd>{{ $detection['confidence'] }}</dd>
            <dt>Model</dt><dd>{{ $detection['model'] ?? 'Unknown' }}</dd>
            <dt>Control board</dt><dd>{{ $detection['control_board'] ?? 'Unknown' }}</dd>
        </dl>
        @if($detection['confidence'] !== 'confirmed')
            <p role="alert">Firmware detection needs review. Missing or conflicting evidence cannot approve a transition.</p>
        @endif
        <p>Model and control-board compatibility are unverified. Detection does not authorize firmware changes.</p>
        <details style="overflow-wrap: anywhere">
            <summary>Firmware evidence details</summary>
            <p>Source {{ $detection['evidence']['ref'] }}. SHA-256 {{ $detection['evidence']['sha256'] }}.</p>
            <p>Evidence class {{ $detection['evidence']['source_class'] }}. Source parser {{ $detection['evidence']['parser_version'] }}. Classifier {{ $detection['parser_version'] }}.</p>
            @foreach($detection['warnings'] as $warning)<p>{{ $warning }}</p>@endforeach
            @foreach($detection['signatures'] as $path => $family)<p>{{ $path }} supports {{ $family }}.</p>@endforeach
        </details>
    @endif
</section>
