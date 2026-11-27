@props(['enabled', 'staged' => false])
@if($staged)<input type="hidden" name="automatic" value="0">@endif
<label>
    <input type="checkbox" role="switch" @checked($enabled)
        @if($staged) name="automatic" value="1"
        @else wire:click="setAutomaticUpdates($event.target.checked)" wire:loading.attr="disabled" wire:target="setAutomaticUpdates" @endif>
    Automatically install development updates
</label>
