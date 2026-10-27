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
    <section aria-label="Bench assignment">
        <h3>Bench assignment</h3>
        <p>Review a discovery candidate below before assigning its miner. Assignment records physical placement only. IP remains a recorded location.</p>
        <form wire:submit="loadAssignment">
            <label for="assignment-slot">Slot to assign or remove</label>
            <select id="assignment-slot" wire:model="assignmentSlot" required>
                <option value="">Select a slot</option>
                @foreach($benchSlots as $slot)<option value="{{ $slot->id }}">{{ $slot->site_name }}. {{ $slot->name }}. {{ $slot->active_miner_id === null ? 'Empty' : 'Occupied' }}</option>@endforeach
            </select>
            <button type="submit">Load slot assignment</button>
        </form>
        @if($loadedAssignmentSlot !== '' && $loadedAssignmentSlot === $assignmentSlot)
            <p>{{ $loadedAssignmentMiner === null ? 'No miner assigned.' : 'Assigned miner '.$loadedAssignmentMiner.'.' }}</p>
            @can('operator-facts')
                <label for="assignment-reason">Physical placement or removal reason</label><input id="assignment-reason" wire:model="assignmentReason" maxlength="1000" required>
                @if($loadedAssignmentMiner !== null)
                    <button wire:click="unassignMiner" wire:loading.attr="disabled">Unassign miner</button>
                @elseif($decision && $intake && ! $intake['blocked'])
                    <p>Reviewed miner to assign: {{ $intake['miner_id'] }}. MAC {{ $intake['target']['mac_address'] }}.</p>
                    <button wire:click="assignMiner" wire:loading.attr="disabled">Assign reviewed miner</button>
                @else
                    <p>Review a current, conflict-free miner identity before assigning this empty slot.</p>
                @endif
            @endcan
            <h4>Association history</h4>
            @forelse($assignmentHistory as $association)
                <p>{{ $association->recorded_at }}. {{ $association->action }} miner {{ $association->miner_id }} by {{ $association->actor_name }}. {{ $association->reason }}</p>
            @empty<p>No association events recorded.</p>@endforelse
        @endif
    </section>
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
        <x-firmware-evidence :detection="$firmware" />
        <p role="status">Identity {{ $decision->outcome }}. {{ $decision->reason }}</p>
        @if($decision->resolution_type)<p>Physical resolution: {{ $decision->resolution_type }}</p>@endif
        @if($decision->miner_id)<p>Miner {{ $decision->miner_id }}</p>@endif
        @if($intake)
            @if($intake['target'])
                <section aria-label="Reviewed target">
                    <h3>Reviewed target</h3>
                    <dl>
                        @foreach(['mac_address' => 'MAC address', 'serial_number' => 'Serial number', 'controller_id' => 'Control board', 'model' => 'Model'] as $field => $label)
                            <dt>{{ $label }}</dt><dd>{{ $intake['target'][$field] ?? 'Unknown' }}</dd>
                        @endforeach
                        <dt>Verified sticker rating</dt>
                        <dd>{{ isset($intake['chassis_facts']['sticker_hashrate_ths']) ? $intake['chassis_facts']['sticker_hashrate_ths'].' TH/s' : 'Unknown' }}</dd>
                        <dt>Owner or customer</dt><dd>{{ $intake['chassis_facts']['owner'] ?? 'Unknown' }}</dd>
                    </dl>
                </section>
            @endif
            <section aria-label="Previous tests and intake warnings">
                <h3>Previous tests and intake warnings</h3>
                <p>{{ ['new_equipment' => 'New equipment', 'seen_before' => 'Seen before', 'same_device_retest' => 'Same-device retest', 'duplicate_active' => 'Duplicate active observation', 'probable_match' => 'Probable match', 'conflicting_identity' => 'Conflicting identity'][$intake['kind']] }}.</p>
                <p>Previous test attempts: {{ $intake['previous_count'] }}. Recorded results: {{ $intake['result_count'] }}.</p>
                @if($intake['latest'])
                    <p>Latest outcome {{ $intake['latest']['outcome'] ?? 'Not determined' }} at {{ $intake['latest']['date'] }}. Firmware {{ $intake['latest']['firmware_family'] ?? 'Unknown' }} {{ $intake['latest']['firmware_version'] ?? 'Unknown' }}. Safety {{ $intake['latest']['safety_state'] }}.</p>
                    <p>Historical workflow {{ $intake['latest']['id'] }}. <a href="/workflows?run={{ $intake['latest']['id'] }}">View workflow history</a>.</p>
                @endif
                @if($intake['blocked'])
                    <p role="alert">Resolve identity uncertainty or the existing workflow's target ownership before starting another attempt.</p>
                @else
                    <p>A new attempt preserves every earlier result. This installation uses replay evidence.</p>
                    <form wire:submit="startAttempt">
                        <label for="intake-slot">Assigned bench slot</label>
                        <select id="intake-slot" wire:model="workflowSlot" required>
                            <option value="">Select the assigned slot</option>
                            @foreach($benchSlots as $slot)
                                @if($slot->active_miner_id === $intake['miner_id'])<option value="{{ $slot->id }}">{{ $slot->site_name }}. {{ $slot->name }}</option>@endif
                            @endforeach
                        </select>
                        <label for="intake-profile">Test configuration profile version</label>
                        <select id="intake-profile" wire:model.live="workflowProfile" required>
                            <option value="">Select a profile version</option>
                            @foreach($profiles as $profile)<option value="{{ $profile->id }}">{{ $profile->name }} version {{ $profile->version }}</option>@endforeach
                        </select>
                        @if(count($profiles) === 0)<p role="alert">No supported test profiles are available. Ask an administrator to publish a profile with a supported timing policy.</p>@endif
                        @if($profilePlanError)<p role="alert">{{ $profilePlanError }}</p>@endif
                        @if($profilePlan)
                            <x-firmware-evidence :detection="$firmware" :planning="true" />
                            <section aria-label="Selected profile plan">
                                <h4>Selected profile plan</h4>
                                <p>Firmware transition is determined during firmware planning. Approved firmware catalog: {{ implode(', ', $profilePlan['firmware_catalog']) ?: 'None selected' }}.</p>
                                <p>Pool configuration:</p>
                                @forelse($profilePlan['pools'] as $pool)
                                    <p>{{ $pool['url'] }}. Worker template {{ $pool['worker_template'] }}.</p>
                                @empty
                                    <p>No pools configured.</p>
                                @endforelse
                                <p>Worker template: {{ $profilePlan['worker_template'] }}</p>
                                <p>No firmware setting changes configured.</p>
                                <p>Test duration: {{ $profilePlan['test_policy']['duration_seconds'] }} seconds.</p>
                                <p>Report template: {{ $profilePlan['report_template'] }}. Automatically print report: {{ $profilePlan['print_default'] ? 'Yes' : 'No' }}.</p>
                                <p>Final state: {{ $profilePlan['final_state'] }}.</p>
                            </section>
                            <button type="submit" wire:loading.attr="disabled">{{ $intake['previous_count'] > 0 ? 'Start a new retest' : 'Create test attempt' }}</button>
                        @else
                            <p>Select a valid profile version to review its plan before starting.</p>
                        @endif
                    </form>
                @endif
                @if($workflowId !== '')<p>New workflow {{ $workflowId }}. <a href="/workflows?run={{ $workflowId }}">View workflow progress</a>.</p>@endif
            </section>
        @endif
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
