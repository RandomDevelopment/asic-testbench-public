<div>
    <h2>Firmware catalog</h2>
    <p>Admit an operator-supplied file with reviewed metadata. No vendor downloads or hardware operations occur here. The catalog stores reviewed metadata and private files for firmware planning.</p>
    <p>Metadata must use the firmware-catalog-1.0 schema. Record exact version, SHA-256, byte size, source and notices references, notice text, license, acquisition and release times, compatible models and control boards, transition requirements and verification policy. References identify private records and cannot contain URLs or credentials.</p>
    @if($errors->any())<div role="alert"><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
    @if(session('status'))<p role="status">{{ session('status') }}</p>@endif
    <form wire:submit="intake">
        <label for="catalog-file">Private artifact file, at most 12 MiB</label>
        <input id="catalog-file" type="file" wire:model="upload" required>
        @if($upload)<p role="status">Private file ready for review.</p>@endif
        <label for="catalog-metadata">Non-secret manifest JSON</label>
        <textarea id="catalog-metadata" wire:model="metadata" rows="18" style="width:100%;box-sizing:border-box" required></textarea>
        <label for="catalog-authorize"><input id="catalog-authorize" type="checkbox" wire:model="authorized"> I reviewed the source, exact version, compatibility, notices and declared SHA-256. I authorize the declared unsigned verification policy. This approval does not establish hardware support.</label>
        <button type="submit" wire:loading.attr="disabled">Review and admit private artifact</button>
    </form>
    <h3>Admitted manifests</h3>
    <div style="overflow-x:auto" tabindex="0" role="region" aria-label="Firmware catalog records"><table style="min-width:48rem">
        <caption>Immutable artifact identity and withdrawal state</caption>
        <thead><tr><th scope="col">Manifest ID</th><th scope="col">SHA-256</th><th scope="col">State</th><th scope="col">Admitted at</th></tr></thead>
        <tbody>@forelse($artifacts as $artifact)<tr><td>{{ $artifact->id }}</td><td style="overflow-wrap:anywhere">{{ $artifact->sha256 }}</td><td>{{ $artifact->revoked ? 'Revoked' : 'Admitted, verify before use' }}</td><td>{{ $artifact->created_at }}</td></tr>@empty<tr><td colspan="4">No admitted artifacts.</td></tr>@endforelse</tbody>
    </table></div>
    <label for="catalog-manifest">Exact manifest ID</label>
    <select id="catalog-manifest" wire:model="manifestId"><option value="">Select a manifest</option>@foreach($artifacts as $artifact)<option value="{{ $artifact->id }}">{{ $artifact->id }}{{ $artifact->revoked ? ' Revoked' : '' }}</option>@endforeach</select>
    <button wire:click="inspect" wire:loading.attr="disabled">Verify stored artifact and view revision</button>
    @if($verification !== '')<pre style="white-space:pre-wrap;overflow-wrap:anywhere">{{ $verification }}</pre>@endif
    <label for="catalog-profile">Profile version to copy</label>
    <select id="catalog-profile" wire:model="profileVersion"><option value="">Select a profile version</option>@foreach($versions as $version)<option value="{{ $version->id }}">{{ $version->name }} version {{ $version->version }}</option>@endforeach</select>
    <button wire:click="selectForProfile" wire:loading.attr="disabled">Publish profile version with this manifest</button>
    <p>Existing profile versions and transition plans retain their exact catalog revision. Admission and selection cannot bypass driver compatibility or target identity checks.</p>
    <label for="catalog-reason">Non-secret withdrawal reason</label>
    <input id="catalog-reason" type="text" wire:model="reason" maxlength="500">
    <button wire:click="revoke" wire:confirm="Revoke this artifact and block further use?" wire:loading.attr="disabled">Revoke artifact</button>
    <button wire:click="purge" wire:confirm="Remove private bytes for this revoked artifact? Catalog history will remain." wire:loading.attr="disabled">Remove revoked private bytes</button>
    <button wire:click="cleanupOrphans" wire:loading.attr="disabled">Clean up abandoned intake files older than one hour</button>
    <p wire:loading role="status">Processing catalog request...</p>
</div>
