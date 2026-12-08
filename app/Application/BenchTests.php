<?php

namespace App\Application;

use App\Domain\BenchTimeline;
use App\Domain\BenchTiming;
use App\Domain\CanonicalJson;
use App\Domain\LeaseFailure;
use App\Domain\ObservationText;
use App\Infrastructure\MinerAgent\S21Observation;
use App\Infrastructure\MinerAgent\VnishBench;
use App\Infrastructure\MinerAgent\VnishReadback;
use App\Jobs\AdvanceBenchTest;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use stdClass;
use Throwable;

class BenchTests
{
    private const WRITES = ['pools', 'sensors', 'restart', 'reboot', 'resume', 'pause'];

    public function __construct(private VnishBenchAgent $agent, private WorkflowLeases $leases) {}

    /** @param array{owner:string,rating:string,minutes:int,keep_running:?bool,authorized:bool} $input
     * @param  array<string,mixed>|null  $preview
     * @param  array{address:string,mac:?string,serial:?string}|null  $selection
     */
    public function start(User $actor, string $address, string $slot, array $input, ?array $preview, ?array $selection = null, ?string $expectedSite = null): string
    {
        Gate::forUser($actor)->authorize('workflow-approval');
        $id = (string) Str::ulid();
        $this->agent->event('Start clicked', $id, ['operator_id' => $actor->getKey()]);
        try {
            Validator::make($input + ['address' => $address, 'slot' => $slot], [
                'address' => 'required|ipv4', 'slot' => 'required|ulid', 'minutes' => 'required|integer|min:30|max:1440',
                'rating' => 'nullable|numeric|min:0.01|max:10000', 'keep_running' => 'nullable|boolean',
                'owner' => ['nullable', 'string', 'max:80', 'regex:/^[\pL\pN ._()-]+$/uD'],
            ])->validate();

            DB::transaction(function () use ($actor, $id, $address, $slot, $input, $preview, $selection, $expectedSite): void {
                $this->lockRegistry();
                app(Maintenance::class)->assertAvailable();
                $this->admit($address);
                $control = app(OperatorSetup::class)->control()->first();
                $site = app(OperatorSetup::class)->site($control);
                if ($expectedSite !== null && $expectedSite !== $site?->id) {
                    throw ValidationException::withMessages(['slot' => 'The active site changed. Reload Bench before starting.']);
                }
                if ($site === null || ! DB::table('bench_slots')->where(['site_id' => $site->id, 'id' => $slot])->exists()) {
                    throw ValidationException::withMessages(['slot' => 'Choose a configured physical bench slot.']);
                }
                $discovered = app(BenchDiscovery::class)->currentSelection($control, $address, $selection);
                if ($selection !== null && $discovered === null) {
                    throw ValidationException::withMessages(['address' => 'Discovery results changed. Choose the miner again or enter its address manually.']);
                }
                if (! $input['authorized'] && ! $this->matchesSlot($discovered, $slot)) {
                    throw ValidationException::withMessages(['authorized' => 'Confirm you have identified the miner in the selected slot.']);
                }
                if ($this->leases->liveConflicts([$slot], [])->exists() || $this->leases->incompleteRuns([], [$slot])->exists() ||
                    DB::table('observation_runs')->where('address', $address)->whereIn('state', ['active', 'safety_attention'])->exists()) {
                    throw ValidationException::withMessages(['slot' => 'A run already owns this slot or miner address. Resolve it before starting another.']);
                }
                $expected = $preview['address'] ?? null;
                if ($preview !== null && $expected !== $address) {
                    throw ValidationException::withMessages(['address' => 'The address changed after reading saved details. Clear or reload the details before Start.']);
                }

                $profile = $site->profile_version_id;
                DB::table('observation_runs')->insert(['id' => $id, 'user_id' => $actor->getKey(), 'mode' => 'live', 'address' => $address,
                    'bench_slot_id' => $slot, 'bench_profile_id' => $profile, 'state' => 'active', 'stage' => 'identify',
                    'started_at' => now(), 'due_at' => now(), 'duration_seconds' => $input['minutes'] * 60,
                    'bench_context' => CanonicalJson::encode(['owner' => $input['owner'] === '' ? null : trim($input['owner']),
                        'rating' => $input['rating'] === '' ? null : (float) $input['rating'], 'keep_running' => $input['keep_running'] ?? (bool) $site->keep_mining_default,
                        'timezone' => $site->timezone, 'protocol' => BenchTiming::VERSION, 'preview' => $preview,
                        'discovered_identity' => $discovered === null ? null : ['mac' => $discovered['mac'] ?? null, 'serial' => $discovered['serial'] ?? null]]),
                    'bench_progress' => CanonicalJson::encode(BenchTimeline::advance(['identity_reads' => 0], 'identify', now()->getTimestampMs()))]);
            });
        } catch (Throwable $failure) {
            $this->agent->event('Start refused', $id, ['error_type' => $failure::class]);
            throw $failure;
        }

        $this->agent->event('test scheduled', $id, ['slot' => $slot, 'duration_seconds' => $input['minutes'] * 60]);
        if (config('queue.default') !== 'sync') {
            AdvanceBenchTest::dispatch($id);
        }

        return $id;
    }

