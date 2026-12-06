<?php

namespace App\Domain;

use JsonException;
use stdClass;

final class ObservationDiagnosticPolicy
{
    public const VERSION = 'observe-export-1';

    private const STATES = ['mining', 'running', 'active', 'stopped', 'idle', 'initializing', 'starting', 'tuning', 'failure', 'failed', 'error', 'fault', 'inactive', 'lost', 'disabled', 'working', 'normal', 'available', 'unsupported', 'unavailable'];

    private const OBSERVATION_OUTCOMES = ['OBSERVATION_STOPPED', 'OBSERVATION_INCOMPLETE', 'DIAGNOSTIC_COMPLETE', 'OBSERVATION_COMPLETE'];

    private const BENCH_OUTCOMES = ['PASS', 'FAIL', 'UNRATED', 'BLOCKED', 'ABORTED', 'UNSUPPORTED'];

    private const ACTIONS = ['bench_Start_clicked', 'bench_Start_refused', 'bench_Abort_clicked', 'bench_Stop_verification_clicked', 'bench_test_scheduled', 'bench_mutation_intent_persisted', 'bench_step_claimed', 'bench_step_result', 'bench_identity_refused', 'bench_identity_verified_and_leased', 'bench_reading_saved', 'bench_step_failed', 'bench_outcome_determined', 'bench_closeout_recorded', 'bench_agent_request', 'bench_agent_response', 'bench_agent_error', 'bench_miner_request', 'bench_miner_response', 'bench_report_opened', 'bench_print_job', 'bench_observation_diagnostics_previewed', 'bench_observation_diagnostics_requested'];

    private const ERROR_CODES = [
        'unsupported', 'unavailable', 'auth_failed', 'destination_denied', 'unknown_firmware', 'timeout',
        'pools_config_unsupported', 'pool_write_failed', 'agent_internal_error', 'invalid_agent_url',
        'response_too_large', 'malformed_response', 'invalid_request', 'invalid_address', 'invalid_scope', 'range_too_large',
        'agent_unconfigured', 'agent_response_invalid', 'agent_response_too_large', 'authentication_failed',
        'identity_changed', 'identity_unverified', 'invalid_board_evidence', 'interrupted_step', 'invalid_command',
        'invalid_fences', 'lease_or_identity_lost', 'pool_readback_mismatch', 'incomplete_pool_configuration',
        'sensor_setting_unavailable', 'sensor_readback_mismatch', 'invalid_pool_configuration', 'pool_credential_unavailable',
        'settings_acknowledgement_invalid', 'miner_unavailable', 'miner_request_rejected', 'miner_response_invalid', 'agent_network_unconfigured',
    ];

    private const FAULT_SEVERITIES = ['error', 'errored', 'critical', 'fatal', 'failure', 'failed', 'fault'];

    private int $omittedFields = 0;

    private readonly string $key;

    public function __construct()
    {
        $this->key = random_bytes(32);
    }

    public function omittedFields(): int
    {
        return $this->omittedFields;
    }

    public function alias(string $type, string $value): string
    {
        return $type.'-'.substr(hash_hmac('sha256', $type.':'.$value, $this->key), 0, 24);
    }

    public function network(mixed $value): ?string
    {
        $packed = is_string($value) ? @inet_pton($value) : false;

        return $packed === false ? null : $this->alias('network', $packed);
    }

    public static function version(mixed $value): ?string
    {
        return is_string($value) && preg_match('/\A(?:development|[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3}(?:-dev\.[0-9]{1,4})?)\z/', $value) ? $value : null;
    }

    public static function object(?string $json): ?stdClass
    {
        try {
            $value = $json === null ? null : json_decode($json, false, 16, JSON_THROW_ON_ERROR);

            return $value instanceof stdClass ? $value : null;
        } catch (JsonException) {
            return null;
        }
    }

