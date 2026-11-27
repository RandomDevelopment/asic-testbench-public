<article aria-label="Firmware plan" role="status">
    <h3>Firmware plan {{ $firmwarePlan['status'] === 'keep' ? '· Keep installed firmware' : '· '.ucfirst($firmwarePlan['status']) }}</h3>
    <p>{{ $firmwarePlan['model'] ?? 'Model unconfirmed' }} at {{ $firmwarePlan['address'] }}.
        {{ $firmwareOptions[$firmwarePlan['source'] ?? ''] ?? (($firmwarePlan['source'] ?? null) === 'other-vnish' ? 'Other or unbranded VNish' : 'Source unconfirmed') }}
        {{ $firmwarePlan['version'] ?? '' }} → {{ $firmwareOptions[$firmwarePlan['target']] }}.</p>
    @if(($firmwarePlan['path']['status'] ?? null) === 'verified')
        <p>Verified procedure. {{ $firmwarePlan['path']['procedure'] }}</p>
        <p>Required package: {{ $firmwarePlan['path']['package'] }}.</p>
    @endif
    @if(isset($firmwarePlan['package']))
        <p>Catalog release candidate. {{ $firmwarePlan['package']['model'] }}, {{ $firmwarePlan['package']['board'] }}, version {{ $firmwarePlan['package']['version'] }}.
            SHA-256 <code>{{ $firmwarePlan['package']['sha256'] }}</code>.</p>
    @endif
    <p>{{ $firmwarePlan['message'] }}</p>
    <p>Run {{ $firmwarePlan['run'] }} · <time datetime="{{ $firmwarePlan['recorded_at'] }}">{{ $firmwarePlan['recorded_at'] }}</time></p>
</article>