    /** @param array<string,mixed>|null $discovered */
    public function matchesSlot(?array $discovered, string $slot): bool
    {
        if ($discovered === null || (! isset($discovered['mac']) && ! isset($discovered['serial']))) {
            return false;
        }

        $slotRecord = DB::table('bench_slots')->where('id', $slot)->first();
        if ($slotRecord === null || $slotRecord->bench_placement_run_id === null) {
            return false;
        }

        $atSlot = $this->verifiedRuns()->where(['id' => $slotRecord->bench_placement_run_id, 'bench_slot_id' => $slot])->first();
        $latest = $this->latestPlacementEvidence($slot);
        if ($atSlot === null || $latest === null || $latest->verified_mac !== $atSlot->mac || $latest->verified_serial !== $atSlot->serial
            || ! $this->matchesDiscovered(['mac' => $atSlot->mac, 'serial' => $atSlot->serial], $discovered)) {
            return false;
        }
        try {
            $this->verifyRegistry($atSlot, $slotRecord);
        } catch (LeaseFailure) {
            return false;
        }

        return true;
    }

    /** @param array<string,mixed> $identity */
    private function recordVerifiedPlacement(stdClass $run, array $identity): void
    {
        // The caller holds the registry lock across the read and update.
        $runs = DB::table('observation_runs');
        $sequence = (int) (clone $runs)->max('bench_verification_sequence') + 1;
        $runs->where('id', $run->id)->update([
            'bench_verification_sequence' => $sequence, 'verified_mac' => $identity['mac'], 'verified_serial' => $identity['serial'],
        ]);
        $previous = DB::table('observation_runs')->select('id')->where(function ($query) use ($run, $identity): void {
            $query->where(function ($sameSlot) use ($run, $identity): void {
                $sameSlot->where('bench_slot_id', $run->bench_slot_id)
                    ->whereRaw('NOT (mac <=> ? AND serial <=> ?)', [$identity['mac'], $identity['serial']]);
            })->orWhere(function ($otherSlot) use ($run, $identity): void {
                $otherSlot->where('bench_slot_id', '!=', $run->bench_slot_id)->where(function ($target) use ($identity): void {
                    $target->whereRaw('mac = ?', [$identity['mac']]);
                    if ($identity['serial'] !== null) {
                        $target->orWhere('serial', $identity['serial']);
                    }
                });
            });
        });
        $cleared = DB::table('bench_slots')->whereIn('bench_placement_run_id', $previous)
            ->update(['bench_placement_run_id' => null, 'updated_at' => now()]);
        if ($cleared !== 0) {
            DB::afterCommit(fn () => $this->agent->event('conflicting slot placements cleared', $run->id, ['count' => $cleared]));
        }
    }

    public function latestVerifiedRun(string $slot): ?stdClass
    {
        $latest = $this->latestPlacementEvidence($slot);

        return $latest?->mac === null ? null : $latest;
    }

    private function latestPlacementEvidence(string $slot): ?stdClass
    {
        $runs = $this->verifiedRuns();
        $latest = (clone $runs)->where('bench_slot_id', $slot)->first(['id', 'mac', 'serial', 'verified_mac', 'verified_serial']);
        if ($latest === null) {
            return null;
        }
        $latestSlot = $runs->where(function ($target) use ($latest): void {
            $target->whereRaw('verified_mac = ?', [$latest->verified_mac]);
            if ($latest->verified_serial !== null) {
                $target->orWhere('verified_serial', $latest->verified_serial);
            }
        })->value('bench_slot_id');

        return $latestSlot === $slot ? $latest : null;
    }

    private function verifiedRuns(): Builder
    {
        return DB::table('observation_runs')->where('mode', 'live')->whereNotNull('bench_verification_sequence')
            ->latest('bench_verification_sequence');
    }

    /** @param array<string,mixed> $discovered */
    public function discoveredRating(array $discovered): ?float
    {
        if (! isset($discovered['mac'], $discovered['serial'])) {
            return null;
        }

        foreach (DB::table('observation_runs')->where([
            'mode' => 'live', 'state' => 'complete', 'mac' => strtolower($discovered['mac']), 'serial' => strtoupper($discovered['serial']),
        ])->whereNotNull('report')->orderByDesc('id')->limit(20)->pluck('bench_context') as $retained) {
            $rating = CanonicalJson::decode($retained)['rating'] ?? null;
            if ($rating !== null) {
                return round((float) $rating, 2);
            }
        }

        return null;
    }

    /** @param array<string,mixed> $identity
     * @param  array<string,mixed>  $discovered
     */
    private function matchesDiscovered(array $identity, array $discovered): bool
    {
        foreach (['mac', 'serial'] as $field) {
            if (isset($discovered[$field]) && (! isset($identity[$field]) || strcasecmp($discovered[$field], $identity[$field]) !== 0)) {
                return false;
            }
        }

        return true;
    }

    /** @param array<string,mixed>|null $discovered
     * @return array<string,mixed>
     */
    public function recall(User $actor, string $address, bool $authorized, ?array $discovered = null): array
    {
        Gate::forUser($actor)->authorize('workflow-approval');
        if (! $authorized) {
            throw ValidationException::withMessages(['authorized' => 'Confirm you have identified this physical miner first.']);
        }
        $this->admit($address);
        $id = (string) Str::ulid();
        $this->agent->event('Read saved details clicked', $id, ['operator_id' => $actor->getKey(), 'address' => $address]);
        try {
            $identity = $this->agent->exchange($id, ['operation' => 'identify', 'address' => $address])['identity'];
        } catch (Throwable $failure) {
            if ($failure->getMessage() === 'auth_failed') {
                throw ValidationException::withMessages(['address' => 'Miner authentication failed. Check the configured firmware credentials.']);
            }
            throw $failure;
        }
        if ($discovered !== null && ! $this->matchesDiscovered($identity, $discovered)) {
            $this->agent->event('saved details refused', $id, ['error_code' => 'identity_changed']);
            throw ValidationException::withMessages(['address' => 'The miner identity changed. Choose the miner again before reading saved details.']);
        }
        if (! ($identity['supported'] ?? false)) {
            return ['identity' => $identity, 'owner' => null, 'rating' => null];
        }

        return ['identity' => $identity, ...$this->history($identity)];
    }

