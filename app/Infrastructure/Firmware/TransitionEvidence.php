<?php

namespace App\Infrastructure\Firmware;

use App\Domain\CanonicalJson;
use App\Domain\TargetManifest;
use App\Domain\WorkflowFailure;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Throwable;

final class TransitionEvidence
{
    public const VERSION = 'firmware-audit-1.0';

    /** @return array<string, string> */
    public static function policy(): array
    {
        return ['artifact_class' => 'redacted-firmware-transition', 'retention' => 'retain-with-workflow', 'redaction' => 'firmware-audit-allowlist-1.0', 'access' => 'authenticated-workflow-approval'];
    }

    /** @param array<mixed> $document
     * @return array<mixed>
     */
    public static function redact(array $document): array
    {
        $safe = [];
        $keys = explode(' ', 'schema_version driver_version adapter_version parser_version mode state code no_effect recovery action retryable stages stage evidence ref sha256 source_class started_at_ms finished_at_ms recorded_at attempt not_before_ms deadline_ms observed_at_ms classification actor_id historical_attempt observation_result manifest_id workflow_id job_id policy artifact_class retention redaction access plan request target destination intermediate source provenance origin_ref notices_ref reviewed_by approved model control_board family version distributor confidence configuration settings pools ignore_broken_sensors ignore_broken_fans pools_hash settings_hash identity firmware boot_complete capabilities agent_evidence expected mac_address serial_number controller_id ip_address firmware_family firmware_version id workflow_version miner_id chassis_id site_id slot_id payload_hash created_at_ms expires_at_ms idempotency_key lease mac_fence slot_fence acknowledged tool tool_version tool_sha256 arguments operation concurrency target_file artifact_hash artifacts stdout_ref stderr_ref exit_code reboot_observed result_hash firmware_result observation runtime_status artifact data replayed api_version agent_version correlation_id error mining paused not_before_ms deadline_ms stream content redaction_policy readback elapsed_ms completed_stages execution_key invocation_sha256 outcome plan_hash name redistribution models control_boards operations source_versions verification_method stock braiins vnish live_enabled hardware_validated max_execution_ms');
        foreach ($document as $key => $value) {
            if (is_string($key) && (! in_array($key, $keys, true) || preg_match('/password|credential|secret|token|url|environment|stdout$|stderr$|worker|username/i', $key))) {
                continue;
            } elseif ($key === 'pools' && is_array($value) && $value !== []) {
                $safe[$key] = '[REDACTED]';
            } elseif ($key === 'content') {
                $safe[$key] = in_array($value, ['', 'synthetic: success', 'synthetic: failure', 'synthetic: interrupted', 'synthetic: timeout', 'synthetic: ambiguous'], true) ? $value : '[redacted]';
            } elseif (is_array($value)) {
                $safe[$key] = self::redact($value);
            } elseif (is_string($value) && (strlen($value) > 256 || ! preg_match('/\A[A-Za-z0-9_.:\/\-]*\z/D', $value) || preg_match('/(?:https?|stratum[^:]*):|bearer|sk-proj-/i', $value))) {
                $safe[$key] = '[REDACTED]';
            } elseif (is_string($value) || is_int($value) || is_bool($value) || is_float($value) || $value === null) {
                $safe[$key] = $value;
            } else {
                $safe[$key] = '[REDACTED]';
            }
        }

        return $safe;
    }