    /** @return array<string,mixed>|null */
    public function report(stdClass $report, stdClass $run): ?array
    {
        $bench = $run->bench_slot_id !== null;
        $outcomes = $bench ? self::BENCH_OUTCOMES : self::OBSERVATION_OUTCOMES;
        if (($report->id ?? null) !== $run->id || ($report->mode ?? null) !== $run->mode ||
            ($report->schema_version ?? null) !== ($bench ? 2 : 1) || ! in_array($report->outcome ?? null, $outcomes, true) ||
            ($bench && ($run->bench_protocol !== BenchTiming::VERSION || ($report->protocol ?? null) !== $run->bench_protocol)) ||
            (! $bench && ($report->qualifying_pass ?? false) !== false)) {
            return null;
        }

        return $this->project($report, ($bench ? ['protocol' => [BenchTiming::VERSION]] : []) + [
            'schema_version' => 'int', 'version' => 'version', 'address' => 'network',
            'requested_seconds' => 'int', 'elapsed_seconds' => 'int', 'outcome' => $outcomes, 'qualifying_pass' => 'bool',
            'owner' => 'customer', 'customer' => 'customer', 'rating' => 'number', 'measured_samples' => 'int',
            'identity' => 'identity',
        ], ['id', 'mode', 'started_at', 'ended_at', 'samples', 'readback', 'text_report', 'timezone', 'safety', 'qualification', 'reason', 'errors']);
    }

    /** @return array<string,mixed>|null */
    public function sample(stdClass $data, bool $bench): ?array
    {
        if ($bench ? ! in_array($data->phase ?? null, ['warm_up', 'measuring', 'closeout'], true) :
            ! in_array($data->adapter ?? null, ['s21-cgminer-read-1.0', 's21-cgminer-read-1.1', 'asic-rs-0.8.11'], true)) {
            return null;
        }

        return $this->project($data, [
            'adapter' => ['s21-cgminer-read-1.0', 's21-cgminer-read-1.1', 'asic-rs-0.8.11'],
            'model' => 'model', 'mac' => 'mac', 'serial' => 'serial', 'address' => 'network', 'pool_worker' => 'worker',
            'firmware_version' => 'version', 'firmware_build' => 'build',
            'phase' => ['warm_up', 'measuring', 'closeout'], 'hashrate_ths' => 'number', 'expected_hashrate_ths' => 'number',
            'power_w' => 'number', 'efficiency' => 'number',
            'average_temperature_c' => 'number', 'fluid_temperature_c' => 'number', 'outlet_fluid_temperature_c' => 'number',
            'accepted' => 'number', 'rejected' => 'number', 'uptime_seconds' => 'number', 'hardware_errors' => 'int',
            'runtime_seconds' => 'int', 'mining_seconds' => 'int', 'restart_count' => 'int', 'active_pool' => 'bool',
            'is_mining' => 'bool', 'supports_pools_config' => 'bool', 'messages_truncated' => 'bool',
            'reported_state' => self::STATES, 'summary_state' => self::STATES, 'fault_light' => 'bool',
            'boards' => 'boards', 'fans' => 'fans', 'fans_rpm' => 'rpm', 'pools' => 'pools',
        ], ['compatibility', 'faults', 'messages', 'make', 'firmware', 'firmware_family', 'api_version', 'hostname', 'control_board', 'operating_state']);
    }

    /** @return array<string,mixed>|null */
    public function event(string $action, stdClass $event): ?array
    {
        if (! in_array($action, self::ACTIONS, true) || ! ($event->detail ?? null) instanceof stdClass) {
            return null;
        }

        return ['action' => $action] + $this->project($event->detail, [
            'address' => 'network', 'mac' => 'mac', 'serial' => 'serial', 'model' => 'model',
            'owner' => 'customer', 'customer' => 'customer', 'pool_worker' => 'worker',
            'error_code' => self::ERROR_CODES, 'outcome' => self::BENCH_OUTCOMES, 'http_status' => 'int',
            'bytes' => 'int', 'elapsed_ms' => 'int', 'duration_seconds' => 'int', 'hashrate_ths' => 'number',
            'measured_seconds' => 'int', 'runtime_seconds' => 'int', 'mining_seconds' => 'int', 'below_target_samples' => 'int',
            'method' => ['GET', 'POST', 'TCP'], 'phase' => ['warm_up', 'measuring', 'closeout'],
            'operation' => ['identify', 'prepared', 'verify_preparation', 'pools', 'sensors', 'restart', 'reboot', 'resume', 'sample', 'pause', 'verify_stop'],
            'stage' => ['identify', 'pools', 'sensors', 'restart', 'reboot', 'verify_preparation', 'resume', 'warm_up', 'measuring', 'pause', 'verify_stop', 'complete'],
            'safety_state' => ['verified_stopped', 'left_running', 'attention', 'no_effect'],
            'print_ready' => 'bool',
        ], ['utc', 'operator_id', 'slot', 'attempt', 'sample_id', 'error_type', 'endpoint', 'faults', 'reason', 'categories', 'from_utc_inclusive', 'until_utc_exclusive']);
    }