    public function abort(User $actor, string $id): void
    {
        Gate::forUser($actor)->authorize('workflow-approval');
        DB::transaction(function () use ($actor, $id): void {
            $run = DB::table('observation_runs')->where('id', $id)->whereNotNull('bench_slot_id')->lockForUpdate()->first();
            abort_unless($run !== null, 404);
            if ($run->state !== 'active' || $run->report !== null || in_array($run->stage, ['pause', 'verify_stop'], true)) {
                return;
            }
            $p = CanonicalJson::decode($run->bench_progress);
            $p['abort'] = true;
            $this->save($run, $run->stage, $p, $run->step_token === null ? now()->toDateTimeString() : $run->due_at, $run->step_token);
            $this->agent->event('Abort clicked', $id, ['operator_id' => $actor->getKey()]);
        });
    }

    public function requestStopVerification(User $actor, string $id): void
    {
        Gate::forUser($actor)->authorize('workflow-approval');
        DB::transaction(function () use ($actor, $id): void {
            $this->lockRegistry();
            app(Maintenance::class)->assertAvailable();
            $run = DB::table('observation_runs')->where('id', $id)->whereNotNull('bench_slot_id')->lockForUpdate()->first();
            abort_unless($run !== null, 404);
            if ($run->state !== 'safety_attention') {
                return;
            }
            $p = CanonicalJson::decode($run->bench_progress);
            $p['stop_deadline'] = now()->timestamp + 120;
            $p['stop_verification_only'] = true;
            DB::table('observation_runs')->where('id', $id)->update(['state' => 'active', 'ended_at' => null]);
            $this->save($run, 'verify_stop', $p);
            $this->agent->event('Stop verification clicked', $id, ['operator_id' => $actor->getKey()]);
        });
    }

    public function enqueue(): void
    {
        foreach (DB::table('observation_runs')->whereNotNull('bench_slot_id')->where('state', 'active')
            ->where(fn ($q) => $q->where('due_at', '<=', now())->orWhereIn('bench_claim_id',
                DB::table('workflow_lease_claims')->where('expires_at', '<=', now()->addSeconds(40))->select('id')))
            ->orderBy('due_at')->pluck('id') as $id) {
            AdvanceBenchTest::dispatch($id);
        }
    }

    public function advance(string $id): void
    {
        $claim = DB::transaction(function () use ($id): ?array {
            $this->lockRegistry();
            $run = DB::table('observation_runs')->where('id', $id)->lockForUpdate()->first();
            if ($run === null || $run->bench_slot_id === null || $run->state !== 'active') {
                return null;
            }
            $p = CanonicalJson::decode($run->bench_progress);
            $context = CanonicalJson::decode($run->bench_context);
            $due = Carbon::parse($run->due_at)->lessThanOrEqualTo(now());
            if ($run->step_token !== null) {
                if ($due) {
                    $this->failure($run, $p, $context, 'interrupted_step');
                }

                return null;
            }
            if ($due && ($p['abort'] ?? false) && ! isset($p['outcome'])) {
                $this->terminal($run, $p, $context, 'ABORTED', 'Operator stopped the test.');

                return null;
            }
            if ($due && $run->stage === 'firmware_preflight') {
                $this->failure($run, BenchTimeline::advance($p, $run->stage, now()->getTimestampMs(), true), $context, 'firmware_install_unavailable');

                return null;
            }
            $command = ['operation' => $run->stage, 'address' => $run->address];
            if ($run->mac !== null) {
                try {
                    $lease = $this->ensureLease($run);
                } catch (Throwable) {
                    if ($due || $run->bench_claim_id !== null) {
                        $this->failure($run, $p, $context, 'lease_or_identity_lost');
                    }

                    return null;
                }
                $command += ['identity' => $context['identity'], 'slot' => $run->bench_slot_id,
                    'actor' => $run->user_id, 'mac_fence' => $lease['mac_fence'], 'slot_fence' => $lease['slot_fence'],
                    'pools' => in_array($run->stage, ['pause', 'verify_stop'], true) ? [] : ($context['pools'] ?? []),
                    'misc_digest' => $p['misc_digest'] ?? null, 'resume_at' => $p['resume_at'] ?? null];
            }
            if (! $due) {
                return null;
            }
            $command['operation'] = match ($run->stage) {
                'warm_up', 'measuring', 'verify_stop' => 'sample',
                'verify_preparation' => 'prepared',
                default => $run->stage,
            };
            if ($run->stage === 'resume') {
                $p['resume_at'] = now()->timestamp;
            }
            $command['deadline_ms'] = (int) floor(microtime(true) * 1000) + 25000;
            $token = (string) Str::uuid();
            $this->save($run, $run->stage, $p, now()->addSeconds(38)->toDateTimeString(), $token);
            $this->agent->event(in_array($run->stage, self::WRITES, true) ? 'mutation intent persisted' : 'step claimed', $id,
                ['stage' => $run->stage, 'attempt' => $token] + array_intersect_key($command, array_flip(['mac_fence', 'slot_fence'])));

            return ['command' => $command, 'token' => $token];
        });
        if ($claim === null) {
            return;
        }

        $result = null;
        $error = null;
        try {
            $result = $this->agent->exchange($id, $claim['command']);
        } catch (Throwable $failure) {
            $code = $failure->getMessage();
            $error = preg_match('/^[a-z_]{1,48}$/D', $code) ? $code : 'miner_unavailable';
        }

        DB::transaction(function () use ($id, $claim, $result, $error): void {
            $this->lockRegistry();
            $run = DB::table('observation_runs')->where('id', $id)->lockForUpdate()->first();
            if ($run === null || $run->state !== 'active' || $run->step_token !== $claim['token']) {
                return;
            }
            $p = CanonicalJson::decode($run->bench_progress);
            $context = CanonicalJson::decode($run->bench_context);
            $this->agent->event('step result', $id, ['stage' => $run->stage, 'attempt' => $claim['token'], 'error_code' => $error]);
            if ($run->stage === 'identify') {
                $this->identify($run, $p, $context, $result['identity'] ?? null, $error);
            } elseif (($p['abort'] ?? false) && ! isset($p['outcome'])) {
                $this->terminal($run, $p, $context, 'ABORTED', 'Operator stopped the test.');
            } elseif ($error !== null) {
                $this->failure($run, $p, $context, $error);
            } else {
                $this->transition($run, $p, $context, $result);
            }
        });
    }

