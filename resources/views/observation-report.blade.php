<x-layouts.app title="Miner test report">
    <h2>Miner test report</h2>
    <p>Saved internal observation report. Device identifiers and network addresses may remain. Review before sharing.</p>
    <p><a href="/observe/{{ $run }}/report?format=text">Download text report</a> · <a href="/observe/{{ $run }}/report">Download JSON evidence</a> · <a href="/observe">Back to observations</a></p>
    <pre>{{ $text }}</pre>
</x-layouts.app>
