<?php

namespace App\Domain;

use InvalidArgumentException;

final class ReportData
{
    public const VERSION = 'report-data-1.0';

    public const TEXT = 'report-text-1.0';

    public const PDF = 'report-pdf-1.0';

    /** @return array{state: string, value: mixed} */
    public static function field(mixed $value, string $missing = 'unknown'): array
    {
        return ['state' => $value === null ? $missing : 'known', 'value' => $value];
    }

    /** A timestamp cannot prove ordering within a millisecond.
     * @param  array<string, mixed>|null  $row
     * @return array{facts: array<string, mixed>, source: array<string, mixed>}
     */
    public static function factsAt(?array $row, string $at): array
    {
        $fields = ['sticker_model', 'sticker_hashrate_ths', 'owner', 'visual_condition'];
        if ($row === null || $row['recorded_at'] === $at) {
            $missing = $row === null ? 'unknown' : 'unavailable';

            return ['facts' => array_fill_keys($fields, self::field(null, $missing)), 'source' => self::field(null, $missing)];
        }
        if ($row['recorded_at'] > $at || $row['schema_version'] !== ChassisFactsData::VERSION) {
            throw new InvalidArgumentException('Invalid as-of physical facts.');
        }
        ChassisFactsData::validate($row['facts']);

        return ['facts' => array_map(fn ($value) => self::field($value), $row['facts']), 'source' => self::field($row)];
    }

