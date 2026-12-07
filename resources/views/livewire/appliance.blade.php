<div wire:poll.10s>
    <x-feedback />
    <h2>Appliance status</h2>
    <h3>Appliance address</h3>
    <p><code>{{ $applianceAddress['display'] }}</code></p>
    @if($applianceAddress['url'] !== null)
        <x-appliance-address-qr :url="$applianceAddress['url']" />
    @endif
    @if(is_dir(dirname(config('appliance.debug_archive'))))
        <h3>Testbench application and host debug logs</h3>
        @php($debugSnapshot = @filemtime(config('appliance.debug_archive')))
        @if($debugSnapshot !== false)
            <p><a href="{{ route('appliance.debug-logs') }}">Download debug logs</a></p>
            <p>Snapshot collected at {{ gmdate('Y-m-d H:i:s', $debugSnapshot) }} UTC. Review before sharing.</p>
        @else
            <p>The debug log snapshot is being prepared. Check again in a few minutes.</p>
        @endif
    @endif
    <h3>Automatic updates</h3>
    @include('appliance.automatic-updates')
    <h3>Database backups</h3>
    <p>Local backups include database-backed reports, artifacts, reviewed private firmware files and instance application/printer configuration. Backup files are unencrypted and restricted to the appliance account. Restore verification requires a fresh isolated database. A restored database stays in recovery-required state.</p>
    <form wire:submit="backup"><label for="backup-reason">Backup reason</label><textarea id="backup-reason" wire:model="reason" maxlength="1000" required></textarea><button type="submit">Create and verify database backup</button></form>
    @forelse($backups as $backup)<article><h4>Backup {{ $backup->id }}</h4><p>{{ $backup->state }}. Created {{ $backup->created_at }}. SHA256 {{ $backup->archive_hash ?? 'unavailable' }}.</p>@if(in_array($backup->state, ['verified', 'needs_verification']))<button wire:click="verifyBackup('{{ $backup->id }}')">Verify backup again</button>@endif</article>@empty<p>No backups recorded.</p>@endforelse
</div>
