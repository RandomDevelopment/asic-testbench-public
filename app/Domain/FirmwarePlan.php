<?php

namespace App\Domain;

final class FirmwarePlan
{
    public const VERSION = 'firmware-driver-1.0';

    public const DRIVER = 'fake-firmware-1.0';

    public const MUTATIONS = ['restore_stock', 'install_destination', 'pool_replace', 'settings_apply'];

    /** @return array<string, mixed> */
    public static function capabilities(): array
    {
        return ['schema_version' => self::VERSION, 'driver_version' => self::DRIVER, 'mode' => 'synthetic', 'tool_version' => null, 'models' => ['S21'], 'control_boards' => ['synthetic-board'], 'source_versions' => ['stock' => ['synthetic-1.0'], 'braiins' => ['synthetic-1.0'], 'vnish' => ['synthetic-1.0']], 'destination_versions' => ['vnish' => ['synthetic-2.0']], 'credentials' => [], 'physical_preparation' => [], 'max_execution_ms' => 10000, 'reconciliation' => 'read-only', 'hardware_validated' => false];
    }

    /** @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public static function build(array $request): array
    {
        self::keys($request, ['schema_version', 'model', 'control_board', 'source', 'destination', 'intermediate', 'configuration']);
        if ($request['schema_version'] !== self::VERSION) {
            throw new WorkflowFailure('unsupported_version');
        }
        if ($request['model'] !== 'S21' || $request['control_board'] !== 'synthetic-board') {
            throw new WorkflowFailure('unsupported');
        }
        self::keys($request['source'], ['family', 'version', 'confidence', 'evidence']);
        $source = $request['source'];
        if (! in_array($source['family'], ['stock', 'braiins', 'vnish'], true) || $source['version'] !== 'synthetic-1.0' || $source['confidence'] !== 'confirmed') {
            throw new WorkflowFailure('unsupported');
        }
        self::evidence($source['evidence']);
        self::artifact($request['destination']);
        if ($request['destination']['family'] !== 'vnish' || $request['destination']['version'] !== 'synthetic-2.0') {
            throw new WorkflowFailure('unsupported');
        }
        if ($source['family'] === 'braiins') {
            self::artifact($request['intermediate']);
            if ($request['intermediate']['family'] !== 'stock' || $request['intermediate']['version'] !== 'synthetic-stock-1.0') {
                throw new WorkflowFailure('unsupported');
            }
        } elseif ($request['intermediate'] !== null) {
            throw new WorkflowFailure('unsupported');
        }
        self::keys($request['configuration'], ['pools', 'settings']);
        if (! is_array($request['configuration']['pools']) || ! is_array($request['configuration']['settings'])) {
            throw new WorkflowFailure('invalid_payload');
        }
        TargetManifest::payload('pool_replace', $request['configuration']['pools']);
        TargetManifest::payload('settings_apply', $request['configuration']['settings']);
        $stages = ['detect_source', 'validate_compatibility'];
        if ($request['intermediate'] !== null) {
            $stages = array_merge($stages, ['restore_stock', 'rediscover_stock', 'verify_stock']);
        }
        $stages = array_merge($stages, ['install_destination', 'rediscover_destination', 'verify_destination', 'pool_replace', 'settings_apply', 'verify_configuration']);

        return ['schema_version' => self::VERSION, 'driver_version' => self::DRIVER, 'request' => $request, 'stages' => $stages];
    }

    /** @param array<string, mixed> $plan */
    public static function validate(array $plan): void
    {
        self::keys($plan, ['schema_version', 'driver_version', 'request', 'stages']);
        if (! is_array($plan['request']) || CanonicalJson::encode($plan) !== CanonicalJson::encode(self::build($plan['request']))) {
            throw new WorkflowFailure('changed_plan');
        }
    }

    /** @param array<string, mixed> $artifact
     * @return array<string, mixed>
     */
    public static function destination(array $artifact): array
    {
        return array_intersect_key($artifact, array_flip(['ref', 'sha256', 'version', 'source_class', 'model', 'control_board']));
    }

    public static function evidence(mixed $evidence): void
    {
        self::keys($evidence, ['ref', 'sha256', 'source_class', 'parser_version']);
        if (! self::reference($evidence['ref']) || ! self::hash($evidence['sha256']) || $evidence['source_class'] !== 'synthetic' || ! self::identifier($evidence['parser_version'])) {
            throw new WorkflowFailure('malformed_result');
        }
    }

    public static function artifact(mixed $artifact): void
    {
        self::keys($artifact, ['schema_version', 'ref', 'sha256', 'family', 'distributor', 'version', 'source_class', 'model', 'control_board', 'provenance']);
        self::keys($artifact['provenance'], ['origin_ref', 'notices_ref', 'reviewed_by', 'policy', 'approved']);
        $provenance = $artifact['provenance'];
        if ($artifact['schema_version'] !== self::VERSION || ! self::reference($artifact['ref']) || ! self::hash($artifact['sha256']) || ! self::identifier($artifact['version']) || ! in_array($artifact['family'], ['stock', 'vnish'], true) || $artifact['distributor'] !== 'synthetic' || $artifact['source_class'] !== 'synthetic' || $artifact['model'] !== 'S21' || $artifact['control_board'] !== 'synthetic-board' || ! self::reference($provenance['origin_ref']) || ! self::reference($provenance['notices_ref']) || ! is_int($provenance['reviewed_by']) || $provenance['reviewed_by'] < 1 || $provenance['policy'] !== 'synthetic-only-1.0' || $provenance['approved'] !== true) {
            throw new WorkflowFailure('invalid_destination');
        }
    }