    /** @param array<string, mixed> $data */
    public static function validate(array $data): void
    {
        self::keys($data, ['schema_version', 'templates', 'report_id', 'workflow_id', 'version', 'issued_at', 'supersedes_id', 'change', 'run', 'identity', 'physical_facts', 'physical_source', 'profile', 'firmware', 'configuration', 'evaluation', 'components', 'evidence', 'print', 'safety', 'internal']);
        self::keys($data['templates'], ['text', 'pdf']);
        if ($data['schema_version'] !== self::VERSION || $data['templates']['text'] !== self::TEXT || $data['templates']['pdf'] !== self::PDF) {
            throw new InvalidArgumentException('Unsupported report schema or template.');
        }
        foreach (['report_id', 'workflow_id'] as $key) {
            self::id($data[$key]);
        }
        if (! is_int($data['version']) || $data['version'] < 1 || ($data['version'] === 1) !== ($data['supersedes_id'] === null)) {
            throw new InvalidArgumentException('Invalid report lineage.');
        }
        if ($data['supersedes_id'] !== null) {
            self::id($data['supersedes_id']);
            if ($data['supersedes_id'] === $data['report_id']) {
                throw new InvalidArgumentException('A report cannot supersede itself.');
            }
        }
        self::timestamp($data['issued_at']);
        self::keys($data['run'], ['outcome', 'reason', 'result_at']);
        self::timestamp($data['run']['result_at']);
        if (! in_array($data['run']['outcome'], ['PASS', 'FAIL', 'BLOCKED', 'ABORTED', 'CONTAMINATED'], true) || ! is_string($data['run']['reason']) || $data['run']['reason'] === '') {
            throw new InvalidArgumentException('A frozen terminal outcome and reason are required.');
        }
        self::keys($data['change'], ['kind', 'actor', 'reason', 'at', 'fields']);
        self::timestamp($data['change']['at']);
        if (! in_array($data['change']['kind'], ['initial', 'safety', 'correction'], true) || ! is_string($data['change']['reason']) || trim($data['change']['reason']) === '' || ! is_array($data['change']['fields']) || ! array_is_list($data['change']['fields']) || array_diff($data['change']['fields'], ['sticker_model', 'sticker_hashrate_ths', 'owner', 'visual_condition'])) {
            throw new InvalidArgumentException('Invalid report change.');
        }
        if ($data['change']['kind'] === 'correction') {
            self::keys($data['change']['actor'], ['id', 'name']);
            if (! is_int($data['change']['actor']['id']) || $data['change']['actor']['id'] < 1 || ! is_string($data['change']['actor']['name']) || $data['change']['fields'] === []) {
                throw new InvalidArgumentException('Corrections require attribution and changed physical fields.');
            }
        } elseif ($data['change']['actor'] !== null || $data['change']['fields'] !== []) {
            throw new InvalidArgumentException('Unexpected correction attribution.');
        }
        self::keys($data['identity'], ['miner_id', 'chassis_id', 'controller_id', 'mac_address', 'serial_number', 'model']);
        foreach (['miner_id', 'chassis_id', 'controller_id'] as $key) {
            if ($data['identity'][$key] !== null) {
                self::id($data['identity'][$key]);
            }
        }
        foreach (['mac_address', 'serial_number', 'model'] as $key) {
            self::value($data['identity'][$key]);
        }
        self::keys($data['physical_facts'], ['sticker_model', 'sticker_hashrate_ths', 'owner', 'visual_condition']);
        foreach ($data['physical_facts'] as $field) {
            self::value($field);
        }
        ChassisFactsData::validate(array_map(fn ($field) => $field['value'], $data['physical_facts']));
        self::value($data['physical_source']);
        self::keys($data['profile'], ['id', 'version', 'schema_version', 'sha256', 'test_policy']);
        self::id($data['profile']['id']);
        self::hash($data['profile']['sha256']);
        $legacy = $data['profile']['schema_version'] === '1' && in_array($data['run']['outcome'], ['ABORTED', 'BLOCKED'], true) && $data['evaluation']['state'] !== 'known';
        if (! is_int($data['profile']['version']) || $data['profile']['version'] < 1 || ! is_string($data['profile']['schema_version']) || ! is_array($data['profile']['test_policy']) || (! $legacy && ! is_string($data['profile']['test_policy']['version'] ?? null))) {
            throw new InvalidArgumentException('Invalid frozen profile version.');
        }
        self::keys($data['firmware'], ['family', 'version']);
        foreach ($data['firmware'] as $field) {
            self::value($field);
        }
        foreach (['configuration', 'evaluation', 'print'] as $key) {
            self::value($data[$key]);
        }
        if ($data['evaluation']['state'] === 'known') {
            $evaluation = $data['evaluation']['value'];
            if (! is_array($evaluation) || ! in_array($evaluation['evaluator_version'] ?? null, ['evaluator-1.0', 'evaluator-1.1', 'evaluator-1.2', 'evaluator-1.3'], true) || ($evaluation['result']['outcome'] ?? null) !== $data['run']['outcome'] || ! is_array($evaluation['result']['faults'] ?? null) || ! is_array($evaluation['result']['summaries'] ?? null) || ! is_array($evaluation['input_refs'] ?? null) || ! is_array($evaluation['inputs']['timing'] ?? null)) {
                throw new InvalidArgumentException('Invalid frozen evaluation.');
            }
        } elseif (! in_array($data['run']['outcome'], ['ABORTED', 'BLOCKED'], true)) {
            throw new InvalidArgumentException('This outcome requires a saved evaluation.');
        }
        self::keys($data['safety'], ['state', 'reason', 'event']);
        if (! in_array($data['safety']['state'], ['pending', 'running', 'verified_stopped', 'attention_required', 'unavailable', 'not_applicable'], true) || ! is_string($data['safety']['reason']) || ! is_array($data['components']) || ! array_is_list($data['components']) || ! is_array($data['internal'])) {
            throw new InvalidArgumentException('Invalid report evidence state.');
        }
        foreach ($data['components'] as $component) {
            if (! is_array($component) || ($component['schema_version'] ?? null) !== ComponentEvidence::VERSION || ! in_array($component['parser_version'] ?? null, ['asicrs-components-1.0', 'asicrs-components-1.1', 'asicrs-components-1.2', 'asicrs-components-1.3', 'asicrs-components-1.4', 'asicrs-components-1.5'], true) || ! is_array($component['facts'] ?? null)) {
                throw new InvalidArgumentException('Unsupported saved component schema or parser.');
            }
        }
        if (! is_array($data['evidence']) || ! array_is_list($data['evidence']) || $data['evidence'] === []) {
            throw new InvalidArgumentException('Source references are required.');
        }
        self::references($data);
        if (strlen(CanonicalJson::encode($data)) > 4194304) {
            throw new InvalidArgumentException('Report snapshot exceeds four MiB.');
        }
    }