    /** @param array<string,mixed> $p
     * @param  array<string,mixed>  $context
     * @param  array<string,mixed>|null  $identity
     */
    private function identify(stdClass $run, array $p, array $context, ?array $identity, ?string $error): void
    {
        $p['identity_reads']++;
        if ($error !== null && ($identity !== null || ! in_array($error, ['unreachable', 'miner_unavailable'], true) || $p['identity_reads'] >= 3)) {
            $this->failure($run, $p, $context, $error);

            return;
        }
        if ($identity !== null && empty($identity['family'])) {
            $this->failure($run, $p, $context, 'unknown_firmware');

            return;
        }
        if ($identity !== null && (! $this->matchesDiscovered($identity, $context['discovered_identity'] ?? []) ||
            (isset($context['preview']) && CanonicalJson::encode($identity) !== CanonicalJson::encode($context['preview'])) ||
            (isset($p['first_identity']) && CanonicalJson::encode($p['first_identity']) !== CanonicalJson::encode($identity)))) {
            $this->failure($run, $p, $context, 'identity_changed');

            return;
        }
        $stockCandidate = ($identity['family'] ?? null) === 'AntMiner Stock' && in_array($identity['model'] ?? null, ['s21', 's19jpro'], true);
        if ($identity !== null && ! ($identity['supported'] ?? false) && ! $stockCandidate) {
            $p['installed'] = $identity;
            $p['error_code'] = isset($identity['label']) && ! isset($identity['model']) ? 'unsupported_model' : 'unsupported_firmware';
            $p['identity_confirmations'] = 1;
            $p['identity_required'] = 1;
            $this->terminal($run, $p, $context, 'UNSUPPORTED', 'Detected '.BenchTimeline::detected($identity).'. Use a supported Antminer S21 or S19j Pro with MegaMiner VNish.');

            return;
        }
        if ($identity !== null && isset($p['first_identity'])) {
            $p['identity_confirmations'] = 2;
            if ($stockCandidate) {
                $this->recordVerifiedPlacement($run, [
                    'mac' => VnishReadback::mac($identity['mac'] ?? null),
                    'serial' => VnishReadback::serial($identity['serial'] ?? null),
                ]);
                $p['installed'] = $identity;
                unset($p['first_identity']);
                if ($p['abort'] ?? false) {
                    $this->terminal($run, $p, $context, 'ABORTED', 'Operator stopped the test.');
                } else {
                    $this->save($run, 'firmware_preflight', $p);
                }

                return;
            }
            $pools = $this->profilePools($run, $identity['mac']);
            $context['identity'] = $identity;
            $context['pools'] = $pools;
            $context['owner'] ??= $this->history($identity)['owner'];
            $context['rating'] ??= $this->history($identity)['rating'];
            unset($context['preview'], $p['first_identity']);
            try {
                DB::transaction(function () use ($run, $identity, $context): void {
                    DB::table('observation_runs')->where('id', $run->id)->update([
                        'mac' => $identity['mac'], 'serial' => $identity['serial'], 'bench_context' => CanonicalJson::encode($context),
                    ]);
                    $actor = User::query()->findOrFail($run->user_id);
                    $lease = $this->leases->acquire($actor, null, $run->bench_slot_id, $identity['mac'], $run->id, 120);
                    DB::table('observation_runs')->where('id', $run->id)->update(['bench_claim_id' => $lease['id']]);
                    $this->recordVerifiedPlacement($run, $identity);
                    $run->bench_claim_id = $lease['id'];
                });
                $run->mac = $identity['mac'];
            } catch (Throwable $failure) {
                $this->agent->event('identity refused', $run->id, ['error_type' => $failure::class]);
                $this->terminal($run, $p, $context, 'BLOCKED', 'This miner or slot conflicts with current or retained identity.');

                return;
            }
            $this->agent->event('identity verified and leased', $run->id, ['mac' => $identity['mac'], 'model' => $identity['model'],
                'firmware_version' => $identity['version'], 'control_board' => $identity['board']]);
            if (($p['abort'] ?? false) || $pools === []) {
                $this->terminal($run, $p, $context, ($p['abort'] ?? false) ? 'ABORTED' : 'BLOCKED',
                    ($p['abort'] ?? false) ? 'Operator stopped the test.' : 'Select a MegaMiner profile with three configured pools.');
            } else {
                $this->save($run, 'pools', $p);
            }

            return;
        }
        if ($p['identity_reads'] >= 3) {
            $this->failure($run, $p, $context, 'identity_unverified');

            return;
        }
        if ($identity !== null) {
            $p['first_identity'] = $identity;
            $p['identity_confirmations'] = 1;
        }
        $this->save($run, 'identify', $p, now()->addSeconds(15)->toDateTimeString());
    }

