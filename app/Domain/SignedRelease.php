<?php

namespace App\Domain;

use RuntimeException;
use Throwable;

final class SignedRelease
{
    /** @param array<string, mixed> $keys
     * @param  array<string, mixed>  $policy
     * @return array<string, mixed>
     */
    public static function verify(string $raw, array $keys, array $policy, int $now): array
    {
        try {
            if (strlen($raw) > 1048576) {
                throw new RuntimeException;
            }
            $envelope = CanonicalJson::decode($raw);
            self::keys($envelope, ['manifest', 'key_id', 'signature']);
            $manifest = $envelope['manifest'];
            self::keys($manifest, ['schema_version', 'version', 'channel', 'sequence', 'source_sha', 'created_at', 'expires_at', 'minimum_bootstrap', 'migrations', 'images', 'artifacts', 'rollout']);
            if ($manifest['schema_version'] !== 1 || ! in_array($manifest['channel'], ['stable', 'beta'], true) || $manifest['rollout'] !== 'available' || $manifest['channel'] !== $policy['channel'] || ! preg_match('/^[a-f0-9]{40}$/D', $manifest['source_sha'])) {
                throw new RuntimeException;
            }
            foreach (['sequence', 'created_at', 'expires_at'] as $field) {
                if (! is_int($manifest[$field]) || $manifest[$field] < 1) {
                    throw new RuntimeException;
                }
            }
            foreach (['version', 'minimum_bootstrap'] as $field) {
                self::version($manifest[$field]);
            }
            if (str_contains($policy['bootstrap_version'], '-') || $manifest['sequence'] < $policy['minimum_sequence'] || self::compareVersions($manifest['version'], $policy['minimum_version']) < 0 || self::compareVersions($manifest['minimum_bootstrap'], $policy['bootstrap_version']) > 0 || $now < $manifest['created_at'] || $now >= $manifest['expires_at'] || ($manifest['channel'] === 'stable' && str_contains($manifest['version'], '-'))) {
                throw new RuntimeException;
            }
            self::keys($manifest['migrations'], ['minimum', 'maximum']);
            if (! is_int($manifest['migrations']['minimum']) || ! is_int($manifest['migrations']['maximum']) || $manifest['migrations']['minimum'] < 0 || $manifest['migrations']['minimum'] > $policy['schema_version'] || $manifest['migrations']['maximum'] < $policy['schema_version']) {
                throw new RuntimeException;
            }
            self::keys($manifest['images'], ['web', 'worker', 'scheduler', 'proxy', 'database', 'miner-agent']);
            $digests = [];
            $registry = '[a-z0-9](?:[a-z0-9-]*[a-z0-9])?';
            $component = '[a-z0-9]+(?:(?:[._]|__|-+)[a-z0-9]+)*';
            $imagePattern = '~^'.$registry.'(?:\\.'.$registry.')*(?::([1-9][0-9]{0,4}))?/'.$component.'(?:/'.$component.')*@sha256:([a-f0-9]{64})$~D';
            foreach ($manifest['images'] as $image) {
                self::keys($image, ['reference', 'platform']);
                if (! is_string($image['reference']) || strlen($image['reference']) > 512 || ! preg_match($imagePattern, $image['reference'], $match) || (! empty($match[1]) && (int) $match[1] > 65535) || ! in_array($image['platform'], ['linux/amd64', 'linux/arm64'], true) || $image['platform'] !== $manifest['images']['web']['platform']) {
                    throw new RuntimeException;
                }
                $digests[] = $match[2];
            }
            if ($manifest['images']['worker'] !== $manifest['images']['web'] || $manifest['images']['scheduler'] !== $manifest['images']['web']) {
                throw new RuntimeException;
            }
            self::keys($manifest['artifacts'], ['compose.json', 'release-notes.md', 'sbom.spdx.json', 'provenance.json', 'notices.txt', 'source.tar', 'bootstrap.raw', 'appliance.ova']);
            foreach ($manifest['artifacts'] as $artifact) {
                self::keys($artifact, ['sha256', 'size']);
                if (! is_string($artifact['sha256']) || ! preg_match('/^[a-f0-9]{64}$/D', $artifact['sha256']) || ! is_int($artifact['size']) || $artifact['size'] < 1 || $artifact['size'] > 68719476736) {
                    throw new RuntimeException;
                }
                $digests[] = $artifact['sha256'];
            }
            // Match the existing Python signature contract's ASCII canonical bytes.
            $bytes = json_encode(CanonicalJson::decode(CanonicalJson::encode($manifest)), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $digests[] = hash('sha256', $bytes);
            if (array_intersect($digests, $policy['revoked_digests']) !== []) {
                throw new RuntimeException;
            }
            $key = $keys[$envelope['key_id']] ?? null;
            self::keys($key, ['public_key', 'not_before', 'expires_at', 'revoked']);
            if ($key['revoked'] !== false || ! is_int($key['not_before']) || ! is_int($key['expires_at']) || $key['not_before'] < 1 || $key['not_before'] > $manifest['created_at'] || $now >= $key['expires_at']) {
                throw new RuntimeException;
            }
            $der = base64_decode(preg_replace('/-----[A-Z ]+-----|\s/', '', $key['public_key']), true);
            if ($der === false || strlen($der) !== 44 || substr($der, 0, 12) !== hex2bin('302a300506032b6570032100') || hash('sha256', $der) !== $envelope['key_id']) {
                throw new RuntimeException;
            }
            $signature = base64_decode($envelope['signature'], true);
            if ($signature === false || strlen($signature) !== 64 || base64_encode($signature) !== $envelope['signature'] || ! sodium_crypto_sign_verify_detached($signature, $bytes, substr($der, 12))) {
                throw new RuntimeException;
            }

            return $manifest;
        } catch (Throwable) {
            throw new RuntimeException('release_verification_failed');
        }
    }

    public static function compareVersions(string $left, string $right): int
    {
        self::version($left);
        self::version($right);
        [$leftMain, $leftPre] = array_pad(explode('-', $left, 2), 2, null);
        [$rightMain, $rightPre] = array_pad(explode('-', $right, 2), 2, null);
        $rightNumbers = explode('.', $rightMain);
        foreach (explode('.', $leftMain) as $index => $part) {
            $main = (strlen($part) <=> strlen($rightNumbers[$index])) ?: strcmp($part, $rightNumbers[$index]);
            if ($main !== 0) {
                return $main <=> 0;
            }
        }
        if ($leftPre === null || $rightPre === null) {
            return ($leftPre === null) <=> ($rightPre === null);
        }
        $leftParts = explode('.', $leftPre);
        $rightParts = explode('.', $rightPre);
        foreach ($leftParts as $index => $part) {
            if (! isset($rightParts[$index])) {
                return 1;
            }
            $other = $rightParts[$index];
            $order = match (true) {
                ctype_digit($part) && ctype_digit($other) => (strlen($part) <=> strlen($other)) ?: strcmp($part, $other),
                ctype_digit($part) !== ctype_digit($other) => ctype_digit($part) ? -1 : 1,
                default => strcmp($part, $other),
            };
            if ($order !== 0) {
                return $order <=> 0;
            }
        }

        return count($leftParts) <=> count($rightParts);
    }

    /** @param list<string> $expected */
    private static function keys(mixed $value, array $expected): void
    {
        if (! is_array($value) || array_diff(array_keys($value), $expected) !== [] || array_diff($expected, array_keys($value)) !== []) {
            throw new RuntimeException;
        }
    }

    private static function version(mixed $value): void
    {
        if (! is_string($value) || strlen($value) > 96 || ! preg_match('/^(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)(?:-([0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*))?$/D', $value, $match)) {
            throw new RuntimeException;
        }
        foreach (explode('.', $match[4] ?? '') as $part) {
            if (strlen($part) > 1 && ctype_digit($part) && str_starts_with($part, '0')) {
                throw new RuntimeException;
            }
        }
    }
}