    public function error(mixed $value): ?string
    {
        if ($value === null || in_array($value, self::ERROR_CODES, true)) {
            return $value;
        }

        $this->omittedFields++;

        return 'unrecognized_error';
    }

    /** @return list<string> */
    public function faults(?stdClass $data): array
    {
        $faults = [];
        foreach (['errors' => $data->errors ?? [], 'faults' => $data->faults ?? [], 'messages' => $data->messages ?? []] as $source => $messages) {
            if (! is_array($messages) || count($messages) > 32) {
                $this->omittedFields++;

                continue;
            }
            foreach ($messages as $message) {
                if ($message instanceof stdClass) {
                    $severity = $message->severity ?? $message->level ?? null;
                    if (($source === 'messages' || property_exists($message, 'severity') || property_exists($message, 'level'))
                        && (! is_string($severity) || ! in_array(strtolower(trim($severity)), self::FAULT_SEVERITIES, true))) {
                        continue;
                    }
                    $rawMessage = $message->message ?? $message->text ?? $message->description ?? null;
                } else {
                    $rawMessage = $message;
                }
                $faults[] = $this->fault($rawMessage) ?? 'unrecognized_fault';
            }
        }
        $boards = $data->boards ?? null;
        if (is_array($boards) && count($boards) <= 16) {
            foreach ($boards as $board) {
                if ($board instanceof stdClass && isset($board->reported_fault) && $board->reported_fault !== '') {
                    $fault = $this->fault($board->reported_fault) ?? 'unrecognized_fault';
                    if (is_int($board->chain ?? null) && $board->chain >= 1 && $board->chain <= 16) {
                        $fault = 'HB'.$board->chain.' '.$fault;
                    }
                    $faults[] = $fault;
                }
            }
        }

        return array_values(array_unique($faults));
    }

    private function fault(mixed $value): ?string
    {
        if (is_string($value) && strlen($value) <= 100 && preg_match(
            '/\A(?:(?:HB(?:[1-9]|1[0-6]) )?(?:failed to detect ASIC chips|thermal protection fault|fan protection fault|power protection fault|hashboard protection fault|firmware reported a board failure)|Fan (?:[1-9]|1[0-6]) lost|Firmware reported a lost fan|Firmware failure code [0-9]{1,6}|Firmware reported a critical error|Resume mining failed|Fewer than three hashboards were active|Hashrate below 90% of sticker rating)\z/i',
            $value
        ) === 1) {
            return $value;
        }

        $this->omittedFields++;

        return null;
    }

    /** @param array<string,string|list<string>> $rules
     * @param  list<string>  $excluded
     * @return array<string,mixed>
     */
    private function project(stdClass $source, array $rules, array $excluded = []): array
    {
        $values = get_object_vars($source);
        $this->omittedFields += count(array_diff_key($values, $rules, array_fill_keys($excluded, true)));
        $result = [];
        foreach (array_intersect_key($values, $rules) as $key => $value) {
            $result[$key] = $value === null ? null : $this->field($value, $rules[$key]);
            if ($value !== null && $result[$key] === null) {
                $this->omittedFields++;
            }
        }

        return $result;
    }