    /** @param array<string,mixed> $p
     * @param  array<string,mixed>  $context
     * @param  array<string,mixed>  $result
     */
    private function transition(stdClass $run, array $p, array $context, array $result): void
    {
        switch ($run->stage) {
            case 'pools':
                $p['apply'] = $result['apply'];
                $this->save($run, 'sensors', $p);
                break;
            case 'sensors':
                $p['misc_digest'] = $result['misc_digest'];
                $apply = ($p['apply'] === 'reboot' || $result['apply'] === 'reboot') ? 'reboot' : ($result['apply'] ?? $p['apply']);
                $this->save($run, $apply ?? 'verify_preparation', $p);
                break;
            case 'restart':
            case 'reboot':
                $p['verify_until'] = now()->timestamp + 180;
                $this->save($run, 'verify_preparation', $p, now()->addSeconds(10)->toDateTimeString());
                break;
            case 'verify_preparation':
                unset($p['verify_until']);
                $this->save($run, 'resume', $p);
                break;
            case 'resume':
                $p['startup_deadline'] = now()->timestamp + BenchTiming::STARTUP_LIMIT;
                if (($result['sample']['faults'] ?? []) !== []) {
                    $p = BenchTimeline::advance($p, 'warm_up', now()->getTimestampMs(), true);
                    $this->observe((object) array_replace((array) $run, ['stage' => 'warm_up']), $p, $context, $result['sample']);
                } else {
                    $this->save($run, 'warm_up', $p);
                }
                break;
            case 'warm_up':
            case 'measuring':
                $this->observe($run, $p, $context, $result['sample']);
                break;
            case 'pause':
            case 'verify_stop':
                $sample = $result['sample'];
                $this->recordSample($run, $sample, 'closeout');
                if (VnishBench::stopped($sample)) {
                    $this->complete($run, $p, $context, 'verified_stopped');
                } elseif ($run->stage === 'verify_stop' && ($p['confirm_pause_effect'] ?? false) && ! ($p['stop_verification_only'] ?? false) &&
                    BenchTiming::hashing($sample) && now()->timestamp < $p['stop_deadline']) {
                    $p = BenchTimeline::finish($p, 'Failed', now()->getTimestampMs());
                    unset($p['confirm_pause_effect']);
                    $p['pause_reconciled'] = true;
                    $this->save($run, 'pause', $p);
                } else {
                    $this->awaitCloseout($run, $p, $context);
                }
                break;
        }
    }

    /** @param array<string,mixed> $p
     * @param  array<string,mixed>  $context
     * @param  array<string,mixed>  $sample
     */
    private function observe(stdClass $run, array $p, array $context, array $sample): void
    {
        $at = now()->timestamp;
        $phase = $run->stage;
        $clock = BenchTiming::clocks($at, $sample);
        $previous = $p['last_clock'] ?? null;
        $p['last_clock'] = $clock;
        $p['last_sample_id'] = $this->recordSample($run, $sample, $phase);
        if ($sample['faults'] !== []) {
            $p['critical_fault'] = true;
            $p['errors'] = array_values(array_unique(array_merge($p['errors'] ?? [], $sample['faults'])));
            $this->terminal($run, $p, $context, 'FAIL', 'The miner reported a critical or protection fault.');

            return;
        }
        if ($phase === 'warm_up') {
            if ($at >= $p['startup_deadline']) {
                $this->terminal($run, $p, $context, 'BLOCKED', 'The miner did not stabilize within 20 minutes.');

                return;
            }
            if (! BenchTiming::hashing($sample)) {
                unset($p['warm_start'], $p['ready_at']);
                $p['warm_seconds'] = 0;
            } else {
                if ($previous === null || ! BenchTiming::continuous($previous, $clock, 75)) {
                    $p['warm_start'] = $clock;
                    unset($p['ready_at']);
                }
                $p['warm_start'] ??= $clock;
                $p['warm_seconds'] = min(BenchTiming::elapsed($p['warm_start'], $clock), BenchTiming::WARMUP);
                if ($p['warm_seconds'] >= BenchTiming::WARMUP && BenchTiming::ready($sample)) {
                    $p['ready_at'] ??= $at;
                    $run->stage = $at - $p['ready_at'] >= BenchTiming::READY_CADENCE ? 'measuring' : 'warm_up';
                } else {
                    unset($p['ready_at']);
                }
            }
            if ($run->stage === 'warm_up') {
                $this->save($run, 'warm_up', $p, Carbon::createFromTimestampUTC(min($p['startup_deadline'], $at + BenchTiming::READY_CADENCE))->toDateTimeString());

                return;
            }
            $p['measured_start'] = $clock;
            $p = BenchTimeline::advance($p, 'measuring', now()->getTimestampMs(), true);
            $previous = null;
        }
        $failures = BenchTiming::failures($sample, isset($context['rating']) ? (float) $context['rating'] : null);
        $p['errors'] = array_values(array_unique(array_merge($p['errors'] ?? [], $failures)));
        $p['low_samples'] = ($p['low_samples'] ?? 0) + (int) in_array('Hashrate below 90% of sticker rating', $failures, true);
        $p['measured_samples'] = ($p['measured_samples'] ?? 0) + 1;
        if ($previous !== null && (! BenchTiming::miningClock($sample) || ! BenchTiming::continuous($previous, $clock, 210))) {
            $this->terminal($run, $p, $context, 'BLOCKED', 'Continuous mining or clock evidence was interrupted.');

            return;
        }
        $p['elapsed'] = BenchTiming::elapsed($p['measured_start'], $clock);
        if ($p['elapsed'] >= $run->duration_seconds) {
            $outcome = $p['errors'] !== [] ? 'FAIL' : ($context['rating'] === null ? 'UNRATED' : 'PASS');
            $reason = match ($outcome) {
                'PASS' => 'The miner completed the full interval and met its sticker rating threshold.',
                'UNRATED' => 'The miner completed the full interval. Enter a sticker rating to test against it.',
                default => implode('; ', $p['errors']),
            };
            $this->terminal($run, $p, $context, $outcome, $reason);

            return;
        }
        $end = $p['measured_start']['at'] + $run->duration_seconds;
        if ($at >= $end + BenchTiming::CLOCK_GRACE) {
            $this->terminal($run, $p, $context, 'BLOCKED', 'The miner clocks did not verify the full test duration.');

            return;
        }
        $next = $at < $end ? min($end, $at + BenchTiming::SAMPLE_CADENCE) : min($end + BenchTiming::CLOCK_GRACE, $at + 15);
        $this->save($run, 'measuring', $p, Carbon::createFromTimestampUTC($next)->toDateTimeString());
    }

