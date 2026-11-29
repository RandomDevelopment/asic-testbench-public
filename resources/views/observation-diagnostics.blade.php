<x-layouts.app title="Preview diagnostics">
    <h2>Preview diagnostics</h2>
    <p>Showing {{ $manifest['included_run_count'] }} of {{ count($manifest['requested']['runs']) }} selected runs.</p>
    @if($manifest['requested']['from_utc_inclusive'] || $manifest['requested']['until_utc_exclusive'])
        <dl>
            <dt>From, inclusive</dt>
            <dd>{{ $manifest['requested']['from_utc_inclusive'] ? $manifest['requested']['from_utc_inclusive'].' UTC' : 'No lower bound' }}</dd>
            <dt>Until, exclusive</dt>
            <dd>{{ $manifest['requested']['until_utc_exclusive'] ? $manifest['requested']['until_utc_exclusive'].' UTC' : 'No upper bound' }}</dd>
        </dl>
    @endif
    <ul>
        @if(in_array('reports', $manifest['requested']['categories'], true))
            @php($reportCount = array_sum(array_column($manifest['included_scope'], 'report')))
            <li>{{ $reportCount }} {{ Str::plural('saved report summary', $reportCount) }}</li>
        @endif
        @if(in_array('samples', $manifest['requested']['categories'], true))
            @php($sampleCount = array_sum(array_column($manifest['included_scope'], 'samples')))
            <li>{{ $sampleCount }} {{ Str::plural('telemetry reading', $sampleCount) }}</li>
        @endif
        @if(in_array('logs', $manifest['requested']['categories'], true))
            @php($logCount = array_sum(array_column($manifest['included_scope'], 'logs')))
            @php($errorCount = array_sum(array_column($manifest['included_scope'], 'errors')))
            <li>{{ $logCount }} {{ Str::plural('run application log entry', $logCount) }} and {{ $errorCount }} {{ Str::plural('error', $errorCount) }}</li>
        @endif
        <li>Bundle manifest and component versions</li>
    </ul>
    @if($manifest['partial'])
        <h3>Omissions and limits</h3>
        <ul>
            @if($manifest['missing_selections'])
                <li>Unavailable run selections ({{ count($manifest['missing_selections']) }})</li>
            @endif
            @foreach($manifest['omissions'] as $reason => $count)
                <li>{{ match($reason) {
                    'report_missing' => 'Missing saved reports',
                    'whole_run_report_outside_window' => 'Whole-run reports excluded by the time window',
                    'report_unverifiable' => 'Unverifiable saved reports',
                    'reports_oversized' => 'Saved reports over the size limit',
                    'sample_reading_unavailable' => 'Unavailable telemetry readings',
                    'sample_unverifiable' => 'Unverifiable telemetry readings',
                    'samples_oversized' => 'Telemetry readings over the size limit',
                    'no_samples_in_scope' => 'Runs without telemetry in scope',
                    'log_unverifiable' => 'Unverifiable application log entries',
                    'logs_oversized' => 'Application log entries over the size limit',
                    'no_application_logs_in_scope' => 'Runs without application logs in scope',
                    'bench_protocol_unavailable' => 'Runs without a supported stored bench protocol',
                    'unsupported_or_redacted_fields' => 'Unsupported or redacted fields',
                    default => 'Other omissions',
                } }} ({{ $count }})</li>
            @endforeach
            @foreach($manifest['limits_reached'] as $limit)
                <li>{{ match($limit) {
                    'reports_document_bytes' => 'Saved report size limit reached',
                    'samples_document_bytes' => 'Telemetry reading size limit reached',
                    'samples_row_count' => 'Telemetry reading count limit reached',
                    'logs_document_bytes' => 'Application log entry size limit reached',
                    'logs_row_count' => 'Application log entry count limit reached',
                    default => 'Other collection limit reached',
                } }}</li>
            @endforeach
            @foreach($manifest['collection_failures'] as $category => $count)
                <li>Collection failures for {{ match($category) {
                    'reports' => 'saved reports', 'samples' => 'telemetry readings', 'logs' => 'application logs',
                    default => 'other evidence',
                } }} ({{ $count }})</li>
            @endforeach
        </ul>
    @endif
    <p>The preview archive is {{ number_format($archiveBytes / 1024, 1) }} KiB. Download collects the same scope again, so results can change while a run is active.</p>
    <p>Identifiers are replaced within each archive. Timing, readings, and firmware details can still identify a run or miner. Review the archive before sharing it.</p>
    <p><a href="{{ route('observation-diagnostics.export') }}?{{ $selection }}">Download diagnostics</a> · <a href="{{ route('observation-diagnostics.settings') }}">Back to run selection</a></p>
</x-layouts.app>
