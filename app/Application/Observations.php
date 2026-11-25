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
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use RuntimeException;

class Observations
{
    public function start(User $actor, string $mode, string $address, int $minutes, bool $authorized): string
    {
        Gate::forUser($actor)->authorize('workflow-approval');
        Validator::make(compact('mode', 'minutes', 'authorized'), ['mode' => 'required|in:live,replay', 'minutes' => 'required|integer|min:1|max:120', 'authorized' => 'accepted'])->validate();
        if ($mode === 'live') {
            if (! config('development.live_enabled')) {
                throw new RuntimeException('Live observation is disabled in this deployment.');
            }
            S21Observation::admission($address, (int) floor(microtime(true) * 1000));
        }

        return DB::transaction(function () use ($actor, $mode, $address, $minutes): string {
            app(Maintenance::class)->assertAvailable();
            if (DB::table('observation_runs')->where('state', 'active')->count() >= 2) {
                throw new RuntimeException('Finish an active observation before starting another.');
            }
            $id = (string) Str::ulid();
            DB::table('observation_runs')->insert(['id' => $id, 'user_id' => $actor->getKey(), 'mode' => $mode, 'address' => $mode === 'live' ? $address : null, 'duration_seconds' => $minutes * 60, 'state' => 'active', 'started_at' => now()]);

            return $id;
        });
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
            $reads = $this->live($address, firmware: true);
            $plan = app(FirmwareTransitionPlanner::class)->plan($run, $target, $reads);
        } catch (ConnectionException|DestinationDenied|RuntimeException $failure) {
            $reason = match (true) {
                $failure instanceof DestinationDenied => 'The exact miner address is outside the allowed read destinations.',
                $failure->getMessage() === 'live_disabled' => 'Live miner access is disabled in this deployment.',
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
        DB::transaction(function () use ($id): void {
            DB::table('identity_registry')->where('id', 1)->lockForUpdate()->first();
            $run = DB::table('observation_runs')->where('id', $id)->lockForUpdate()->first();
            if ($run !== null && $run->state === 'active') {
                $this->finish($run, 'stopped');
            }
        });
    }

    public function tick(): void
    {
        foreach (DB::table('observation_runs')->where('state', 'active')->orderBy('id')->limit(2)->get() as $candidate) {
            DB::transaction(function () use ($candidate): void {
                DB::table('identity_registry')->where('id', 1)->lockForUpdate()->first();
                $run = DB::table('observation_runs')->where('id', $candidate->id)->lockForUpdate()->first();
                if ($run === null || $run->state !== 'active') {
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
                    $data = $mode === 'replay' ? $this->replay() : $this->live($run->address);
                } catch (\Throwable $failure) {
                    $mode = $failure instanceof Failure && $failure->getMessage() === 'unsupported' ? 'unsupported' : 'unavailable';
                    $error = $mode;
                }
                DB::table('observation_samples')->insert(['id' => (string) Str::ulid(), 'run_id' => $run->id, 'observed_at' => now(), 'mode' => $mode, 'data' => $data === null ? null : CanonicalJson::encode($data), 'error' => $error]);
                if (now()->greaterThanOrEqualTo(Carbon::parse($run->started_at)->addSeconds($run->duration_seconds))) {
                    $this->finish($run, 'complete');
                }
            });
        }
    }

    /** @return array<string, mixed> */
    private function live(string $address, bool $firmware = false): array
    {
        $token = (string) config('development.observation_token');
        if (strlen($token) < 32) {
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
                ->withOptions(['proxy' => '', 'sink' => $sink])->post('http://observation-agent:8082/v1/'.($firmware ? 'firmware' : 'observe'), ['address' => $address]);
            $result = $response->json();
            if (is_array($result) && ($result['mode'] ?? null) === 'unsupported') {
                throw new Failure('unsupported');
            }
            if (! $response->successful() || ! is_array($result) || ($result['mode'] ?? null) !== 'live' || ! is_array($result['data'] ?? null)) {
                throw new RuntimeException;
            }

            return $result['data'];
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
    }
}
