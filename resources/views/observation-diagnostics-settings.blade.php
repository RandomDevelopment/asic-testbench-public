<x-layouts.app title="Local diagnostics">
    <h2>Local diagnostics</h2>
    @if($runs->isEmpty())
        <p>No live runs recorded.</p>
    @else
        <form method="get" action="{{ route('observation-diagnostics.export') }}">
            <input type="hidden" name="preview" value="1">
            <input type="hidden" name="scope" value="custom">
            <fieldset>
                <legend>Select up to 20 runs</legend>
                @foreach($runs as $run)
                    <label>
                        <input type="checkbox" name="runs[]" value="{{ $run->id }}">
                        {{ $run->address }} · {{ $run->started_at }} UTC · {{ str_replace('_', ' ', $run->state) }} · <code>{{ $run->id }}</code>
                    </label>
                @endforeach
            </fieldset>
            <fieldset>
                <legend>Evidence to include</legend>
                <label><input type="checkbox" name="categories[]" value="reports" checked> Saved report summaries</label>
                <label><input type="checkbox" name="categories[]" value="samples" checked> Telemetry readings</label>
                <label><input type="checkbox" name="categories[]" value="logs"> Run application logs and errors</label>
            </fieldset>
            <fieldset>
                <legend>Optional UTC time window</legend>
                <label>From <input name="from" type="datetime-local"></label>
                <label>Until <input name="until" type="datetime-local"></label>
            </fieldset>
            <button type="submit">Preview selected diagnostics</button>
        </form>
    @endif
</x-layouts.app>