    /** @param string|list<string> $rule */
    private function field(mixed $value, string|array $rule): mixed
    {
        if (is_array($rule)) {
            return in_array($value, $rule, true) ? $value : null;
        }

        return match ($rule) {
            'position' => is_int($value) && $value >= 0 && $value < 16 ? $value : null,
            'chain' => is_int($value) && $value >= 1 && $value <= 16 ? $value : null,
            'int' => is_int($value) && abs($value) <= 1e12 ? $value : null,
            'number' => (is_int($value) || is_float($value)) && abs($value) <= 1e12 ? $value : null,
            'bool' => is_bool($value) ? $value : null,
            'version' => self::version($value),
            'build' => is_string($value) && preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}\z/', $value) ? $value : null,
            'model' => is_string($value) && strlen($value) <= 80 && preg_match(
                '/\A(?:(?:Bitmain )?(?:Antminer )?(?:[STLZDK][0-9]{1,2}[A-Za-z0-9+.-]{0,10})|(?:MicroBT )?WhatsMiner M[0-9]{2}[A-Za-z0-9+.-]{0,10}|(?:Canaan )?Avalon(?:Miner)? [A-Za-z0-9.-]{1,14}|(?:Bitaxe|Auradine|IceRiver|Goldshell) [A-Za-z0-9+.-]{1,16})(?: (?:Pro|XP|Hyd\.?|Hydro|Plus|Ultra|Mini|Max|SE|Imm\.?|[0-9]{2,3}T)){0,3}(?: \(Vnish [0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3}\))?\z/i',
                $value
            ) ? $value : null,
            'network' => $this->network($value),
            'mac' => is_string($value) && preg_match('/\A(?:[a-f0-9]{12}|(?:[a-f0-9]{2}[:-]){5}[a-f0-9]{2})\z/i', $value)
                ? $this->alias('mac', strtolower(str_replace([':', '-'], '', $value))) : null,
            'serial', 'customer', 'worker' => is_string($value) && strlen($value) <= 256 && trim($value) !== ''
                ? $this->alias($rule, $rule === 'worker' ? trim($value) : strtolower(trim($value))) : null,
            'identity' => $value instanceof stdClass ? $this->project($value, [
                'address' => 'network', 'label' => 'model', 'model' => 'model', 'mac' => 'mac', 'serial' => 'serial',
                'family' => ['vnish'], 'brand' => ['megaminer'], 'version' => 'version', 'board' => ['aml', 'bb', 'cv', 'stm', 'xil'],
                'unit' => ['GH/s', 'MH/s'], 'expected_boards' => 'int', 'chips_per_board' => 'int', 'power_metering' => 'bool',
                'supported' => 'bool', 'worker_suffix' => 'worker',
            ]) : null,
            'boards' => $this->rows($value, [
                'id' => 'chain', 'chain' => 'chain', 'position' => 'position', 'state' => self::STATES, 'reported_state' => self::STATES,
                'hashrate_ths' => 'number', 'expected_hashrate_ths' => 'number', 'active' => 'bool', 'tuned' => 'bool',
                'chips' => 'number', 'expected_chips' => 'int',
                'temperature_c' => 'number', 'pcb_temp_c' => 'number', 'chip_temp_c' => 'number',
                'inlet_chip_temp_c' => 'number', 'outlet_chip_temp_c' => 'number',
                'asic_count' => 'number', 'pcb' => 'temperature_range', 'chip' => 'temperature_range',
                'chip_indicators' => 'indicators', 'hardware_errors' => 'int', 'serial' => 'serial',
            ], ['reported_fault']),
            'temperature_range' => $value instanceof stdClass ? $this->project($value, ['min' => 'int', 'max' => 'int']) : null,
            'indicators' => $value instanceof stdClass ? $this->project($value, ['red' => 'int', 'orange' => 'int', 'grey' => 'int']) : null,
            'fans' => $this->rows($value, ['id' => 'position', 'rpm' => 'int', 'state' => self::STATES]),
            'rpm' => is_array($value) && count($value) <= 16 ? array_map(fn ($rpm) => $this->field($rpm, 'number'), $value) : null,
            'pools' => $this->rows($value, [
                'id' => 'position', 'position' => 'position', 'type' => ['UserPool', 'DevFeePool'], 'status' => self::STATES, 'configured_pool' => 'bool',
                'active' => 'bool', 'alive' => 'bool', 'accepted' => 'int', 'rejected' => 'int', 'stale' => 'int', 'worker' => 'worker', 'user' => 'worker',
            ], ['url']),
            default => null,
        };
    }

    /** @param array<string,string|list<string>> $rules
     * @param  list<string>  $excluded
     * @return list<array<string,mixed>>|null
     */
    private function rows(mixed $value, array $rules, array $excluded = []): ?array
    {
        if (! is_array($value) || count($value) > 16) {
            return null;
        }
        $rows = [];
        foreach ($value as $row) {
            if ($row instanceof stdClass) {
                $rows[] = $this->project($row, $rules, $excluded);
            } else {
                $this->omittedFields++;
            }
        }

        return $rows;
    }
}
