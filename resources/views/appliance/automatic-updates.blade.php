<p>Installed version {{ config('development.version') }}@if(preg_match('/^[0-9a-f]{40}$/D', config('app.revision'))) ({{ substr(config('app.revision'), 0, 12) }})@endif.</p>
<p>Last check {{ isset($developmentUpdate['checked_at']) ? gmdate('Y-m-d H:i:s', $developmentUpdate['checked_at']) . ' UTC' : 'Never' }}.</p>
@if($updatePreferencesAvailable)
    <label>
        <input type="checkbox" role="switch" wire:click="setAutomaticUpdates($event.target.checked)" wire:loading.attr="disabled" wire:target="setAutomaticUpdates" @checked($automaticUpdates)>
        Automatically install development updates
    </label>
    @if($automaticUpdates)
        <p>Checks GitHub every 15 minutes. Installation waits for 60 seconds of sustained idle and verifies a backup before restarting the application.</p>
        @if(!empty($developmentUpdate['available_version']))
            <p>Available version {{ $developmentUpdate['available_version'] }}@if(!empty($developmentUpdate['available_revision'])) ({{ substr($developmentUpdate['available_revision'], 0, 12) }})@endif.</p>
        @endif
        @if(!empty($developmentUpdate['state']))
            <p>Status {{ str_replace('_', ' ', $developmentUpdate['state']) }}.</p>
        @endif
    @endif
    @if($automaticUpdates || in_array($developmentUpdate['state'] ?? '', ['activating', 'rolling_back', 'recovery_required'], true))
        @if(!empty($developmentUpdate['error']))
            <p>{{ str_replace('_', ' ', $developmentUpdate['error']) }}.</p>
        @endif
    @endif
@else
    <p>The appliance updater is unavailable.</p>
@endif
