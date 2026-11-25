<div wire:poll.10s>
    <x-feedback />
    <h2>Appliance status</h2>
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
    <h3>Application updates</h3>
    <p>Installed application {{ config('development.version') }}. Available version {{ $developmentUpdate['available_version'] ?? 'unavailable' }}. Status {{ $developmentUpdate['state'] }}.</p>
    @if(!empty($developmentUpdate['error']))<p>{{ str_replace('_', ' ', $developmentUpdate['error']) }}</p>@endif
    <p>Development channel. Automatic updates {{ !empty($developmentUpdate['automatic']) ? 'enabled when idle' : 'not connected or disabled' }}. Checks run every 15 minutes.</p>
    @if(!empty($developmentUpdate['checked_at']))<p>Last checked {{ gmdate('Y-m-d H:i:s', $developmentUpdate['checked_at']) }} UTC.</p>@endif
    <p>Updates download from the configured private GitHub release and verify its signature and application images. Installation waits for 60 seconds of sustained idle, with no active test or unfinished safety action. The updater verifies a backup and checks application/database health after activation. Failed activation restores the previous application. Releases with changed database migrations require a separately reviewed upgrade.</p>
    @if(in_array($developmentUpdate['state'], ['unconfigured', 'not_running_in_appliance']))<p>Updates are not connected yet. You can keep testing. The appliance owner must complete the one-time updater connection.</p>@endif
    <h3>Existing replay release tools</h3>
    <p>Release execution uses replay services. No deployed service is pulled, restarted, migrated or updated here.</p>
    <p>Maintenance {{ $control->state }}. Channel {{ $control->channel }}. Replay installed version {{ $control->installed_version }}.</p>
    <h3>Update blockers</h3>
    @forelse($blockers as $blocker)<p>{{ str_replace('_', ' ', $blocker) }}</p>@empty<p>No current activity blocker. A sustained idle window is still required.</p>@endforelse
    <form wire:submit="schedule">
        <label for="update-channel">Replay update channel</label><select id="update-channel" wire:model="channel"><option value="stable">stable</option><option value="beta">beta</option></select>
        <label for="update-schedule">Earliest replay update time in the application timezone, optional</label><input id="update-schedule" type="datetime-local" wire:model="scheduledAt">
        <button type="submit">Save replay update policy</button>
    </form>
    <h3>Signed release candidates</h3>
    <form wire:submit="admit"><label for="candidate-directory">Local candidate folder name</label><input id="candidate-directory" wire:model="directory" maxlength="80" required><button type="submit">Verify local candidate</button></form>
    @forelse($candidates as $candidate)@php($manifest = json_decode($candidate->document, true)['manifest'])<article><h4>Candidate {{ $candidate->id }}</h4><p>Version {{ $manifest['version'] }}. Channel {{ $manifest['channel'] }}. Sequence {{ $manifest['sequence'] }}. Manifest SHA256 {{ $candidate->manifest_hash }}. {{ $candidate->state }}.</p><button wire:click="update('{{ $candidate->id }}')" wire:confirm="Request a replay update after the sustained idle gate?">Request replay update</button><button wire:click="authorizeRecovery('{{ $candidate->id }}')" wire:confirm="Authorize replay recovery to this saved version with the supplied reason?">Authorize exact replay recovery</button></article>@empty<p>No verified local candidates.</p>@endforelse
    <h3>Database backups</h3>
    <p>Local backups include database-backed reports, artifacts, reviewed private firmware files and instance application/printer configuration. Backup files are unencrypted and restricted to the appliance account. Restore verification requires a fresh isolated database. A restored database stays in recovery-required state.</p>
    <form wire:submit="backup"><label for="backup-reason">Backup reason</label><textarea id="backup-reason" wire:model="reason" maxlength="1000" required></textarea><button type="submit">Create and verify database backup</button></form>
    @forelse($backups as $backup)<article><h4>Backup {{ $backup->id }}</h4><p>{{ $backup->state }}. Created {{ $backup->created_at }}. SHA256 {{ $backup->archive_hash ?? 'unavailable' }}.</p>@if(in_array($backup->state, ['verified', 'needs_verification']))<button wire:click="verifyBackup('{{ $backup->id }}')">Verify backup again</button>@endif</article>@empty<p>No backups recorded.</p>@endforelse
    <h3>Replay update attempts</h3>
    @forelse($updates as $update)<p>Attempt {{ $update->id }}. {{ $update->state }}. Backup {{ $update->backup_id ?? 'not yet verified' }}.</p>@empty<p>No update attempts.</p>@endforelse
    <h3>Recent evidence</h3>
    @foreach($events as $event)<details><summary>{{ $event->kind }} at {{ $event->recorded_at }}</summary><pre>{{ $event->document }}</pre></details>@endforeach
</div>
