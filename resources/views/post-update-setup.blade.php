<x-layouts.app title="Review appliance update">
<section class="setup-panel">
    <h2>Review appliance update</h2>
    <p>Installed revision <code>{{ $revision }}</code>. Automatic development updates are {{ $automatic ? 'on' : 'off' }}.</p>
    <p><a href="{{ route('operator-settings') }}">Review bench settings</a> or <a href="{{ route('appliance') }}">review appliance status</a> before using the bench.</p>
    <form method="post" action="{{ route('operator-setup.acknowledge') }}">
        @csrf
        <input type="hidden" name="revision" value="{{ $revision }}">
        <label><input type="checkbox" name="reviewed" value="1" required> I have reviewed the update.</label>
        <button type="submit">Continue to bench</button>
    </form>
</section>
</x-layouts.app>
