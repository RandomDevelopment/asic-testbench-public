<div>
<h2>Profiles</h2>
<p>Versions preserve non-secret configuration. Selecting a version does not operate hardware.</p>
@can('administrative-configuration')<button wire:click="installDefaults" wire:loading.attr="disabled">Install defaults</button>@endcan
<label for="profile-version">Profile version</label>
<select id="profile-version" wire:model="version"><option value="">Select a version</option>@foreach($versions as $item)<option value="{{ $item->id }}">{{ $item->name }} version {{ $item->version }}</option>@endforeach</select>
<button wire:click="loadVersion" wire:loading.attr="disabled">View version</button>
<label for="profile-document">Non-secret configuration JSON</label>
<textarea id="profile-document" wire:model="configuration" rows="20" style="width:100%" @cannot('administrative-configuration') readonly @endcannot></textarea>
@if($errors->any())<div role="alert"><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
@if(session('status'))<p role="status">{{ session('status') }}</p>@endif
@can('administrative-configuration')
<button wire:click="save" wire:loading.attr="disabled">Save new version</button>
<x-field name="name" label="Clone name" wire:model="name" />
<button wire:click="cloneProfile" wire:loading.attr="disabled">Clone profile</button>
<label for="site">Site</label><select id="site" wire:model="site"><option value="">Select a site</option>@foreach($sites as $item)<option value="{{ $item->id }}">{{ $item->name }}</option>@endforeach</select>
<button wire:click="selectProfile" wire:loading.attr="disabled">Select for site</button>
@endcan
<p wire:loading role="status">Loading profiles...</p>
</div>