    /** @param array<string,mixed> $sample */
    private function recordSample(stdClass $run, array $sample, string $phase): string
    {
        $id = (string) Str::ulid();
        DB::table('observation_samples')->insert(['id' => $id, 'run_id' => $run->id, 'observed_at' => now(),
            'mode' => 'live', 'data' => CanonicalJson::encode($sample + ['phase' => $phase])]);
        $this->agent->event('reading saved', $run->id, ['sample_id' => $id, 'phase' => $phase, 'hashrate_ths' => $sample['hashrate_ths'],
            'runtime_seconds' => $sample['runtime_seconds'], 'mining_seconds' => $sample['mining_seconds'], 'faults' => $sample['faults']]);

        return $id;
    }

    /** @param array<string,mixed> $p
     * @param  array<string,mixed>  $context
     */
    private function failure(stdClass $run, array $p, array $context, string $code): void
    {
        $this->agent->event('step failed', $run->id, ['stage' => $run->stage, 'error_code' => $code]);
        if (in_array($run->stage, ['pause', 'verify_stop'], true)) {
            $p['safety_error_code'] = $code;
            if (in_array($code, ['identity_changed', 'lease_or_identity_lost'], true)) {
                $this->complete($run, $p, $context, 'attention');
            } else {
                if ($run->stage === 'pause') {
                    $p = BenchTimeline::finish($p, 'Failed', now()->getTimestampMs());
                    if (! ($p['pause_reconciled'] ?? false)) {
                        $p['confirm_pause_effect'] = true;
                    }
                }
                $this->awaitCloseout($run, $p, $context);
            }

            return;
        }
        if ($run->stage === 'verify_preparation' && ($p['verify_until'] ?? 0) > now()->timestamp &&
            in_array($code, ['miner_unavailable', 'miner_request_rejected', 'auth_failed', 'authentication_failed'], true)) {
            $this->save($run, 'verify_preparation', $p, now()->addSeconds(10)->toDateTimeString());

            return;
        }
        if ($run->stage === 'warm_up' && ($p['startup_deadline'] ?? 0) > now()->timestamp && $code === 'miner_unavailable') {
            unset($p['warm_start'], $p['ready_at'], $p['last_clock']);
            $p['warm_seconds'] = 0;
            $this->save($run, 'warm_up', $p, now()->addSeconds(15)->toDateTimeString());

            return;
        }

        $p['error_code'] = $code;
        $this->terminal($run, $p, $context, 'BLOCKED', match ($code) {
            'firmware_install_unavailable' => 'Detected '.BenchTimeline::detected($p['installed']).'. This appliance has no approved live installer. Have a technician install the approved MegaMiner VNish build before starting another test.',
            'interrupted_step' => 'The worker stopped during a bench step. The test was interrupted.',
            'lease_or_identity_lost' => 'The target or its bench ownership could no longer be verified. Check the slot and physical miner.',
            default => BenchTimeline::failureReason($code) ?? 'Could not verify the '.str_replace('_', ' ', $run->stage).' step. Review the run debug log.',
        });
    }