    /** Customer data is constructed from approved fields, including nested fields.
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function project(array $data, string $audience): array
    {
        self::validate($data);
        if ($audience === 'internal') {
            return $data;
        }
        if ($audience !== 'customer') {
            throw new InvalidArgumentException('Unknown report audience.');
        }
        $projected = array_intersect_key($data, array_flip(['schema_version', 'templates', 'report_id', 'workflow_id', 'version', 'issued_at', 'supersedes_id', 'run', 'firmware', 'print']));
        $projected['identity'] = array_intersect_key($data['identity'], array_flip(['mac_address', 'serial_number', 'model']));
        $projected['physical_facts'] = array_intersect_key($data['physical_facts'], array_flip(['sticker_model', 'sticker_hashrate_ths']));
        $projected['profile'] = array_intersect_key($data['profile'], array_flip(['id', 'version', 'sha256']));
        $projected['profile']['test_version'] = isset($data['profile']['test_policy']['version']) ? $data['profile']['test_policy']['version'] : self::field(null, 'unavailable');
        $projected['change'] = ['kind' => $data['change']['kind'], 'at' => $data['change']['at']];
        $projected['safety'] = array_intersect_key($data['safety'], array_flip(['state', 'reason']));
        $event = $data['safety']['event'];
        if (is_array($event) && isset($event['reading'])) {
            $projected['safety']['reading'] = array_intersect_key($event['reading'], array_flip(['observed_at_ms', 'runtime', 'capabilities', 'hashrate_ths', 'power_w', 'fan_rpm']));
        }
        $projected['configuration'] = $data['configuration']['state'] === 'known' ? self::field(array_intersect_key($data['configuration']['value'], array_flip(['verified', 'reason']))) : $data['configuration'];
        $projected['evaluation'] = $data['evaluation'];
        if ($data['evaluation']['state'] === 'known') {
            $evaluation = $data['evaluation']['value'];
            $faults = array_map(fn ($fault) => array_intersect_key($fault, array_flip(['code', 'severity', 'component', 'terminal', 'classification'])), $evaluation['result']['faults']);
            $summaries = [];
            foreach (['hashrate_ths', 'rolling_hashrate_ths', 'theoretical_hashrate_ths', 'power_w', 'temperature_c'] as $metric) {
                if (isset($evaluation['result']['summaries'][$metric])) {
                    $summaries[$metric] = array_intersect_key($evaluation['result']['summaries'][$metric], array_flip(['count', 'average', 'final', 'minimum', 'maximum', 'standard_deviation', 'within_threshold_ms']));
                }
            }
            $timing = array_intersect_key($evaluation['inputs']['timing'], array_flip(['status', 'started_at_ms', 'startup_at_ms', 'stabilizing_at_ms', 'last_at_ms', 'continuous_ms', 'duration_seconds', 'required_ms', 'elapsed_ms']));
            $projected['evaluation'] = self::field(['evaluator_version' => $evaluation['evaluator_version'], 'summaries' => $summaries, 'faults' => $faults, 'timing' => $timing]);
        }
        $projected['components'] = [];
        foreach ($data['components'] as $component) {
            $facts = [];
            foreach ($component['facts'] ?? [] as $fact) {
                if (in_array($fact['field'], ['id', 'active', 'observed_chips', 'expected_chips', 'rpm', 'required', 'temperature'], true) && (is_numeric($fact['value']) || is_bool($fact['value']) || $fact['value'] === null)) {
                    $facts[] = array_intersect_key($fact, array_flip(['component', 'kind', 'field', 'state', 'value', 'unit']));
                }
            }
            $projected['components'][] = ['parser_version' => $component['parser_version'], 'facts' => $facts];
        }

        return $projected;
    }

    private static function value(mixed $field): void
    {
        self::keys($field, ['state', 'value']);
        if (! in_array($field['state'], ['known', 'unknown', 'unavailable', 'blocked', 'not_applicable'], true) || ($field['state'] === 'known') !== ($field['value'] !== null)) {
            throw new InvalidArgumentException('Invalid explicit value state.');
        }
    }

    /** @param list<string> $keys */
    private static function keys(mixed $value, array $keys): void
    {
        if (! is_array($value) || array_diff(array_keys($value), $keys) || array_diff($keys, array_keys($value))) {
            throw new InvalidArgumentException('Invalid report fields.');
        }
    }

    private static function id(mixed $id): void
    {
        if (! is_string($id) || ! preg_match('/^[0-7][0-9A-HJKMNP-TV-Z]{25}$/D', $id)) {
            throw new InvalidArgumentException('Invalid report identifier.');
        }
    }

    private static function hash(mixed $hash): void
    {
        if (! is_string($hash) || ! preg_match('/^[a-f0-9]{64}$/D', $hash)) {
            throw new InvalidArgumentException('Invalid report hash.');
        }
    }

    private static function timestamp(mixed $at): void
    {
        if (! is_string($at) || ! preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z$/D', $at) || ! \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s.v\Z', $at) || \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s.v\Z', $at)->format('Y-m-d\TH:i:s.v\Z') !== $at) {
            throw new InvalidArgumentException('Invalid frozen report timestamp.');
        }
    }

    private static function references(mixed $value): void
    {
        if (! is_array($value)) {
            return;
        }
        if (array_key_exists('ref', $value)) {
            self::keys($value, ['ref', 'sha256']);
            if (! is_string($value['ref']) || ! preg_match('#^(workflow-events|workflow-action-results|workflow-action-expirations|workflow-action-rejections|profile-versions|chassis-facts|test-evaluations|test-timing-events|telemetry-samples|component-evidence|telemetry-artifacts|target-read-artifacts|terminal-safety-events|report-corrections|report-versions)/[0-7][0-9A-HJKMNP-TV-Z]{25}$#D', $value['ref'])) {
                throw new InvalidArgumentException('Invalid report source reference.');
            }
            self::hash($value['sha256']);
        }
        foreach ($value as $child) {
            self::references($child);
        }
    }
}
