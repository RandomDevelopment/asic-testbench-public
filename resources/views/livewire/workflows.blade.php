<div>
    <x-feedback />
    <h2>Workflows</h2>
    <p>Workflow stages and safety verification are recorded separately from the test result.</p>
    @if(count($runs) === 0)<p>No workflows recorded.</p>@endif
    <form wire:submit="loadRun">
        <label for="workflow-run">Workflow to inspect</label>
        <select id="workflow-run" wire:model="selectedRun" required>
            <option value="">Select a workflow</option>
            @foreach($runs as $previous)<option value="{{ $previous->id }}">{{ $previous->created_at }} {{ $previous->state }} {{ $previous->outcome ?? 'No result' }}</option>@endforeach
        </select>
        <button type="submit">View workflow</button>
    </form>
    @if($run)
        <section wire:poll.5s aria-label="Workflow progress">
            <h3>Current workflow</h3>
            @php($target = json_decode($run->target_snapshot, true))
            <p>Site {{ $targetSlot?->site_name ?? 'Unknown' }}. Bench slot {{ $targetSlot?->name ?? $run->slot_id }}.</p>
            <p>Miner {{ $run->miner_id }}. MAC {{ $target['identity']['mac_address'] }}. Serial {{ $target['identity']['serial_number'] ?? 'Unknown' }}. Model {{ $target['identity']['model'] ?? 'Unknown' }}. Recorded IP {{ $target['ip_address'] }}.</p>
            @if($run->safety_state === 'attention_required')<p role="alert">This miner's stopped state is unresolved. Check the identified miner and bench slot.</p>@endif
            <p id="workflow-safety">Safety {{ $run->safety_state }}. A frozen test result does not prove the miner stopped.</p>
            <p role="status">Stage {{ $run->state }}. Result {{ $run->outcome ?? 'Not determined' }}. Safety {{ $run->safety_state }}.</p>
            <p>Profile version {{ $run->profile_version_id }}. Started {{ $run->created_at }}.</p>
            @if($safety)
                <h3>Independent final safety</h3>
                <p>Verification {{ $safety->state }}. Attempts {{ $safety->attempts }}. Report and printer failures cannot cancel this work.</p>
                @foreach($safetyEvents as $safetyEvent)
                    @php($stop = app(\App\Application\TerminalSafety::class)->document($safetyEvent))
                    <details>
                        <summary>{{ $safetyEvent->recorded_at }}. {{ $safetyEvent->state }}. {{ $safetyEvent->reason }}.</summary>
                        <p>Evidence terminal-safety-events/{{ $safetyEvent->id }}. SHA-256 {{ $safetyEvent->content_hash }}.</p>
                        @if(isset($stop['reading']))
                            <p>{{ json_encode($stop['reading']['source_class'] ?? null) }} evidence. Observed {{ json_encode($stop['reading']['observed_at_ms'] ?? null) }}.</p>
                            <p>Hashrate {{ isset($stop['reading']['hashrate_ths']) ? json_encode($stop['reading']['hashrate_ths']) : 'Unavailable' }} TH/s. Power {{ isset($stop['reading']['power_w']) ? json_encode($stop['reading']['power_w']) : 'Unavailable' }} W. Fans {{ json_encode($stop['reading']['fan_rpm'] ?? null) }} RPM.</p>
                            <p>Measurement capabilities {{ json_encode($stop['reading']['capabilities'] ?? null) }}. An unsupported measurement does not prove zero.</p>
                        @endif
                    </details>
                @endforeach
                @if($safety->state === 'attention_required')
                    <p role="alert">Stopping is unverified. Check the miner identified above before moving it. An unknown mutation outcome must be reconciled before another write.</p>
                    <form wire:submit="retrySafety">
                        <label for="safety-reason">Reason for retrying safety verification</label>
                        <input id="safety-reason" wire:model="safetyReason" required maxlength="1000">
                        <button type="submit" wire:loading.attr="disabled">Retry safety verification</button>
                    </form>
                @endif
            @endif
            @if($run->outcome === null)<button wire:click="abortRun" wire:loading.attr="disabled">Abort workflow</button>@endif
            @if($timing)
                @php($interval = app(\App\Application\TimedTests::class)->document($timing)['state'])
                <h3>Continuous test interval</h3>
                <p>{{ $interval['status'] }}. Elapsed {{ $interval['elapsed_ms'] / 1000 }} seconds. Required {{ $interval['required_ms'] / 1000 }} seconds. Remaining {{ $interval['remaining_ms'] / 1000 }} seconds. Interruptions {{ $interval['interruptions'] }}.</p>
                <p>Time advances only with saved qualifying evidence. Completion of this interval does not declare PASS.</p>
            @endif
            <h3>Recent telemetry</h3>
            <p>Evaluation applies the test profile's requirements.</p>
            @foreach($samples as $sample)
                @php($measurement = $measurements[$sample->id])
                @if($measurement === null)
                    <p>Telemetry interpretation unavailable. Parser {{ $sample->parser_version }}. <a href="{{ route('workflow.sample.raw', ['workflow' => $run->id, 'sample' => $sample->id]) }}">Raw artifact {{ $sample->artifact_id }}</a>.</p>
                    @continue
                @endif
                <details id="sample-{{ $sample->id }}">
                    <summary>Captured {{ $measurement['collected_at_ms'] }}. Interpreted {{ $sample->recorded_at }}. Measurement fields {{ $measurement['complete'] ? 'Complete' : 'Incomplete' }}. {{ $sample->ordering }}.</summary>
                    @if(isset($measurement['target_identity']))
                        <p>Observed firmware {{ $measurement['target_identity']['firmware_family'] ?? 'Unavailable' }}. Version {{ $measurement['target_identity']['firmware_version'] ?? 'Unavailable' }}. Settings readback hash {{ $measurement['target_identity']['settings_hash'] ?? 'Unavailable' }}. Pool readback hash {{ $measurement['target_identity']['pools_hash'] ?? 'Unavailable' }}.</p>
                    @endif
                    <p>{{ $measurement['source_class'] }} replay. Agent {{ $measurement['agent_version'] }}.</p>
                    <p>Source time {{ $sample->source_at_ms }}. Collection time {{ $measurement['collected_at_ms'] }}. Parser {{ $sample->parser_version }}. <a href="{{ route('workflow.sample.raw', ['workflow' => $run->id, 'sample' => $sample->id]) }}">Raw artifact {{ $sample->artifact_id }}</a>. SHA-256 {{ $measurement['raw_sha256'] }}.</p>

                    @foreach($measurement['fields'] as $name => $field)<p>{{ $name }}: {{ $field['state'] }}. Value {{ json_encode($field['value']) }} {{ $field['unit'] }}.</p>@endforeach
                    @foreach($measurement['warnings'] as $warning)<p>{{ $warning }}</p>@endforeach
                    @foreach(($components[$sample->id] ?? collect()) as $interpretation)
                        @php($component = $componentDocuments[$interpretation->id])
                        <div id="components-{{ $interpretation->id }}">
                            <h4>Component evidence</h4>
                            @if($component === null)
                                <p>Component interpretation unavailable. Parser {{ $interpretation->parser_version }}. <a href="{{ route('workflow.sample.raw', ['workflow' => $run->id, 'sample' => $sample->id]) }}">Raw artifact {{ $sample->artifact_id }}</a>.</p>
                            @else
                            <p>Parser {{ $component['parser_version'] }}. Source {{ $component['raw_ref'] }}. SHA-256 {{ $component['raw_sha256'] }}.</p>
                            @foreach($component['groups'] as $group => $state)<p>Collection {{ $group }}: {{ $state }}.</p>@endforeach
                            @foreach($component['facts'] as $fact)<p>{{ $fact['component'] }}. {{ $fact['field'] }}: {{ $fact['state'] }}. Value {{ json_encode($fact['value']) }} {{ $fact['unit'] }}. Source path {{ $fact['path'] }}.</p>@endforeach
                            @foreach($component['warnings'] as $warning)<p>{{ $warning }}</p>@endforeach
                            <p>Location light {{ $component['location']['identify_light']['state'] }}. Value {{ json_encode($component['location']['identify_light']['value']) }}. This is separate from fault evidence.</p>
                            @foreach($component['location']['warnings'] as $warning)<p>Location warning {{ $warning }}.</p>@endforeach
                            @endif
                        </div>
                    @endforeach
                </details>
            @endforeach
            @if($evaluation)
                <h3>Saved evaluation</h3>
                <p>Evidence source: synthetic replay.</p>
                <p>Evaluator {{ $evaluation->evaluator_version }}. Profile {{ $evaluation->profile_version_id }}. Outcome {{ $evaluation->outcome ?? 'Not determined' }}. Input SHA-256 {{ $assessment['result']['input_sha256'] }}.</p>
                <h4>Frozen configuration readback</h4>
                @php($proof = $assessment['inputs']['configuration_proof'])
                <p>Configuration {{ $proof['verified'] ? 'Verified' : 'Unverified' }}. Reason {{ $proof['reason'] }}.</p>
                <p>Firmware {{ $proof['readback']['firmware_family'] ?? 'Unavailable' }}. Version {{ $proof['readback']['firmware_version'] ?? 'Unavailable' }}.</p>
                <p>Observed MAC {{ $proof['readback']['mac_address'] ?? 'Unavailable' }}. Serial {{ $proof['readback']['serial_number'] ?? 'Unavailable' }}. Model {{ $proof['readback']['model'] ?? 'Unavailable' }}.</p>
                <p>Settings readback hash {{ $proof['readback']['settings_hash'] ?? 'Unavailable' }}. Pool readback hash {{ $proof['readback']['pools_hash'] ?? 'Unavailable' }}.</p>
                @if(isset($proof['observation_id']))<p>Observation {{ $proof['observation_id'] }}. SHA-256 {{ $proof['observation_sha256'] }}.</p>@endif
                @if(isset($proof['conflicting_sample_id']))<p><a href="?run={{ $run->id }}&sample={{ $proof['conflicting_sample_id'] }}#sample-{{ $proof['conflicting_sample_id'] }}">Conflicting configuration sample</a>.</p>@endif
                <h4>Frozen evidence manifest</h4>
                @foreach($assessment['input_refs'] as $reference)
                    @php([$kind, $referenceId] = explode('/', $reference['ref'], 2))
                    @php($sampleId = $kind === 'telemetry-samples' ? $referenceId : ($evaluationSamples[$referenceId] ?? null))
                    <p><a href="?run={{ $run->id }}&sample={{ $sampleId }}{{ $kind === 'component-evidence' ? '#components-'.$referenceId : '' }}">{{ $reference['ref'] }}</a>. SHA-256 {{ $reference['sha256'] }}.</p>
                @endforeach
                <h4>Frozen measurement summaries</h4>
                @forelse($assessment['result']['summaries'] ?? [] as $name => $summary)
                    <p>{{ $name }}. Samples {{ $summary['count'] }}. Average {{ $summary['average'] ?? 'Unavailable' }}. Final {{ $summary['final'] ?? 'Unavailable' }}. Minimum {{ $summary['minimum'] ?? 'Unavailable' }}. Maximum {{ $summary['maximum'] ?? 'Unavailable' }}. Standard deviation {{ $summary['standard_deviation'] ?? 'Unavailable' }}. Time within threshold {{ $summary['within_threshold_ms'] === null ? 'Unavailable' : $summary['within_threshold_ms'].' milliseconds' }}.</p>
                @empty
                    <p>Measurement summaries unavailable for this saved evaluation.</p>
                @endforelse
                @foreach($assessment['result']['faults'] as $fault)
                    <p>{{ $fault['explanation'] ?? $fault['code'] }} @if(($fault['observed'] ?? null) !== null)Observed {{ json_encode($fault['observed']) }}. Expected {{ json_encode($fault['expected']) }}.@endif {{ $fault['code'] }}. {{ $fault['severity'] }}. {{ $fault['component'] }}. {{ $fault['classification'] }}. {{ $fault['terminal'] ? 'Terminal' : 'Non-terminal' }}.
                        @if(isset($fault['source']['component_id']))<a href="?run={{ $run->id }}&sample={{ $fault['source']['sample_id'] }}#components-{{ $fault['source']['component_id'] }}">Source evidence</a>. {{ $fault['source']['path'] }}@endif
                    </p>
                @endforeach
            @endif
            @if($firmwareUnavailable)
                <h3>Firmware transition history</h3>
                <p role="alert">Firmware evidence is unavailable or failed integrity verification. Review the retained records before another operation.</p>
            @elseif(($firmware['attempts'] ?? []) !== [])
                <h3>Firmware transition history</h3>
                <p><a href="{{ route('workflow.firmware.diagnostics', ['workflow' => $run->id]) }}">Download safe firmware diagnostics</a></p>
                @foreach($firmware['attempts'] as $attempt)
                    <details>
                        <summary>Manifest {{ $attempt['manifest_id'] }}. Original attempt {{ $attempt['state'] }}. {{ $attempt['code'] ?? 'No failure recorded' }}.</summary>
                        <p>Destination {{ $attempt['destination']['version'] ?? 'Unavailable' }}. SHA-256 {{ $attempt['destination']['sha256'] ?? 'Unavailable' }}.</p>
                        <ol>
                            @foreach($attempt['events'] as $event)
                                <li>{{ $event['recorded_at'] }}. {{ $event['phase'] }}. SHA-256 {{ $event['sha256'] }}.
                                    @if(isset($event['document']['classification'])){{ $event['document']['classification'] }}.@endif
                                    @if(isset($event['document']['stage'])){{ $event['document']['stage'] }}.@endif
                                    @if(isset($event['document']['state'])){{ $event['document']['state'] }}.@endif
                                </li>
                            @endforeach
                        </ol>
                    </details>
                @endforeach
            @endif
            <h3>Workflow timeline</h3>
            <ol>
                @foreach($events as $event)
                    <li>{{ $event->recorded_at }}. {{ $event->from_state }} to {{ $event->to_state }}. {{ $event->accepted ? 'Recorded' : 'Rejected' }}. {{ $event->reason }}. {{ $event->actor_id === null ? 'Application job' : 'Operator '.$event->actor_id }}.
                        @foreach(json_decode($event->evidence, true) as $artifact)<p>Evidence {{ $artifact['ref'] }}. SHA-256 {{ $artifact['sha256'] }}.</p>@endforeach
                    </li>
                @endforeach
            </ol>
            <h3>Scheduled actions</h3>
            @foreach($actions as $action)
                <p>{{ $action->operation }}. {{ $action->state }}. Attempts {{ $action->attempts }}. Due {{ $action->due_at }}. Deadline {{ $action->expires_at }}.</p>
                @if(in_array($action->id, $cancellations, true))<p>Cancellation requested. Waiting for this action to finish.</p>@endif
                @if($action->state === 'unknown')<p>This action has an unknown outcome. It requires reconciliation before another write.</p>@endif
            @endforeach
            <form wire:submit="cancelAction">
                <label for="workflow-action">Action to cancel</label>
                <select id="workflow-action" wire:model="selectedAction" required>
                    <option value="">Select a pending or running action</option>
                    @foreach($actions as $action)
                        @if(in_array($action->state, ['pending', 'running']))<option value="{{ $action->id }}">{{ $action->operation }} {{ $action->state }}</option>@endif
                    @endforeach
                </select>
                <button type="submit">Cancel action</button>
            </form>
        </section>
    @endif
</div>
