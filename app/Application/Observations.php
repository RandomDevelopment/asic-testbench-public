<?php

namespace App\Application;

use App\Domain\CanonicalJson;
use App\Domain\DestinationDenied;
use App\Domain\FirmwareTarget;
use App\Domain\ObservationText;
use App\Infrastructure\MinerAgent\Client;
use App\Infrastructure\MinerAgent\Failure;
use App\Infrastructure\MinerAgent\ReplayAgent;
use App\Infrastructure\MinerAgent\S21Observation;
use App\Models\User;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class Observations
{
    public static function listedLiveRuns(): Builder
    {
        $live = DB::table('observation_runs')->where('mode', 'live');
        $recent = (clone $live)->select('id')->orderByDesc('id')->limit(20);

        return $live->where(fn (Builder $query) => $query->whereIn('state', ['active', 'safety_attention'])
            ->orWhereIn('id', DB::query()->fromSub($recent, 'recent_live_runs')->select('id')))
            ->orderByDesc('id');
    }

    public function start(User $actor, string $mode, string $address, int $minutes, bool $authorized): string
    {
        Gate::forUser($actor)->authorize('workflow-approval');
        $id = (string) Str::ulid();
        if ($mode === 'live') {
            BenchLog::record('Start clicked', $id, ['operator_id' => $actor->getKey(), 'address' => filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ?: null, 'minutes' => $minutes, 'authorized' => $authorized]);
        }
        try {
            abort_if($mode === 'replay' && ! app()->environment('testing'), 404);
            Validator::make(compact('mode', 'minutes', 'authorized'), ['mode' => 'required|in:live,replay', 'minutes' => 'required|integer|min:1|max:120', 'authorized' => 'accepted'])->validate();
            if ($mode === 'live' && ! config('development.live_enabled')) {
                throw new RuntimeException('Live observation is disabled in this deployment.');
            }

            return DB::transaction(function () use ($actor, $id, $mode, $address, $minutes): string {
                DB::table('identity_registry')->where('id', 1)->lockForUpdate()->first();
                app(Maintenance::class)->assertAvailable();
                if ($mode === 'live') {
                    S21Observation::admission($address, (int) floor(microtime(true) * 1000));
                    app(OperatorSetup::class)->validateAddress($address);
                    if (DB::table('observation_runs')->where(['mode' => 'live', 'address' => $address, 'state' => 'active'])->exists()) {
                        throw ValidationException::withMessages(['address' => 'An observation is already running for this address.']);
                    }
                }
                if (DB::table('observation_runs')->where('state', 'active')->count() >= 2) {
                    throw new RuntimeException('Finish an active observation before starting another.');
                }
                DB::table('observation_runs')->insert(['id' => $id, 'user_id' => $actor->getKey(), 'mode' => $mode, 'address' => $mode === 'live' ? $address : null, 'duration_seconds' => $minutes * 60, 'state' => 'active', 'started_at' => now()]);
                if ($mode === 'live') {
                    DB::afterCommit(fn () => BenchLog::record('observation scheduled', $id, ['duration_seconds' => $minutes * 60]));
                }

                return $id;
            });
        } catch (\Throwable $failure) {
            if ($mode === 'live') {
                BenchLog::record('Start failed', $id, ['error_type' => $failure::class, 'fields' => $failure instanceof ValidationException ? array_keys($failure->errors()) : []]);
            }
            throw $failure;
        }
    }

    /** @return array<string, mixed> */
    public function planFirmware(User $actor, string $address, string $override, bool $authorized): array
    {
        Gate::forUser($actor)->authorize('workflow-approval');
        Validator::make(compact('address', 'override', 'authorized'), [
            'address' => 'required|ipv4',
            'override' => ['nullable', Rule::enum(FirmwareTarget::class)],
            'authorized' => 'accepted',
        ], ['authorized.accepted' => 'Authorize read-only access to the exact miner.'])->validate();

        app(OperatorSetup::class)->validateAddress($address);
        $target = FirmwareTarget::from($override !== '' ? $override : (
            DB::table('appliance_control')->where('id', 1)->value('target_firmware') ?? FirmwareTarget::DEFAULT->value
        ));
        $run = (string) Str::ulid();
        $started = hrtime(true);
        $audit = app(ApplianceEvidence::class);
        $start = ['run_id' => $run, 'operator_id' => $actor->getKey(), 'target' => $target->value];
        $audit->record($run, 'firmware_plan_started', $start + [
            'miner_address_hash' => hash_hmac('sha256', $address, (string) config('app.key')),
        ]);
        Log::info('Firmware planning started', $start);

        try {
            if (! config('development.live_enabled')) {
                throw new RuntimeException('live_disabled');
            }
            S21Observation::admission($address, (int) floor(microtime(true) * 1000));
            $reads = $this->live($address, $run, firmware: true);
            $plan = app(FirmwareTransitionPlanner::class)->plan($run, $target, $reads);
        } catch (ConnectionException|DestinationDenied|RuntimeException $failure) {
            $reason = match (true) {
                $failure instanceof DestinationDenied => 'The exact miner address is outside the allowed read destinations.',
                $failure->getMessage() === 'live_disabled' => 'Live miner access is disabled in this deployment.',
                $failure->getMessage() === 'auth_failed' => 'Miner authentication failed. Check the configured firmware credentials.',
                default => 'The live firmware identity read failed. Check miner reachability and observation agent setup.',
            };
            $plan = ['status' => 'refused', 'message' => $reason];
        }
        $plan += ['run' => $run, 'target' => $target->value, 'address' => $address, 'recorded_at' => now()->utc()->toIso8601String()];
        $outcome = [
            'run_id' => $run, 'target' => $target->value, 'status' => $plan['status'], 'model' => $plan['model'] ?? null,
            'source' => $plan['source'] ?? null, 'source_version' => $plan['version'] ?? null,
            'package' => $plan['package'] ?? null, 'result' => $plan['message'],
            'elapsed_ms' => (int) ((hrtime(true) - $started) / 1000000),
        ];
        $audit->record($run, 'firmware_plan_finished', $outcome);
        Log::info('Firmware planning finished', $outcome);

        return $plan;
    }

    public function stop(User $actor, string $id): void
    {
        Gate::forUser($actor)->authorize('workflow-approval');
        DB::transaction(function () use ($actor, $id): void {
            DB::table('identity_registry')->where('id', 1)->lockForUpdate()->first();
            $run = DB::table('observation_runs')->where('id', $id)->lockForUpdate()->first();
            if ($run !== null && $run->bench_slot_id === null && $run->state === 'active') {
                if ($run->mode === 'live') {
                    BenchLog::record('Stop observation clicked', $run->id, ['operator_id' => $actor->getKey()]);
                }
                $this->finish($run, 'stopped');
            }
        });
    }

    public function tick(): void
    {
        foreach (DB::table('observation_runs')->whereNull('bench_slot_id')->where('state', 'active')->orderBy('id')->limit(2)->get() as $candidate) {
            DB::transaction(function () use ($candidate): void {
                DB::table('identity_registry')->where('id', 1)->lockForUpdate()->first();
                $run = DB::table('observation_runs')->where('id', $candidate->id)->lockForUpdate()->first();
                if ($run === null || $run->state !== 'active') {
                    return;
                }
                if ($run->mode === 'replay' && ! app()->environment('testing')) {
                    $this->finish($run, 'stopped');

                    return;
                }
                $last = DB::table('observation_samples')->where('run_id', $run->id)->orderByDesc('id')->first();
                if ($last !== null && Carbon::parse($last->observed_at)->greaterThan(now()->subSeconds(9))) {
                    return;
                }
                $data = null;
                $mode = $run->mode;
                $error = null;
                try {
                    $data = $mode === 'replay' ? $this->replay() : $this->live($run->address, $run->id);
                } catch (\Throwable $failure) {
                    $code = $failure instanceof Failure ? $failure->getMessage() : 'unavailable';
                    $mode = $code === 'unsupported' ? 'unsupported' : 'unavailable';
                    $error = in_array($code, ['unsupported', 'auth_failed'], true) ? $code : $mode;
                }
                $sampleId = (string) Str::ulid();
                DB::table('observation_samples')->insert(['id' => $sampleId, 'run_id' => $run->id, 'observed_at' => now(), 'mode' => $mode, 'data' => $data === null ? null : CanonicalJson::encode($data), 'error' => $error]);
                if ($run->mode === 'live') {
                    DB::afterCommit(fn () => BenchLog::record('observation reading saved', $run->id, ['reading_id' => $sampleId, 'status' => $mode, 'error_code' => $error]));
                }
                if (now()->greaterThanOrEqualTo(Carbon::parse($run->started_at)->addSeconds($run->duration_seconds))) {
                    $this->finish($run, 'complete');
                }
            });
        }
    }

    /** @return array<string, mixed> */
    private function live(string $address, string $run, bool $firmware = false): array
    {
        $operation = $firmware ? 'firmware' : 'observe';
        $started = hrtime(true);
        BenchLog::record('miner read requested', $run, ['operation' => $operation, 'address' => $address]);
        $token = (string) config('development.observation_token');
        if (strlen($token) < 32) {
            BenchLog::record('miner read failed', $run, ['operation' => $operation, 'error_code' => 'agent_unconfigured']);
            throw new RuntimeException;
        }
        $buffer = Utils::streamFor('');
        $sink = FnStream::decorate($buffer, ['write' => function (string $chunk) use ($buffer): int {
            if ($buffer->tell() + strlen($chunk) > 65536) {
                throw new RuntimeException;
            }

            return $buffer->write($chunk);
        }]);
        try {
            $response = Http::withToken($token)->withoutRedirecting()->connectTimeout(1)->timeout(10)
                ->withOptions(['proxy' => '', 'sink' => $sink])->withHeaders(['X-Testbench-Run' => $run])->post('http://observation-agent:8082/v1/'.$operation, ['address' => $address]);
            $result = $response->json();
            BenchLog::record('miner read response', $run, [
                'operation' => $operation, 'http_status' => $response->status(), 'response_bytes' => strlen($response->body()),
                'elapsed_ms' => (int) ((hrtime(true) - $started) / 1000000),
                'result' => match (true) {
                    ($result['mode'] ?? null) === 'live' => 'live',
                    ($result['mode'] ?? null) === 'unsupported' => 'unsupported',
                    ($result['error'] ?? null) === 'auth_failed' => 'auth_failed',
                    default => 'unavailable',
                },
            ]);
            if (is_array($result) && ($result['mode'] ?? null) === 'unsupported') {
                throw new Failure('unsupported');
            }
            if (is_array($result) && ($result['error'] ?? null) === 'auth_failed') {
                throw new Failure('auth_failed');
            }
            if (! $response->successful() || ! is_array($result) || ($result['mode'] ?? null) !== 'live' || ! is_array($result['data'] ?? null)) {
                throw new RuntimeException;
            }

            if (! $firmware) {
                BenchLog::record('miner telemetry received', $run, [
                    'hashrate_ths' => is_numeric($result['data']['hashrate_ths'] ?? null) ? (float) $result['data']['hashrate_ths'] : null,
                    'power_w' => is_numeric($result['data']['power_w'] ?? null) ? (float) $result['data']['power_w'] : null,
                    'boards' => is_array($result['data']['boards'] ?? null) ? count($result['data']['boards']) : null,
                ]);
            }

            return $result['data'];
        } catch (\Throwable $failure) {
            BenchLog::record('miner read failed', $run, ['operation' => $operation, 'error_type' => $failure::class, 'elapsed_ms' => (int) ((hrtime(true) - $started) / 1000000)]);
            throw $failure;
        } finally {
            $sink->close();
        }
    }

    /** @return array<string, mixed> */
    private function replay(): array
    {
        $credential = Str::random(48);
        $agent = new ReplayAgent(base_path('tests/fixtures/s21/healthy-pass.json'), $credential, fn () => 1000000);
        $client = new Client(fn ($body, $authorization) => $agent->handle($body, $authorization), $credential, fn () => 1000000);
        $identity = $client->read('observation', 's21/healthy-pass', (string) Str::uuid())['data'];
        $telemetry = $client->read('telemetry', 's21/healthy-pass', (string) Str::uuid())['data'];

        return ['model' => $identity['model'], 'firmware_version' => 'synthetic-1.0', 'mac' => $identity['mac_address'], 'serial' => $identity['serial_number'], 'hashrate_ths' => $telemetry['hashrate_ths'], 'power_w' => $telemetry['power_w'], 'accepted' => $telemetry['shares']['accepted'], 'rejected' => $telemetry['shares']['rejected'], 'uptime_seconds' => null, 'boards' => $telemetry['boards'], 'fans_rpm' => [], 'adapter' => 'miner-replay-1.0.0', 'compatibility' => 'synthetic fixture only, not hardware evidence'];
    }

    private function finish(object $run, string $state): void
    {
        $samples = DB::table('observation_samples')->where('run_id', $run->id)->orderBy('id')->get();
        $elapsed = max(0, (int) Carbon::parse($run->started_at)->diffInSeconds(now()));
        $outcome = $state === 'stopped' ? 'OBSERVATION_STOPPED' : ($run->duration_seconds < 1800 ? 'DIAGNOSTIC_COMPLETE' : 'OBSERVATION_COMPLETE');
        if ($samples->contains(fn ($sample) => in_array($sample->mode, ['unavailable', 'unsupported'], true))) {
            $outcome = 'OBSERVATION_INCOMPLETE';
        }
        $report = ['schema_version' => 1, 'version' => config('development.version'), 'id' => $run->id, 'mode' => $run->mode, 'address' => $run->address,
            'started_at' => $run->started_at, 'ended_at' => now()->toIso8601String(), 'requested_seconds' => $run->duration_seconds, 'elapsed_seconds' => $elapsed,
            'outcome' => $outcome, 'qualifying_pass' => false, 'safety' => 'Observation only. Miner stop is unverified. Operator must configure, resume and stop the miner manually.',
            'qualification' => 'A qualifying PASS requires at least 30 continuous healthy minutes under the full test profile. Observation runs do not issue PASS.',
            'samples' => $samples->map(fn ($sample) => ['at' => $sample->observed_at, 'mode' => $sample->mode, 'data' => $sample->data === null ? null : json_decode($sample->data, true), 'error' => $sample->error])->all()];
        $report['text_report'] = ObservationText::freeze($report);
        DB::table('observation_runs')->where('id', $run->id)->update(['state' => $state, 'ended_at' => now(), 'report' => CanonicalJson::encode($report)]);
        if ($run->mode === 'live') {
            DB::afterCommit(fn () => BenchLog::record('observation report saved', $run->id, [
                'state' => $state, 'outcome' => $outcome, 'elapsed_seconds' => $elapsed, 'readings' => $samples->count(),
                'report_sha256' => $report['text_report']['sha256'],
            ]));
        }
    }
}