    /** @param array<string,mixed> $p
     * @param  array<string,mixed>  $context
     */
    private function terminal(stdClass $run, array $p, array $context, string $outcome, string $reason): void
    {
        $p['outcome'] = $outcome;
        $p['reason'] = $reason;
        $status = match ($outcome) {
            'BLOCKED' => 'Failed',
            'ABORTED' => 'Stopped',
            'FAIL' => ($p['critical_fault'] ?? false) ? 'Failed' : 'Complete',
            default => 'Complete',
        };
        $p = BenchTimeline::finish($p, $status, now()->getTimestampMs());
        $this->agent->event('outcome determined', $run->id, ['outcome' => $outcome, 'reason' => $reason,
            'measured_seconds' => $p['elapsed'] ?? 0, 'below_target_samples' => $p['low_samples'] ?? 0]);

        if ($run->bench_claim_id === null) {
            $this->complete($run, $p, $context, 'no_effect');
        } elseif ($context['keep_running'] && in_array($outcome, ['PASS', 'FAIL', 'UNRATED'], true) && ! ($p['critical_fault'] ?? false) && ($p['elapsed'] ?? 0) >= $run->duration_seconds) {
            $this->complete($run, $p, $context, 'left_running');
        } else {
            $p['stop_deadline'] = now()->timestamp + 120;
            $this->save($run, 'pause', $p);
        }
    }

    /** @param array<string,mixed> $p
     * @param  array<string,mixed>  $context
     */
    private function awaitCloseout(stdClass $run, array $p, array $context): void
    {
        if (now()->timestamp >= ($p['stop_deadline'] ?? 0)) {
            $this->complete($run, $p, $context, 'attention');
        } else {
            $this->save($run, 'verify_stop', $p, now()->addSeconds(10)->toDateTimeString());
        }
    }

    /** @param array<string,mixed> $p
     * @param  array<string,mixed>  $context
     */
    private function complete(stdClass $run, array $p, array $context, string $safety): void
    {
        $p = BenchTimeline::finish($p, $safety === 'attention' ? 'Failed' : 'Complete', now()->getTimestampMs());
        $p['safety'] = $safety;
        if ($safety !== 'attention') {
            unset($p['safety_error_code']);
        }
        $updates = ['state' => $safety === 'attention' ? 'safety_attention' : 'complete', 'stage' => 'complete', 'ended_at' => now(),
            'bench_progress' => CanonicalJson::encode($p), 'step_token' => null, 'due_at' => null];
        if ($run->bench_claim_id !== null && $safety !== 'attention') {
            $lease = DB::table('workflow_lease_claims')->where('id', $run->bench_claim_id)->first();
            $this->leases->release($lease->id, $lease->mac_fence, $lease->slot_fence);
        }
        if ($run->mac !== null && $run->report === null) {
            $identity = $context['identity'];
            $data = isset($p['last_sample_id']) ? DB::table('observation_samples')->where(['id' => $p['last_sample_id'], 'run_id' => $run->id])->value('data') : null;
            $report = ['schema_version' => 2, 'protocol' => BenchTiming::VERSION, 'id' => $run->id, 'mode' => 'live',
                'started_at' => $run->started_at, 'timezone' => $context['timezone'], 'outcome' => $p['outcome'], 'reason' => $p['reason'],
                'identity' => $identity, 'owner' => $context['owner'], 'rating' => $context['rating'],
                'elapsed_seconds' => $p['elapsed'] ?? 0, 'measured_samples' => $p['measured_samples'] ?? 0, 'errors' => $p['errors'] ?? [],
                'readback' => is_string($data) ? CanonicalJson::decode($data) : null];
            $report['text_report'] = ObservationText::freezeBench($report);
            $updates['report'] = CanonicalJson::encode($report);
        }
        if ($run->mac !== null) {
            $updates['print_ready'] = $safety !== 'attention' && $context['identity']['serial'] !== null && $context['rating'] !== null &&
                $context['owner'] !== null && in_array($p['outcome'], ['PASS', 'FAIL'], true);
        }

        DB::table('observation_runs')->where('id', $run->id)->update($updates);
        $this->agent->event('closeout recorded', $run->id, ['safety_state' => $safety, 'outcome' => $p['outcome'], 'print_ready' => $updates['print_ready'] ?? false]);
    }

    /** @param array<string,mixed> $p */
    private function save(stdClass $run, string $stage, array $p, ?string $due = null, ?string $token = null): void
    {
        $p = BenchTimeline::advance($p, $stage, now()->getTimestampMs(), $token !== null);
        DB::table('observation_runs')->where('id', $run->id)->update(['stage' => $stage,
            'bench_progress' => CanonicalJson::encode($p), 'due_at' => $due ?? now(), 'step_token' => $token]);
    }

    /** @return array<string,mixed> */
    private function ensureLease(stdClass $run): array
    {
        $lease = DB::table('workflow_lease_claims')->where('id', $run->bench_claim_id)->first();
        if ($lease === null || Carbon::parse($lease->expires_at)->lessThanOrEqualTo(now())) {
            if (! in_array($run->stage, ['pause', 'verify_stop'], true)) {
                throw new LeaseFailure('stale');
            }
            $next = $this->leases->acquire(User::query()->findOrFail($run->user_id), null, $run->bench_slot_id, $run->mac, $run->id, 120);
            DB::table('observation_runs')->where('id', $run->id)->update(['bench_claim_id' => $next['id']]);

            return $next;
        }
        $this->leases->renew($lease->id, $lease->mac_fence, $lease->slot_fence, 120);

        return (array) $lease;
    }

