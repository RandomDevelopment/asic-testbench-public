<?php

namespace App\Domain;

final class TargetManifest
{
    public const VERSION = 'exact-target-1.0';

    public const ACTIONS = ['pool_replace', 'settings_apply', 'resume', 'pause', 'firmware'];

    /** @param array<string, mixed> $expected
     * @param  array<string, mixed>  $observed
     */
    public static function assertMatches(array $expected, array $observed): void
    {
        $a = IdentityMatcher::normalize(array_replace($expected, ['model' => null]));
        $b = IdentityMatcher::normalize(array_replace($observed, ['model' => null]));
        if (($expected['model'] ?? null) !== ($observed['model'] ?? null)) {
            throw new WorkflowFailure('target_mismatch');
        }
        foreach (['mac_address', 'serial_number', 'controller_id'] as $field) {
            if ($a[$field] !== $b[$field]) {
                throw new WorkflowFailure('target_mismatch');
            }
        }
        foreach (['ip_address', 'firmware_family', 'firmware_version'] as $field) {
            if (($expected[$field] ?? null) !== ($observed[$field] ?? null)) {
                throw new WorkflowFailure('target_mismatch');
            }
        }
    }

    /** @param array<mixed> $payload */
    public static function payload(string $action, array $payload): void
    {
        if (! in_array($action, self::ACTIONS, true)) {
            throw new WorkflowFailure('unsupported');
        }
        if (in_array($action, ['resume', 'pause'], true) && $payload !== []) {
            throw new WorkflowFailure('invalid_payload');
        }
        if ($action === 'firmware' && $payload !== []) {
            FirmwarePlan::validate($payload);
        }
        if ($action === 'settings_apply' && (array_keys($payload) !== ['ignore_broken_sensors'] || ! is_bool($payload['ignore_broken_sensors']))) {
            throw new WorkflowFailure('invalid_payload');
        }
        if ($action === 'pool_replace') {
            if (! array_is_list($payload) || count($payload) > 3) {
                throw new WorkflowFailure('invalid_payload');
            }
            foreach ($payload as $pool) {
                if (! is_array($pool) || array_diff(array_keys($pool), ['url', 'worker', 'secret_reference']) || ! is_string($pool['url'] ?? null) || ! is_string($pool['worker'] ?? null) || ! preg_match('/^[a-zA-Z0-9._-]{1,100}$/D', $pool['worker']) || (($pool['secret_reference'] ?? null) !== null && (! is_string($pool['secret_reference']) || ! preg_match('/^pool:[a-zA-Z0-9._-]{1,100}$/D', $pool['secret_reference'])))) {
                    throw new WorkflowFailure('invalid_payload');
                }
                $url = parse_url($pool['url']);
                if (! is_array($url) || ! in_array($url['scheme'] ?? null, ['stratum+tcp', 'stratum+ssl'], true) || ! is_string($url['host'] ?? null) || (! filter_var(trim($url['host'], '[]'), FILTER_VALIDATE_IP) && ! filter_var($url['host'], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) || ! isset($url['port']) || $url['port'] < 1 || array_diff(array_keys($url), ['scheme', 'host', 'port'])) {
                    throw new WorkflowFailure('invalid_payload');
                }
            }
        }
    }

    /** @param array<string, mixed> $document */
    public static function validate(array $document): void
    {
        $keys = ['id', 'schema_version', 'workflow_id', 'workflow_version', 'miner_id', 'chassis_id', 'controller_id', 'site_id', 'slot_id', 'expected', 'action', 'payload_hash', 'destination', 'authorization', 'lease', 'created_at_ms', 'expires_at_ms', 'idempotency_key'];
        if (array_diff(array_keys($document), $keys) || array_diff($keys, array_keys($document)) || $document['schema_version'] !== self::VERSION || ! in_array($document['action'], self::ACTIONS, true) || ! is_int($document['workflow_version']) || $document['workflow_version'] < 1 || ! is_array($document['expected']) || ! is_array($document['authorization']) || ! is_array($document['lease'])) {
            throw new WorkflowFailure('invalid_manifest');
        }
        foreach (['id', 'workflow_id', 'miner_id', 'chassis_id', 'controller_id', 'site_id', 'slot_id'] as $field) {
            if (! is_string($document[$field]) || ! preg_match('/^[0-7][0-9A-HJKMNP-TV-Z]{25}$/D', $document[$field])) {
                throw new WorkflowFailure('invalid_manifest');
            }
        }
        $expected = $document['expected'];
        $identityFields = ['model', 'mac_address', 'serial_number', 'controller_id', 'ip_address', 'firmware_family', 'firmware_version'];
        if (array_diff(array_keys($expected), $identityFields) || array_diff($identityFields, array_keys($expected))) {
            throw new WorkflowFailure('invalid_manifest');
        }
        if (! is_string($expected['mac_address'] ?? null) || ($expected['model'] !== null && (! is_string($expected['model']) || ! preg_match('/^[^\x00-\x1f\x7f]{1,255}$/uD', $expected['model']))) || ! filter_var($expected['ip_address'] ?? null, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) || ! is_string($document['payload_hash']) || ! preg_match('/^[a-f0-9]{64}$/D', $document['payload_hash']) || (! is_string($document['idempotency_key']) || ! preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/D', $document['idempotency_key']))) {
            throw new WorkflowFailure('invalid_manifest');
        }
        try {
            new LeaseTarget($expected['mac_address'], $document['workflow_id'], 60);
        } catch (\InvalidArgumentException) {
            throw new WorkflowFailure('invalid_manifest');
        }
        $authorization = $document['authorization'];
        $lease = $document['lease'];
        if (array_keys($authorization) !== ['actor_id', 'capability', 'mode'] || ! is_int($authorization['actor_id']) || $authorization['actor_id'] < 1 || $authorization['capability'] !== 'replay-mutation' || $authorization['mode'] !== 'replay' || array_keys($lease) !== ['id', 'mac_fence', 'slot_fence'] || ! is_string($lease['id']) || ! preg_match('/^[0-7][0-9A-HJKMNP-TV-Z]{25}$/D', $lease['id']) || ! is_int($lease['mac_fence']) || $lease['mac_fence'] < 1 || ! is_int($lease['slot_fence']) || $lease['slot_fence'] < 1 || ! is_int($document['created_at_ms']) || ! is_int($document['expires_at_ms']) || $document['expires_at_ms'] <= $document['created_at_ms'] || $document['expires_at_ms'] > $document['created_at_ms'] + 30000) {
            throw new WorkflowFailure('invalid_manifest');
        }
        if ($document['action'] === 'firmware') {
            $destination = $document['destination'];
            if (! is_array($destination) || ! is_string($destination['ref'] ?? null) || ! preg_match('#^[a-zA-Z0-9_-]+/[a-zA-Z0-9._-]+$#D', $destination['ref']) || str_contains($destination['ref'], '..') || ! is_string($destination['sha256'] ?? null) || ! preg_match('/^[a-f0-9]{64}$/D', $destination['sha256']) || ! is_string($destination['version'] ?? null) || ! preg_match('/^[a-zA-Z0-9._-]{1,80}$/D', $destination['version']) || ! in_array($destination['source_class'] ?? null, ['synthetic', 'sanitized-capture'], true) || ($destination['model'] ?? null) !== $expected['model'] || (($destination['control_board'] ?? null) !== null && (! is_string($destination['control_board']) || ! preg_match('/^[a-zA-Z0-9._-]{1,80}$/D', $destination['control_board']))) || array_diff(array_keys($destination), ['ref', 'sha256', 'version', 'source_class', 'model', 'control_board'])) {
                throw new WorkflowFailure('invalid_destination');
            }
        } elseif ($document['destination'] !== null) {
            throw new WorkflowFailure('invalid_destination');
        }
    }

    /** @param array<string, mixed> $document */
    public static function sign(array $document, string $key): string
    {
        if (strlen($key) < 32) {
            throw new WorkflowFailure('no_signing_key');
        }

        return hash_hmac('sha256', CanonicalJson::encode($document), hash_hmac('sha256', self::VERSION, $key, true));
    }

    /** @param array<mixed> $payload */
    public static function payloadHash(array $payload, string $key): string
    {
        return hash_hmac('sha256', CanonicalJson::encode($payload), hash_hmac('sha256', 'exact-target-payload-1.0', $key, true));
    }
}
