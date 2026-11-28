<?php

namespace App\Application;

use App\Domain\CanonicalJson;
use App\Domain\DestinationPolicy;
use App\Domain\DestinationPurpose;
use App\Domain\ObservationText;
use App\Infrastructure\Printing\PrinterBackend;
use App\Infrastructure\Printing\PrintFailure;
use App\Infrastructure\Reporting\PdfReport;
use App\Jobs\CheckPrint;
use App\Jobs\SubmitPrint;
use App\Models\User;
use Dompdf\Dompdf;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class Printing
{
    /** @param array<string, mixed> $configuration */
    public function configure(User $actor, array $configuration): string
    {
        Gate::forUser($actor)->authorize('administrative-configuration');
        $data = $this->configuration($configuration);
        $id = (string) Str::ulid();
        DB::table('printers')->insert($data + ['id' => $id, 'created_by' => $actor->getKey(), 'created_at' => $this->timestamp()]);

        return $id;
    }

    /** @param array<string, mixed> $configuration
     * @return array<string, mixed>
     */
    public function configuration(array $configuration): array
    {
        $data = Validator::make($configuration, ['name' => 'required|string|max:255', 'backend' => 'required|in:replay,direct_ipp', 'uri' => 'required|string|max:1024', 'credential_ref' => 'nullable|in:primary', 'replay_scenario' => 'required|in:ready,unavailable,rejected,malformed,timeout,stalled,processing,canceled,aborted,missing,restarted'])->validate();
        $data['credential_ref'] ??= null;
        try {
            $parts = parse_url($data['uri']);
            $host = trim($parts['host'] ?? '', '[]');
            if (filter_var($host, FILTER_VALIDATE_IP) === false || empty($parts['path']) || strlen($parts['path']) > 512 || ($data['credential_ref'] !== null && ($parts['scheme'] ?? '') !== 'ipps') || ($data['backend'] === 'direct_ipp' && $data['replay_scenario'] !== 'ready')) {
                throw new PrintFailure('invalid_printer_configuration');
            }
            $policy = new DestinationPolicy([['purpose' => DestinationPurpose::Printing, 'host' => $host, 'networks' => [$host.(str_contains($host, ':') ? '/128' : '/32')], 'scheme' => $parts['scheme'], 'port' => $parts['port'] ?? 0, 'timeout_ms' => 5000, 'max_response_bytes' => 65536]]);
            $policy->admit(DestinationPurpose::Printing, $data['uri'], [$host], 0, 5000);
        } catch (Throwable) {
            throw ValidationException::withMessages(['uri' => 'Use an allowed literal IP, explicit IPP port and absolute path. Credentials require IPPS.']);
        }

        return $data;
    }

    /** @return array<string, mixed> */
    public function check(User $actor, string $printerId): array
    {
        Gate::forUser($actor)->authorize('administrative-configuration');

        return $this->observe($this->printer($printerId));
    }

    public function request(User $actor, string $printerId, ?string $artifactId, int $copies = 1, string $policy = 'explicit-pdf-1.0', ?string $parentId = null, ?string $intent = null, string $reason = 'operator_requested', ?string $observationRun = null): string
    {
        Gate::forUser($actor)->authorize('print-submit');
        abort_if($artifactId !== null && $observationRun !== null, 422);
        if ($artifactId === null && $observationRun === null) {
            Gate::forUser($actor)->authorize('administrative-configuration');
        } else {
            Gate::forUser($actor)->authorize('report-export');
        }
        Validator::make(['copies' => $copies, 'policy' => $policy, 'intent' => $intent, 'reason' => $reason], ['copies' => 'integer|min:1|max:20', 'policy' => 'required|in:explicit-pdf-1.0,automatic-pdf-1.0', 'intent' => 'nullable|uuid', 'reason' => 'required|string|max:1000'])->validate();
        if ($parentId !== null) {
            $parent = DB::table('print_jobs')->where('id', $parentId)->first();
            abort_unless($parent !== null && $parent->artifact_id === $artifactId && $parent->observation_run_id === $observationRun && $intent !== null && $reason !== 'operator_requested', 422);
        } else {
            abort_unless($intent === null, 422);
        }
        $printer = $this->printer($printerId);
        if ($observationRun !== null) {
            abort_unless($printer->backend === 'direct_ipp', 404);
            $this->freezeObservationPdf($observationRun);
        }
        $bytes = $this->bytes($artifactId, $observationRun);
        $hash = hash('sha256', $bytes);
        $key = hash('sha256', CanonicalJson::encode(['printer' => $printerId, 'artifact' => $artifactId, 'document_hash' => $hash, 'copies' => $copies, 'policy' => $policy] + ($observationRun === null ? [] : ['observation_run_id' => $observationRun])));

        if ($intent !== null) {
            $key = hash('sha256', 'reprint:'.$actor->getKey().':'.$parentId.':'.$intent);
        }

        return DB::transaction(function () use ($actor, $printer, $artifactId, $observationRun, $bytes, $hash, $key, $parentId, $copies, $policy, $reason): string {
            DB::table('identity_registry')->where('id', 1)->lockForUpdate()->first();
            if ($observationRun !== null && $parentId === null) {
                $previous = DB::table('print_jobs')->where('observation_run_id', $observationRun)->whereNull('parent_id')->value('id');
                if ($previous !== null) {
                    return $previous;
                }
            }
            $row = DB::table('print_jobs')->where('request_key', $key)->first();
            $created = 0;
            if ($row === null) {
                app(Maintenance::class)->assertAvailable();
                $id = (string) Str::ulid();
                $at = $this->timestamp();
                $created = DB::table('print_jobs')->insertOrIgnore(['id' => $id, 'printer_id' => $printer->id, 'artifact_id' => $artifactId, 'observation_run_id' => $observationRun, 'document_hash' => $hash, 'byte_count' => strlen($bytes), 'request_key' => $key, 'parent_id' => $parentId, 'copies' => $copies, 'policy' => $policy, 'kind' => $parentId !== null ? ($printer->id !== DB::table('print_jobs')->where('id', $parentId)->value('printer_id') ? 'recovery_print' : 'reprint') : ($artifactId === null && $observationRun === null ? 'test_page' : ($policy === 'automatic-pdf-1.0' ? 'automatic_report' : 'manual_report')), 'state' => 'requested', 'reason' => $parentId === null ? 'operator_requested' : 'authorized_reprint', 'requested_by' => $actor->getKey(), 'requested_at' => $at, 'updated_at' => $at]);
                $row = DB::table('print_jobs')->where('request_key', $key)->first();
            }
            abort_unless($row->printer_id === $printer->id && $row->artifact_id === $artifactId && $row->observation_run_id === $observationRun && $row->parent_id === $parentId && $row->copies === $copies && $row->policy === $policy && $row->document_hash === $hash, 409);
            if ($parentId !== null && $created !== 1) {
                $initial = DB::table('print_events')->where('print_job_id', $row->id)->orderBy('id')->first();
                abort_unless($initial !== null && (CanonicalJson::decode($initial->document)['detail']['operator_reason'] ?? null) === $reason, 409);
            }
            if ($created === 1) {
                $this->event($row, ['actor' => ['id' => $actor->getKey(), 'name' => $actor->getAttribute('name')], 'backend' => $printer->backend, 'copies' => $copies, 'policy' => $policy, 'operator_reason' => $reason]);
                DB::afterCommit(fn () => SubmitPrint::dispatch($row->id));
            }

            return $row->id;
        });
    }

    public function enqueue(): void
    {
        foreach (DB::table('print_jobs')->where('state', 'requested')->orderBy('id')->limit(100)->get() as $job) {
            SubmitPrint::dispatch($job->id);
        }
        foreach (DB::table('print_jobs')->whereIn('state', ['accepted', 'processing', 'unknown'])->whereNotNull('external_job_id')->where(fn ($q) => $q->whereNull('poll_after')->orWhere('poll_after', '<=', now()))->where(fn ($q) => $q->whereNull('poll_deadline')->orWhere('poll_deadline', '<=', now()))->orderBy('id')->limit(100)->get() as $job) {
            if ($job->completion_deadline !== null && now()->greaterThanOrEqualTo($job->completion_deadline)) {
                $this->recordState($job->id, 'timed_out', 'completion_deadline');
            } else {
                CheckPrint::dispatch($job->id);
            }
        }
        foreach (DB::table('print_jobs')->where('state', 'submitting')->where('submission_deadline', '<=', now())->orderBy('id')->limit(100)->get() as $job) {
            $this->finish($job->id, 'unknown', 'submission_interrupted');
        }
    }

    public function submit(string $id): void
    {
        $job = DB::transaction(function () use ($id): ?\stdClass {
            $row = DB::table('print_jobs')->where('id', $id)->lockForUpdate()->first();
            if ($row === null || $row->state !== 'requested') {
                return null;
            }
            DB::table('print_jobs')->where('id', $id)->update(['state' => 'submitting', 'reason' => 'submission_started', 'submission_deadline' => now()->addSeconds(30)->format('Y-m-d H:i:s.v'), 'updated_at' => $this->timestamp()]);
            $row->state = 'submitting';
            $row->reason = 'submission_started';
            $this->event($row);

            return $row;
        });
        if ($job === null) {
            return;
        }
        $writing = false;
        try {
            $printer = $this->printer($job->printer_id);
            $bytes = $this->bytes($job->artifact_id, $job->observation_run_id);
            if (strlen($bytes) !== $job->byte_count || ! hash_equals($job->document_hash, hash('sha256', $bytes))) {
                throw new PrintFailure('document_integrity_failed');
            }
            $check = $this->observe($printer);
            if (! $check['ready']) {
                throw new PrintFailure($check['reason']);
            }
            $writing = true;
            $result = app(PrinterBackend::class)->submit((array) $printer + ['copies' => $job->copies], 'asic-testbench-'.$job->id, $bytes);
            $this->finish($id, 'accepted', 'printer_accepted', $result);
        } catch (Throwable $failure) {
            $reason = $failure instanceof PrintFailure ? $failure->reason : 'internal_print_error';
            $this->finish($id, $writing && $reason !== 'job_rejected' ? 'unknown' : 'failed', $reason);
        }
    }

    public function poll(string $id): void
    {
        $token = (string) Str::uuid();
        $job = DB::transaction(function () use ($id, $token): ?\stdClass {
            $job = DB::table('print_jobs')->where('id', $id)->lockForUpdate()->first();
            if ($job === null || $job->external_job_id === null || ! in_array($job->state, ['accepted', 'processing', 'unknown'], true) || ($job->poll_deadline !== null && now()->lessThan($job->poll_deadline))) {
                return null;
            }
            DB::table('print_jobs')->where('id', $id)->update(['poll_token' => $token, 'poll_deadline' => now()->addSeconds(25)]);

            return $job;
        });
        if ($job === null) {
            return;
        }
        try {
            $result = app(PrinterBackend::class)->status((array) $this->printer($job->printer_id), $job->external_job_id, 'asic-testbench-'.$id);
            $state = match ($result['job_state']) {
                3, 4 => 'accepted', 5, 6 => 'processing', 7 => 'canceled', 8 => 'failed', 9 => 'completed',
            };
            $reason = 'exact_job_status';
        } catch (Throwable $failure) {
            $result = [];
            $state = 'unknown';
            $reason = $failure instanceof PrintFailure ? $failure->reason : 'internal_print_error';
        }
        DB::transaction(function () use ($id, $token, $result, $state, $reason): void {
            $job = DB::table('print_jobs')->where('id', $id)->lockForUpdate()->first();
            if ($job->poll_token !== $token) {
                return;
            }
            $rawId = null;
            if (isset($result['raw'])) {
                $rawId = (string) Str::ulid();
                DB::table('print_raw_responses')->insert(['id' => $rawId, 'payload' => Crypt::encryptString($result['raw']), 'content_hash' => $result['raw_sha256'], 'byte_count' => strlen($result['raw']), 'created_at' => $this->timestamp()]);
                unset($result['raw']);
            }
            $document = CanonicalJson::encode(['printer_id' => $job->printer_id, 'external_job_id' => $job->external_job_id, 'raw_response_id' => $rawId, 'at' => $this->timestamp(), 'result' => $result, 'reason' => $reason]);
            DB::table('print_observations')->insert(['id' => (string) Str::ulid(), 'print_job_id' => $id, 'raw_response_id' => $rawId, 'document' => $document, 'content_hash' => hash('sha256', $document), 'recorded_at' => $this->timestamp()]);
            if (! in_array($job->state, ['accepted', 'processing', 'unknown'], true)) {
                return;
            }
            if ($job->completion_deadline !== null && now()->greaterThanOrEqualTo($job->completion_deadline) && ! in_array($state, ['completed', 'failed', 'canceled'], true)) {
                $state = 'timed_out';
            }
            $this->recordState($id, $state, $reason, $result, ['poll_token' => null, 'poll_deadline' => null, 'poll_after' => now()->addSeconds(15)]);
        });
    }

    public function retryStatus(User $actor, string $id): void
    {
        Gate::forUser($actor)->authorize('print-submit');
        DB::transaction(function () use ($actor, $id): void {
            $job = DB::table('print_jobs')->where('id', $id)->lockForUpdate()->first();
            abort_unless($job !== null && $job->external_job_id !== null && in_array($job->state, ['unknown', 'timed_out', 'accepted', 'processing'], true), 422);
            $updates = ['poll_after' => now()];
            if (in_array($job->state, ['unknown', 'timed_out'], true)) {
                $deadline = now()->addMinutes(5);
                $updates['completion_deadline'] = $job->completion_deadline !== null && $deadline->lessThan($job->completion_deadline) ? $job->completion_deadline : $deadline;
            }
            $this->recordState($id, $job->state === 'timed_out' ? 'unknown' : $job->state, 'operator_status_retry', ['actor_id' => $actor->getKey()], $updates);
            DB::afterCommit(fn () => CheckPrint::dispatch($id));
        });
    }

    public function cancel(User $actor, string $id, string $reason): void
    {
        Gate::forUser($actor)->authorize('print-submit');
        Validator::make(['reason' => $reason], ['reason' => 'required|string|max:1000'])->validate();
        $job = DB::table('print_jobs')->where('id', $id)->first();
        abort_unless($job !== null && $job->external_job_id !== null && in_array($job->state, ['accepted', 'processing', 'unknown', 'timed_out'], true), 422);
        try {
            app(PrinterBackend::class)->cancel((array) $this->printer($job->printer_id), $job->external_job_id, 'asic-testbench-'.$id);
            $status = 'cancel_requested';
        } catch (Throwable) {
            $status = 'cancel_unconfirmed';
        }
        $this->recordState($id, 'unknown', $status, ['actor_id' => $actor->getKey(), 'reason' => $reason], ['completion_deadline' => now()->addMinutes(5), 'poll_after' => now()]);
    }

    public function confirm(User $actor, string $id, string $reason): void
    {
        Gate::forUser($actor)->authorize('print-submit');
        Validator::make(['reason' => $reason], ['reason' => 'required|string|max:1000'])->validate();
        $this->recordState($id, 'manually_confirmed', 'operator_physical_confirmation', ['actor_id' => $actor->getKey(), 'actor_name' => $actor->getAttribute('name'), 'reason' => $reason]);
    }

    public function reprint(User $actor, string $id, string $printerId, string $reason, string $intent): string
    {
        $job = DB::table('print_jobs')->where('id', $id)->first();
        abort_unless($job !== null, 404);

        return $this->request($actor, $printerId, $job->artifact_id, $job->copies, $job->policy, $id, $intent, $reason, $job->observation_run_id);
    }

    /** @return array<string, mixed> */
    public function diagnostics(User $actor, string $id): array
    {
        Gate::forUser($actor)->authorize('print-submit');
        $job = DB::table('print_jobs')->where('id', $id)->first();
        abort_unless($job !== null, 404);

        return ['schema_version' => 'print-diagnostics-1.0', 'job_id' => $id, 'printer_id' => $job->printer_id, 'artifact_id' => $job->artifact_id, 'observation_run_id' => $job->observation_run_id, 'document_hash' => $job->document_hash, 'external_job_id' => $job->external_job_id, 'state' => $job->state, 'events' => DB::table('print_events')->where('print_job_id', $id)->orderBy('id')->get(['document', 'content_hash'])->map(function ($row) {
            $value = CanonicalJson::decode($row->document);

            return ['state' => $value['state'], 'reason' => preg_match('/^[a-z_]{1,80}$/D', $value['reason']) ? $value['reason'] : 'operator_recorded_reason', 'at' => $value['at'], 'actor_id' => $value['detail']['actor_id'] ?? $value['detail']['actor']['id'] ?? null, 'source_content_hash' => $row->content_hash];
        })->all(), 'observations' => DB::table('print_observations')->where('print_job_id', $id)->orderBy('id')->get(['document', 'content_hash'])->map(fn ($row) => (array) $row)->all()];
    }

    /** @param array<string, mixed> $detail
     * @param  array<string, mixed>  $updates
     */
    private function recordState(string $id, string $state, string $reason, array $detail = [], array $updates = []): void
    {
        DB::transaction(function () use ($id, $state, $reason, $detail, $updates): void {
            $job = DB::table('print_jobs')->where('id', $id)->lockForUpdate()->first();
            if ($state === 'manually_confirmed') {
                abort_unless($job !== null, 404);
                abort_if(in_array($job->state, ['requested', 'submitting'], true), 422);
            }
            if ($job === null || in_array($job->state, ['completed', 'manually_confirmed'], true)) {
                return;
            }
            if (in_array($job->state, ['failed', 'canceled'], true) && $state !== 'manually_confirmed') {
                return;
            }
            if ($state === 'timed_out' && $reason === 'completion_deadline' && ($job->completion_deadline === null || now()->lessThan($job->completion_deadline) || ($job->poll_deadline !== null && now()->lessThan($job->poll_deadline)))) {
                return;
            }
            if ($job->state === $state && $job->reason === $reason && $updates === []) {
                return;
            }
            DB::table('print_jobs')->where('id', $id)->update($updates + ['state' => $state, 'reason' => $reason, 'updated_at' => $this->timestamp()]);
            $job->state = $state;
            $job->reason = $reason;
            $this->event($job, $detail);
        });
    }

    /** @return array<string, mixed> */
    private function observe(\stdClass $printer): array
    {
        try {
            $result = app(PrinterBackend::class)->check((array) $printer);
            $result['reason'] = $result['ready'] ? 'printer_ready' : 'printer_not_ready';
        } catch (Throwable $failure) {
            $result = ['ready' => false, 'reason' => $failure instanceof PrintFailure ? $failure->reason : 'internal_print_error'];
        }
        $at = $this->timestamp();
        $document = CanonicalJson::encode(['schema_version' => 'printer-check-1.0', 'printer_id' => $printer->id, 'backend' => $printer->backend, 'at' => $at, 'result' => $result]);
        DB::table('printer_checks')->insert(['id' => (string) Str::ulid(), 'printer_id' => $printer->id, 'document' => $document, 'content_hash' => hash('sha256', $document), 'recorded_at' => $at]);

        return $result;
    }

    /** @param array<string, mixed> $result */
    private function finish(string $id, string $state, string $reason, array $result = []): void
    {
        DB::transaction(function () use ($id, $state, $reason, $result): void {
            $job = DB::table('print_jobs')->where('id', $id)->lockForUpdate()->first();
            if ($job === null || $job->state !== 'submitting') {
                return;
            }
            $job->state = $state;
            $job->reason = $reason;
            $job->external_job_id = $result['external_job_id'] ?? null;
            DB::table('print_jobs')->where('id', $id)->update(['state' => $state, 'reason' => $reason, 'external_job_id' => $job->external_job_id, 'completion_deadline' => now()->addMinutes(30)->format('Y-m-d H:i:s.v'), 'updated_at' => $this->timestamp()]);
            $this->event($job, $result);
        });
    }

    /** @param array<string, mixed> $detail */
    private function event(\stdClass $job, array $detail = []): void
    {
        $at = $this->timestamp();
        $document = CanonicalJson::encode(['schema_version' => 'print-event-1.0', 'job_id' => $job->id, 'printer_id' => $job->printer_id, 'artifact_id' => $job->artifact_id, 'observation_run_id' => $job->observation_run_id, 'document_hash' => $job->document_hash, 'byte_count' => $job->byte_count, 'state' => $job->state, 'reason' => $job->reason, 'at' => $at, 'detail' => $detail]);
        DB::table('print_events')->insert(['id' => (string) Str::ulid(), 'print_job_id' => $job->id, 'document' => $document, 'content_hash' => hash('sha256', $document), 'recorded_at' => $at]);
        if ($job->observation_run_id !== null) {
            app(VnishBenchAgent::class)->event('print job', $job->observation_run_id, [
                'job_id' => $job->id, 'printer_id' => $job->printer_id, 'state' => $job->state,
                'reason' => $job->reason, 'external_job_id' => $job->external_job_id,
            ]);
        }
    }

    private function printer(string $id): \stdClass
    {
        $row = DB::table('printers')->where('id', $id)->first();
        abort_unless($row !== null, 404);

        return $row;
    }

    private function freezeObservationPdf(string $run): void
    {
        $row = DB::table('observation_runs')->where('id', $run)->where('mode', 'live')->first(['report', 'print_pdf', 'bench_slot_id', 'print_ready']);
        abort_unless($row !== null && is_string($row->report), 404);
        if ($row->bench_slot_id !== null && ! $row->print_ready) {
            throw ValidationException::withMessages(['print' => 'A bench sheet requires serial, sticker rating, owner, and verified closeout before printing.']);
        }
        if ($row->print_pdf !== null) {
            return;
        }
        $report = json_decode($row->report, true, 32, JSON_THROW_ON_ERROR);
        $text = htmlspecialchars(ObservationText::read($report), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $pdf = new Dompdf(app(PdfReport::class)->options());
        $pdf->setPaper('A4');
        $pdf->loadHtml('<meta charset="UTF-8"><style>body{font-family:DejaVu Sans;font-size:9pt}div{white-space:pre-wrap;word-wrap:break-word}</style><div>'.$text.'</div>');
        $pdf->render();
        DB::table('observation_runs')->where('id', $run)->whereNull('print_pdf')->update(['print_pdf' => base64_encode($pdf->output())]);
    }

    public function visibleJob(string $id): ?\stdClass
    {
        return DB::table('print_jobs')->join('printers', 'printers.id', '=', 'print_jobs.printer_id')
            ->where('print_jobs.id', $id)
            ->when(! app()->environment('testing'), fn ($query) => $query->where('printers.backend', 'direct_ipp')->whereNull('print_jobs.artifact_id'))
            ->first(['print_jobs.*']);
    }

    public function jobArtifact(\stdClass $job): string
    {
        abort_if($job->artifact_id === null && $job->observation_run_id === null, 404);
        $bytes = $this->bytes($job->artifact_id, $job->observation_run_id);
        abort_unless(hash_equals($job->document_hash, hash('sha256', $bytes)), 409);

        return $bytes;
    }

    private function bytes(?string $artifactId, ?string $observationRun): string
    {
        if ($observationRun !== null) {
            $payload = DB::table('observation_runs')->where('id', $observationRun)->where('mode', 'live')->value('print_pdf');
            $bytes = is_string($payload) ? base64_decode($payload, true) : false;
        } elseif ($artifactId === null) {
            $bytes = file_get_contents(resource_path('printing/test-page.pdf'));
        } else {
            $artifact = DB::table('report_artifacts')->where('id', $artifactId)->first();
            abort_unless($artifact !== null && $artifact->format === 'pdf', 404);
            $bytes = app(ReportArtifacts::class)->bytes($artifact);
        }
        if ($bytes === false || strlen($bytes) < 8 || strlen($bytes) > 16777216 || ! str_starts_with($bytes, '%PDF-')) {
            throw new PrintFailure('document_integrity_failed');
        }

        return $bytes;
    }

    private function timestamp(): string
    {
        return now()->format('Y-m-d H:i:s.v');
    }
}
