<?php

namespace App\Application;

use App\Domain\CanonicalJson;
use App\Domain\DestinationPolicy;
use App\Domain\DestinationPurpose;
use App\Infrastructure\Printing\PrinterBackend;
use App\Infrastructure\Printing\PrintFailure;
use App\Jobs\SubmitPrint;
use App\Models\User;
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
        $data = Validator::make($configuration, ['name' => 'required|string|max:255', 'backend' => 'required|in:replay,direct_ipp', 'uri' => 'required|string|max:1024', 'credential_ref' => 'nullable|in:primary', 'replay_scenario' => 'required|in:ready,unavailable,rejected,malformed,timeout'])->validate();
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
        $id = (string) Str::ulid();
        DB::table('printers')->insert($data + ['id' => $id, 'created_by' => $actor->getKey(), 'created_at' => $this->timestamp()]);

        return $id;
    }

    /** @return array<string, mixed> */
    public function check(User $actor, string $printerId): array
    {
        Gate::forUser($actor)->authorize('administrative-configuration');

        return $this->observe($this->printer($printerId));
    }

    public function request(User $actor, string $printerId, ?string $artifactId): string
    {
        Gate::forUser($actor)->authorize('print-submit');
        if ($artifactId === null) {
            Gate::forUser($actor)->authorize('administrative-configuration');
        } else {
            Gate::forUser($actor)->authorize('report-export');
        }
        $printer = $this->printer($printerId);
        $bytes = $this->bytes($artifactId);
        $hash = hash('sha256', $bytes);
        $key = hash('sha256', CanonicalJson::encode(['printer' => $printerId, 'artifact' => $artifactId, 'document_hash' => $hash, 'copies' => 1, 'policy' => 'explicit-pdf-1.0']));

        return DB::transaction(function () use ($actor, $printer, $artifactId, $bytes, $hash, $key): string {
            $id = (string) Str::ulid();
            $at = $this->timestamp();
            $created = DB::table('print_jobs')->insertOrIgnore(['id' => $id, 'printer_id' => $printer->id, 'artifact_id' => $artifactId, 'document_hash' => $hash, 'byte_count' => strlen($bytes), 'request_key' => $key, 'kind' => $artifactId === null ? 'test_page' : 'manual_report', 'state' => 'requested', 'reason' => 'operator_requested', 'requested_by' => $actor->getKey(), 'requested_at' => $at, 'updated_at' => $at]);
            $row = DB::table('print_jobs')->where('request_key', $key)->first();
            if ($created === 1) {
                $this->event($row, ['actor' => ['id' => $actor->getKey(), 'name' => $actor->getAttribute('name')], 'backend' => $printer->backend, 'copies' => 1, 'policy' => 'explicit-pdf-1.0']);
            }
            DB::afterCommit(fn () => SubmitPrint::dispatch($row->id));

            return $row->id;
        });
    }

    public function enqueue(): void
    {
        foreach (DB::table('print_jobs')->where('state', 'requested')->orderBy('id')->limit(100)->get() as $job) {
            SubmitPrint::dispatch($job->id);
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
            $bytes = $this->bytes($job->artifact_id);
            if (strlen($bytes) !== $job->byte_count || ! hash_equals($job->document_hash, hash('sha256', $bytes))) {
                throw new PrintFailure('document_integrity_failed');
            }
            $check = $this->observe($printer);
            if (! $check['ready']) {
                throw new PrintFailure($check['reason']);
            }
            $writing = true;
            $result = app(PrinterBackend::class)->submit((array) $printer, 'asic-testbench-'.$job->id, $bytes);
            $this->finish($id, 'accepted', 'printer_accepted', $result);
        } catch (Throwable $failure) {
            $reason = $failure instanceof PrintFailure ? $failure->reason : 'internal_print_error';
            $this->finish($id, $writing && $reason !== 'job_rejected' ? 'unknown' : 'failed', $reason);
        }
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
            DB::table('print_jobs')->where('id', $id)->update(['state' => $state, 'reason' => $reason, 'external_job_id' => $job->external_job_id, 'updated_at' => $this->timestamp()]);
            $this->event($job, $result);
        });
    }

    /** @param array<string, mixed> $detail */
    private function event(\stdClass $job, array $detail = []): void
    {
        $at = $this->timestamp();
        $document = CanonicalJson::encode(['schema_version' => 'print-event-1.0', 'job_id' => $job->id, 'printer_id' => $job->printer_id, 'artifact_id' => $job->artifact_id, 'document_hash' => $job->document_hash, 'byte_count' => $job->byte_count, 'state' => $job->state, 'reason' => $job->reason, 'at' => $at, 'detail' => $detail]);
        DB::table('print_events')->insert(['id' => (string) Str::ulid(), 'print_job_id' => $job->id, 'document' => $document, 'content_hash' => hash('sha256', $document), 'recorded_at' => $at]);
    }

    private function printer(string $id): \stdClass
    {
        $row = DB::table('printers')->where('id', $id)->first();
        abort_unless($row !== null, 404);

        return $row;
    }

    private function bytes(?string $artifactId): string
    {
        if ($artifactId === null) {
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
