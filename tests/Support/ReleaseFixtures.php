<?php

namespace Tests\Support;

use App\Domain\CanonicalJson;
use Illuminate\Support\Carbon;

trait ReleaseFixtures
{
    /** @return array{string, array<string, mixed>, array<string, mixed>} */
    private function signedCandidate(string $channel = 'stable', int $sequence = 2): array
    {
        $pair = sodium_crypto_sign_keypair();
        $public = sodium_crypto_sign_publickey($pair);
        $private = sodium_crypto_sign_secretkey($pair);
        $der = hex2bin('302a300506032b6570032100').$public;
        $keyId = hash('sha256', $der);
        $keys = [$keyId => ['public_key' => "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END PUBLIC KEY-----\n", 'not_before' => Carbon::now()->subDay()->getTimestamp(), 'expires_at' => Carbon::now()->addDay()->getTimestamp(), 'revoked' => false]];
        $image = ['reference' => 'example.invalid/testbench@sha256:'.str_repeat('a', 64), 'platform' => 'linux/amd64'];
        $manifest = ['schema_version' => 1, 'version' => '1.0.0', 'channel' => $channel, 'sequence' => $sequence, 'source_sha' => str_repeat('b', 40), 'created_at' => Carbon::now()->getTimestamp(), 'expires_at' => Carbon::now()->addDay()->getTimestamp(), 'minimum_bootstrap' => '1.0.0', 'migrations' => ['minimum' => 1, 'maximum' => 1000], 'images' => array_fill_keys(['web', 'worker', 'scheduler', 'proxy', 'database', 'miner-agent'], $image), 'artifacts' => [], 'rollout' => 'available'];
        foreach (['compose.json', 'release-notes.md', 'sbom.spdx.json', 'provenance.json', 'notices.txt', 'source.tar', 'bootstrap.raw', 'appliance.ova'] as $name) {
            $manifest['artifacts'][$name] = ['sha256' => hash('sha256', $name), 'size' => strlen($name)];
        }
        $policy = ['channel' => $channel, 'minimum_sequence' => 1, 'minimum_version' => '0.0.0', 'bootstrap_version' => '1.0.0', 'schema_version' => 1, 'revoked_digests' => []];
        $raw = CanonicalJson::encode(['manifest' => $manifest, 'key_id' => $keyId, 'signature' => base64_encode(sodium_crypto_sign_detached(CanonicalJson::encode($manifest), $private))]);

        return [$raw, $keys, $policy];
    }

    private function localCandidate(?\Closure $alterProvenance = null): string
    {
        [$raw, $keys] = $this->signedCandidate();
        $envelope = CanonicalJson::decode($raw);
        $manifest = $envelope['manifest'];
        $directory = storage_path('app/private/releases/synthetic-'.bin2hex(random_bytes(5)));
        mkdir($directory, 0700, true);
        $files = [];
        foreach ($manifest['artifacts'] as $name => $artifact) {
            $files[$name] = $name;
        }
        $compose = CanonicalJson::decode(file_get_contents(resource_path('release/compose-v1.json')));
        foreach ($compose['services'] as &$service) {
            $role = substr($service['image'], strlen('@image.'));
            $service['image'] = $manifest['images'][$role]['reference'];
            $service['platform'] = $manifest['images'][$role]['platform'];
        }
        unset($service);
        $files['compose.json'] = CanonicalJson::encode($compose);
        foreach ($files as $name => $bytes) {
            $manifest['artifacts'][$name] = ['sha256' => hash('sha256', $bytes), 'size' => strlen($bytes)];
        }
        $subjects = [];
        foreach ($manifest['artifacts'] as $name => $artifact) {
            if ($name !== 'provenance.json') {
                $subjects[] = ['name' => $name, 'digest' => ['sha256' => $artifact['sha256']]];
            }
        }
        foreach ($manifest['images'] as $name => $image) {
            $subjects[] = ['name' => 'oci/'.$name, 'digest' => ['sha256' => substr($image['reference'], -64)]];
        }
        $time = gmdate('Y-m-d\TH:i:s\Z', $manifest['created_at']);
        $files['provenance.json'] = CanonicalJson::encode([
            '_type' => 'https://in-toto.io/Statement/v1',
            'predicateType' => 'https://slsa.dev/provenance/v1',
            'subject' => $subjects,
            'predicate' => [
                'runDetails' => [
                    'builder' => ['id' => 'https://example.invalid/synthetic-builder'],
                    'metadata' => ['invocationId' => 'https://example.invalid/synthetic-run', 'startedOn' => $time, 'finishedOn' => $time],
                ],
                'buildDefinition' => [
                    'buildType' => 'https://github.com/RandomDevelopment/asic-testbench/release/v1',
                    'externalParameters' => ['source_sha' => $manifest['source_sha'], 'version' => $manifest['version'], 'channel' => $manifest['channel']],
                    'resolvedDependencies' => [['uri' => 'git+https://github.com/RandomDevelopment/asic-testbench', 'digest' => ['gitCommit' => $manifest['source_sha']]]],
                ],
            ],
        ]);
        if ($alterProvenance !== null) {
            $files['provenance.json'] = CanonicalJson::encode($alterProvenance(CanonicalJson::decode($files['provenance.json'])));
        }
        $manifest['artifacts']['provenance.json'] = ['sha256' => hash('sha256', $files['provenance.json']), 'size' => strlen($files['provenance.json'])];
        // Generate an independent test signer for the complete local synthetic candidate.
        $pair = sodium_crypto_sign_keypair();
        $der = hex2bin('302a300506032b6570032100').sodium_crypto_sign_publickey($pair);
        $keyId = hash('sha256', $der);
        $key = ['public_key' => "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END PUBLIC KEY-----\n", 'not_before' => Carbon::now()->subDay()->getTimestamp(), 'expires_at' => Carbon::now()->addDay()->getTimestamp(), 'revoked' => false];
        $files['envelope.json'] = CanonicalJson::encode(['manifest' => $manifest, 'key_id' => $keyId, 'signature' => base64_encode(sodium_crypto_sign_detached(CanonicalJson::encode($manifest), sodium_crypto_sign_secretkey($pair)))]);
        foreach ($files as $name => $bytes) {
            file_put_contents($directory.'/'.$name, $bytes);
        }
        config(['appliance.trusted_keys' => [$keyId => $key], 'appliance.expected_builder' => 'https://example.invalid/synthetic-builder', 'appliance.backup_key' => base64_encode(random_bytes(32)), 'appliance.idle_seconds' => 1]);
        $this->beforeApplicationDestroyed(function () use ($directory): void {
            foreach (glob($directory.'/*') as $file) {
                unlink($file);
            }
            rmdir($directory);
        });

        return basename($directory);
    }
}
