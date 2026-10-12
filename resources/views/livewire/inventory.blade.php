<div>
    <x-feedback />
    <h2>Inventory</h2>
    @if(count($miners) === 0)<p>No miners recorded.</p>@endif
    @foreach($miners as $record)
        <p>{{ $record->id }}. {{ $record->model ?? 'Unknown model' }}</p>
    @endforeach
    @if(count($miners))
        <h3>Miner history</h3>
        <label for="history-miner">Miner to inspect</label>
        <select id="history-miner" wire:model.live="historyMiner">
            <option value="">Select a miner</option>
            @foreach($miners as $record)<option value="{{ $record->id }}">{{ $record->id }} {{ $record->model ?? 'Unknown model' }}</option>@endforeach
        </select>
        @foreach($conflicts as $conflict)<p role="alert">Unresolved identity {{ $conflict->outcome }}: {{ $conflict->reason }}</p>@endforeach
        @foreach($identifiers as $fact)
            <p>{{ str_replace('_', ' ', $fact['field']) }}: {{ $fact['value'] }}. {{ $fact['current'] ? 'Current observation' : 'Historical' }}. First seen {{ $fact['first_seen'] }}, last seen {{ $fact['last_seen'] }}. Latest accepted source {{ $fact['source'] }}. Confidence {{ $fact['confidence'] }}.</p>
        @endforeach
        @foreach($history as $entry)
            <article>
                <h4>Observed {{ $entry->observed_at }}</h4>
                <p>IP {{ $entry->ip_address }}. Chassis {{ $entry->chassis_id }}. Controller {{ $entry->controller_id }}. Slot {{ $entry->bench_slot_id ?? 'Unknown' }}.</p>
                <p>Model {{ $entry->model ?? 'Unknown' }}. MAC {{ $entry->mac_address ?? 'Unknown' }}. Serial {{ $entry->serial_number ?? 'Unknown' }}.</p>
                <p>Firmware {{ $entry->firmware_family ?? 'Unknown' }} {{ $entry->firmware_version ?? 'Unknown' }}. Board identifiers {{ $entry->board_identifiers === null ? 'Unknown' : (implode(', ', json_decode($entry->board_identifiers, true)) ?: 'None reported') }}.</p>
                <p>Source {{ $entry->source }}. Confidence {{ $entry->confidence }}. Parser {{ $entry->parser_version }}. Normalization {{ $entry->schema_version }}.</p>
                <p>Identity decision by {{ $entry->actor_name }} at {{ $entry->decided_at }}. {{ $entry->decision_reason }}</p>
                @if($entry->resolution_type)<p>Physical resolution: {{ $entry->resolution_type }}</p>@endif
            </article>
        @endforeach
        @if($historyMiner !== '')
            <h3>Chassis facts</h3>
            <button wire:click="loadFacts">Load chassis facts</button>
            @if($loadedChassis !== '' && $loadedFactMiner === $historyMiner)
                <p>Leave fields empty when unknown. Sticker rating belongs to this chassis.</p>
                <form wire:submit="saveFacts">
                    <label for="sticker-model">Sticker model</label><input id="sticker-model" wire:model="stickerModel" maxlength="255">
                    <label for="sticker-rating">Sticker rating in TH/s</label><input id="sticker-rating" type="number" step="0.000001" min="0" max="1000000" wire:model="stickerRating">
                    <label for="chassis-owner">Owner or customer</label><input id="chassis-owner" wire:model="owner" maxlength="255">
                    <label for="chassis-condition">Visual condition</label><input id="chassis-condition" wire:model="condition" maxlength="1000">
                    <label for="fact-reason">Evidence and correction reason</label><input id="fact-reason" wire:model="factReason" maxlength="1000" required>
                    <label><input type="checkbox" wire:model="physicalConfirmed"> I confirm these facts from the physical unit or owner record.</label>
                    <button type="submit">Record chassis facts</button>
                </form>
                @foreach($factHistory as $entry)
                    <article>
                        <h4>Chassis facts recorded {{ $entry->recorded_at }}</h4>
                        <p>{{ $entry->id === $factHistory->last()->id ? 'Current chassis facts' : 'Historical chassis facts' }}</p>
                        @foreach(json_decode($entry->facts, true) as $field => $value)<p>{{ ['sticker_model' => 'Sticker model', 'sticker_hashrate_ths' => 'Sticker rating in TH/s', 'owner' => 'Owner or customer', 'visual_condition' => 'Visual condition'][$field] }}: {{ $value ?? 'Unknown' }}</p>@endforeach
                        <p>Confirmed by {{ $entry->actor_name }}. {{ $entry->reason }}</p>
                    </article>
                @endforeach
            @endif
        @endif
    @endif
    <h3>Identity review</h3>
    <form wire:submit="review">
        <label for="identity-candidate">Discovery candidate</label>
        <select id="identity-candidate" wire:model="candidate" required>
            <option value="">Select a candidate</option>
            @foreach($candidates as $item)<option value="{{ $item->id }}">{{ $item->recorded_at }} {{ $item->address }}</option>@endforeach
        </select>
        <button type="submit">Review identity</button>
    </form>
    @if($decision)
        @if($observation)
            <p>Observed at {{ $observation->address }} on {{ $observation->recorded_at }}.</p>
            <dl>
                @foreach(json_decode($observation->observation, true) as $field => $value)
                    <dt>{{ str_replace('_', ' ', $field) }}</dt><dd>{{ is_array($value) ? json_encode($value, JSON_THROW_ON_ERROR) : ($value ?? 'Unknown') }}</dd>
                @endforeach
            </dl>
        @endif
        <p role="status">Identity {{ $decision->outcome }}. {{ $decision->reason }}</p>
        @if($decision->resolution_type)<p>Physical resolution: {{ $decision->resolution_type }}</p>@endif
        @if($decision->miner_id)<p>Miner {{ $decision->miner_id }}</p>@endif
        @if(in_array($decision->outcome, ['ambiguous', 'conflicting']))
            <p>This identity requires operator review before any miner operation.</p>
            <form wire:submit="resolve">
                <label for="identity-miner">Resolved miner</label>
                <select id="identity-miner" wire:model="miner">
                    <option value="">Create a new miner record</option>
                    @foreach($miners as $record)<option value="{{ $record->id }}">{{ $record->id }} {{ $record->model ?? 'Unknown model' }}</option>@endforeach
                </select>
                <label for="identity-resolution-type">Physical resolution</label>
                <select id="identity-resolution-type" wire:model="resolutionType" required>
                    <option value="">Select the physical resolution</option>
                    <option value="correction">Correct identity evidence for the same equipment</option>
                    <option value="replacement">Replace with a new controller</option>
                    <option value="transfer">Reinstall or transfer a retained controller</option>
                    <option value="separate">Separate physical miner</option>
                </select>
                <label for="identity-reason">Physical evidence and resolution reason</label>
                <input id="identity-reason" wire:model="reason" maxlength="1000" required>
                <button type="submit">Record identity resolution</button>
            </form>
        @endif
    @endif
</div>