    /** @return array<string, mixed> */
    public static function timeline(string $workflowId): array
    {
        $attempts = [];
        try {
            foreach (DB::table('target_manifests')->where('workflow_id', $workflowId)->where('document->action', 'firmware')->orderBy('created_at')->orderBy('id')->get() as $manifest) {
                $target = json_decode($manifest->document, true, flags: JSON_THROW_ON_ERROR);
                TargetManifest::validate($target);
                if ($target['id'] !== $manifest->id || $target['workflow_id'] !== $workflowId || ! hash_equals(TargetManifest::sign($target, (string) config('app.key')), $manifest->signature)) {
                    throw new WorkflowFailure('invalid_manifest');
                }
                $plan = json_decode(Crypt::decryptString($manifest->encrypted_payload), true, flags: JSON_THROW_ON_ERROR);
                if (! hash_equals(TargetManifest::payloadHash($plan, (string) config('app.key')), $target['payload_hash'])) {
                    throw new WorkflowFailure('invalid_manifest');
                }
                if ($plan !== []) {
                    (new FakeDriver)->validate($target, $plan);
                }
                $attempt = DB::table('target_attempts')->where('manifest_id', $manifest->id)->first();
                $events = [];
                foreach (DB::table('target_evidence')->where('manifest_id', $manifest->id)->orderBy('sequence')->get() as $event) {
                    $body = self::document($event);
                    $events[] = ['id' => $event->id, 'sequence' => $event->sequence, 'phase' => $event->phase, 'recorded_at' => $event->recorded_at, 'sha256' => hash('sha256', CanonicalJson::encode($body)), 'retained_sha256' => $event->content_hash, 'document' => $body];
                }
                $attempts[] = ['manifest_id' => $manifest->id, 'actor_id' => $target['authorization']['actor_id'], 'target' => self::redact($target), 'destination' => self::redact($target['destination']), 'plan' => self::redact($plan), 'state' => $attempt->state ?? 'planned', 'code' => $attempt->code ?? null, 'started_at' => $attempt->started_at ?? null, 'deadline_at' => $attempt->deadline_at ?? null, 'finished_at' => $attempt->finished_at ?? null, 'events' => $events];
            }
        } catch (Throwable $failure) {
            throw new WorkflowFailure('invalid_manifest', previous: $failure);
        }

        return ['schema_version' => self::VERSION, 'workflow_id' => $workflowId, 'policy' => self::policy(), 'attempts' => $attempts];
    }

    /** @return array<string, mixed> */
    public static function bundle(string $workflowId): array
    {
        $bundle = self::timeline($workflowId);
        $artifacts = [];
        self::references($bundle, $workflowId, $artifacts);
        ksort($artifacts);
        $bundle['artifacts'] = array_values($artifacts);
        $bundle['bundle_sha256'] = hash('sha256', CanonicalJson::encode($bundle));

        return $bundle;
    }

    /** @return array<mixed> */
    private static function document(\stdClass $row): array
    {
        if (! hash_equals(hash('sha256', $row->document), $row->content_hash)) {
            throw new WorkflowFailure('invalid_manifest');
        }
        $document = json_decode($row->document, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($document)) {
            throw new WorkflowFailure('invalid_manifest');
        }

        return self::redact($document);
    }

    /** @param array<mixed> $document
     * @param  array<string, array<string, mixed>>  $artifacts
     */
    private static function references(array $document, string $workflowId, array &$artifacts): void
    {
        $ref = $document['ref'] ?? null;
        if (is_string($ref) && str_starts_with($ref, 'target-read-artifacts/')) {
            if (! preg_match('/\Atarget-read-artifacts\/[0-9A-HJKMNP-TV-Z]{26}\z/D', $ref) || ! is_string($document['sha256'] ?? null)) {
                throw new WorkflowFailure('invalid_manifest');
            }
            $row = DB::table('target_read_artifacts')->where('id', basename($ref))->where('workflow_id', $workflowId)->first();
            if ($row === null || ! hash_equals($row->content_hash, $document['sha256'])) {
                throw new WorkflowFailure('invalid_manifest');
            }
            $body = self::document($row);
            if (! isset($artifacts[$ref])) {
                $artifacts[$ref] = ['ref' => $ref, 'operation' => $row->operation, 'recorded_at' => $row->recorded_at, 'sha256' => hash('sha256', CanonicalJson::encode($body)), 'retained_sha256' => $row->content_hash, 'document' => $body];
                self::references($body, $workflowId, $artifacts);
            }
        }
        foreach ($document as $value) {
            if (is_array($value)) {
                self::references($value, $workflowId, $artifacts);
            }
        }
    }
}