    public static function firmware(mixed $firmware): void
    {
        self::keys($firmware, ['family', 'version', 'distributor', 'control_board', 'sha256']);
        if (! in_array($firmware['family'], ['stock', 'braiins', 'vnish'], true) || ! self::identifier($firmware['version']) || $firmware['distributor'] !== 'synthetic' || $firmware['control_board'] !== 'synthetic-board' || ($firmware['sha256'] !== null && ! self::hash($firmware['sha256']))) {
            throw new WorkflowFailure('malformed_result');
        }
    }

    /** @param array<string, mixed> $result */
    public static function result(array $result): void
    {
        self::keys($result, ['schema_version', 'driver_version', 'mode', 'state', 'code', 'no_effect', 'recovery', 'stages', 'evidence']);
        self::keys($result['recovery'], ['action', 'retryable']);
        if ($result['schema_version'] !== self::VERSION || $result['driver_version'] !== self::DRIVER || ! in_array($result['mode'], ['synthetic', 'dry-run'], true) || ! in_array($result['state'], ['planned', 'verified', 'blocked', 'unknown'], true) || ! is_bool($result['no_effect']) || ! in_array($result['recovery']['action'], ['none', 'replan', 'reconcile', 'manual_recovery'], true) || $result['recovery']['retryable'] !== false || ! is_array($result['stages']) || ! array_is_list($result['stages']) || ! is_array($result['evidence']) || ! array_is_list($result['evidence']) || ($result['code'] !== null && ! in_array($result['code'], array_merge(WorkflowFailure::ACTION_CODES, ['interrupted']), true))) {
            throw new WorkflowFailure('malformed_result');
        }
        if (($result['state'] === 'planned') !== ($result['mode'] === 'dry-run') || (in_array($result['state'], ['planned', 'blocked'], true) && ! $result['no_effect']) || (in_array($result['state'], ['planned', 'verified'], true) !== ($result['code'] === null)) || count($result['stages']) > 11 || count($result['evidence']) > 11) {
            throw new WorkflowFailure('malformed_result');
        }
        $direct = ['detect_source', 'validate_compatibility', 'install_destination', 'rediscover_destination', 'verify_destination', 'pool_replace', 'settings_apply', 'verify_configuration'];
        $intermediate = array_merge(array_slice($direct, 0, 2), ['restore_stock', 'rediscover_stock', 'verify_stock'], array_slice($direct, 2));
        $names = array_column($result['stages'], 'stage');
        $complete = in_array($result['state'], ['planned', 'verified'], true);
        if ($names !== []) {
            $expected = in_array('restore_stock', $names, true) ? $intermediate : $direct;
            if ($names !== ($complete ? $expected : array_slice($expected, 0, count($names))) || ($result['mode'] === 'synthetic' && count($result['evidence']) !== count($names))) {
                throw new WorkflowFailure('malformed_result');
            }
        } elseif ($result['state'] === 'planned' || ($result['state'] === 'verified' && (! $result['no_effect'] || count($result['evidence']) !== 1))) {
            throw new WorkflowFailure('malformed_result');
        }
        if ($result['mode'] === 'dry-run' && $result['evidence'] !== []) {
            throw new WorkflowFailure('malformed_result');
        }
        $finished = 0;
        foreach ($result['stages'] as $index => $stage) {
            self::keys($stage, ['schema_version', 'stage', 'state', 'started_at_ms', 'finished_at_ms', 'evidence']);
            if ($stage['schema_version'] !== self::VERSION || ! in_array($stage['stage'], ['detect_source', 'validate_compatibility', 'restore_stock', 'rediscover_stock', 'verify_stock', 'install_destination', 'rediscover_destination', 'verify_destination', 'pool_replace', 'settings_apply', 'verify_configuration'], true) || ($stage['state'] !== ($result['mode'] === 'dry-run' ? 'planned' : (in_array($stage['stage'], self::MUTATIONS, true) ? 'applied' : 'verified'))) || ! is_int($stage['started_at_ms']) || ! is_int($stage['finished_at_ms']) || $stage['started_at_ms'] < $finished || $stage['finished_at_ms'] < $stage['started_at_ms']) {
                throw new WorkflowFailure('malformed_result');
            }
            $finished = $stage['finished_at_ms'];
            if ($result['mode'] === 'dry-run') {
                if ($stage['evidence'] !== null || $stage['started_at_ms'] !== 0 || $stage['finished_at_ms'] !== 0) {
                    throw new WorkflowFailure('malformed_result');
                }
            } else {
                if ($result['no_effect'] && $stage['state'] === 'applied') {
                    throw new WorkflowFailure('malformed_result');
                }
                self::evidence($stage['evidence']);
                if (CanonicalJson::encode($stage['evidence']) !== CanonicalJson::encode($result['evidence'][$index])) {
                    throw new WorkflowFailure('malformed_result');
                }
            }
        }
        foreach ($result['evidence'] as $evidence) {
            self::evidence($evidence);
        }
    }

    /** @param array<mixed> $configuration */
    public static function configHash(array $configuration): string
    {
        return hash('sha256', CanonicalJson::encode($configuration));
    }

    /** @param list<string> $keys */
    private static function keys(mixed $document, array $keys): void
    {
        if (! is_array($document) || array_diff(array_keys($document), $keys) || array_diff($keys, array_keys($document))) {
            throw new WorkflowFailure('invalid_payload');
        }
    }

    private static function reference(mixed $value): bool
    {
        return is_string($value) && preg_match('#^[a-zA-Z0-9_-]+/[a-zA-Z0-9._-]{1,100}$#D', $value) === 1 && ! str_contains($value, '..');
    }

    private static function identifier(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[a-zA-Z0-9._-]{1,80}$/D', $value) === 1;
    }

    private static function hash(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[a-f0-9]{64}$/D', $value) === 1;
    }
}