    public function verifyRegistry(stdClass $run, stdClass $slot): void
    {
        $context = CanonicalJson::decode($run->bench_context);
        $identity = $context['identity'];
        $other = DB::table('observation_runs')->whereNotNull('bench_slot_id')->where('id', '!=', $run->id);
        if ($run->serial !== null && (clone $other)->where('serial', $run->serial)->where('mac', '!=', $run->mac)->exists()) {
            throw new LeaseFailure('duplicate_serial');
        }
        foreach ((clone $other)->where('mac', $run->mac)->pluck('bench_context') as $prior) {
            $known = CanonicalJson::decode($prior)['identity'];
            if ($known['model'] !== $identity['model'] || $known['board'] !== $identity['board'] ||
                ($known['serial'] !== null && $identity['serial'] !== null && $known['serial'] !== $identity['serial'])) {
                throw new LeaseFailure('identity_conflict');
            }
        }

        $links = app(MinerIdentity::class)->currentLinks();
        $matched = [];
        foreach ($links as $link) {
            $facts = CanonicalJson::decode($link->facts);
            $mac = $facts['mac_address'] ?? null;
            $serial = isset($facts['serial_number']) ? strtoupper($facts['serial_number']) : null;
            if ($mac !== $run->mac && ($run->serial === null || $serial !== $run->serial)) {
                continue;
            }
            if ($mac !== $run->mac || ($serial !== null && $run->serial !== null && $serial !== $run->serial) ||
                (isset($facts['model']) && VnishReadback::model($facts['model']) !== $identity['model']) ||
                app(MinerHistory::class)->conflicts($link->miner_id)->isNotEmpty()) {
                throw new LeaseFailure('identity_conflict');
            }
            $matched[] = $link->miner_id;
        }
        $retained = DB::table('miner_identity_links')->where(function ($query) use ($run): void {
            $query->where('facts->mac_address', $run->mac);
            if ($run->serial !== null) {
                $query->orWhereRaw("UPPER(JSON_UNQUOTE(JSON_EXTRACT(facts, '$.serial_number'))) = ?", [$run->serial]);
            }
        })->pluck('controller_id')->unique()->values()->all();
        $currentControllers = $links->whereIn('miner_id', $matched)->pluck('controller_id')->all();
        if (array_diff($retained, $currentControllers) !== []) {
            throw new LeaseFailure('identity_conflict');
        }
        if (count($matched) > 1 || ($slot->active_miner_id !== null && $slot->active_miner_id !== ($matched[0] ?? null)) ||
            ($matched !== [] && $this->leases->incompleteRuns($matched, [$slot->id])->exists()) ||
            ($matched !== [] && DB::table('bench_slots')->where('active_miner_id', $matched[0])->where('id', '!=', $slot->id)->exists())) {
            throw new LeaseFailure('identity_conflict');
        }
    }

    /** @param array<string,mixed> $identity
     * @return array{owner:?string,rating:float|int|null}
     */
    private function history(array $identity): array
    {
        if ($identity['serial'] !== null) {
            foreach (DB::table('observation_runs')->where(['mode' => 'live', 'mac' => $identity['mac'], 'state' => 'complete'])->whereNotNull('report')
                ->orderByDesc('id')->limit(20)->pluck('bench_context') as $retained) {
                $previous = CanonicalJson::decode($retained);
                if ($this->sameUnit($identity, $previous['identity'])) {
                    return ['owner' => $previous['owner'], 'rating' => $previous['rating']];
                }
            }
        }

        return ['owner' => null, 'rating' => null];
    }

    /** @param array<string,mixed> $one
     * @param  array<string,mixed>  $two
     */
    private function sameUnit(array $one, array $two): bool
    {
        foreach (['mac', 'model', 'serial', 'board'] as $key) {
            if ($one[$key] !== $two[$key]) {
                return false;
            }
        }

        return true;
    }

    /** @return list<array{url:string,user:string,secret_reference:?string}> */
    private function profilePools(stdClass $run, string $mac): array
    {
        $profile = DB::table('profile_versions')->join('profiles', 'profiles.id', '=', 'profile_versions.profile_id')
            ->where('profile_versions.id', $run->bench_profile_id)->value('profiles.name');
        if ($profile !== 'MegaMiner') {
            return [];
        }
        try {
            $configuration = app(Profiles::class)->configuration($run->bench_profile_id);
        } catch (ValidationException) {
            return [];
        }
        if (count($configuration['pools']) !== 3) {
            return [];
        }
        $suffix = str_replace(':', '', $mac);
        $pools = [];
        foreach ($configuration['pools'] as $pool) {
            $user = str_replace('{{miner}}', $suffix, $pool['worker_template']);
            if (! str_ends_with($user, $suffix) || preg_match('/^[A-Za-z0-9._-]{12,128}$/D', $user) !== 1) {
                return [];
            }
            $pools[] = ['url' => $pool['url'], 'user' => $user, 'secret_reference' => $pool['secret_reference'] ?? null];
        }

        return $pools;
    }

    private function admit(string $address): void
    {
        if (config('development.bench_enabled') !== true || ! config('development.live_enabled')) {
            throw ValidationException::withMessages(['operation' => 'Live bench controls are disabled in this deployment.']);
        }
        if (app(OperatorSetup::class)->control()->value('miner_scope') === null) {
            throw ValidationException::withMessages(['address' => 'Set a reviewed miner network in Settings before enabling live bench controls.']);
        }
        app(OperatorSetup::class)->validateAddress($address);
        S21Observation::admission($address, (int) floor(microtime(true) * 1000));
    }

    private function lockRegistry(): void
    {
        DB::table('identity_registry')->where('id', 1)->lockForUpdate()->first();
    }
}
