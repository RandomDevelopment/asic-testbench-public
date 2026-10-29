<?php

namespace App\Application;

use App\Domain\CanonicalJson;
use App\Domain\SignedRelease;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use RuntimeException;

class Releases
{
    public function admit(User $actor, string $directory): string
    {
        Gate::forUser($actor)->authorize('administrative-configuration');
        Validator::make(['directory' => $directory], ['directory' => 'required|string|regex:/^[a-zA-Z0-9_-]{1,80}$/D'])->validate();
        $path = config('appliance.candidate_root').'/'.$directory;
        $raw = $this->read($path.'/envelope.json', 1048576);
        $manifest = SignedRelease::verify($raw, config('appliance.trusted_keys'), $this->policy(), now()->getTimestamp());
        $this->artifacts($manifest, $path);
        $hash = hash('sha256', CanonicalJson::encode($manifest));
        $id = (string) Str::ulid();
        $document = CanonicalJson::encode(['directory' => $directory, 'manifest' => $manifest, 'mode' => 'replay']);
        DB::table('release_candidates')->insertOrIgnore(['id' => $id, 'state' => 'verified', 'manifest_hash' => $hash, 'envelope' => $raw, 'document' => $document, 'content_hash' => hash('sha256', $document), 'created_by' => $actor->getKey(), 'created_at' => now(), 'updated_at' => now()]);
        $id = DB::table('release_candidates')->where('manifest_hash', $hash)->value('id');
        app(ApplianceEvidence::class)->record($id, 'candidate_admitted', ['actor_id' => $actor->getKey(), 'manifest_hash' => $hash, 'publication_authorized' => false]);

        return $id;
    }

    /** @return array<string, mixed> */
    public function verify(string $id, bool $installedRollback = false): array
    {
        return $this->verified($id, $this->policy($id, $installedRollback));
    }

    /** @param array<string, mixed> $policy
     * @return array<string, mixed>
     */
    private function verified(string $id, array $policy): array
    {
        $row = DB::table('release_candidates')->where('id', $id)->first();
        if ($row === null || ! hash_equals($row->content_hash, hash('sha256', $row->document))) {
            throw new RuntimeException('release_candidate_unavailable');
        }
        $document = CanonicalJson::decode($row->document);
        $manifest = SignedRelease::verify($row->envelope, config('appliance.trusted_keys'), $policy, now()->getTimestamp());
        if (CanonicalJson::encode($manifest) !== CanonicalJson::encode($document['manifest']) || hash('sha256', CanonicalJson::encode($manifest)) !== $row->manifest_hash) {
            throw new RuntimeException('release_candidate_changed');
        }
        $this->artifacts($manifest, config('appliance.candidate_root').'/'.$document['directory']);

        return $manifest;
    }

    public function authorizeRecovery(User $actor, string $candidateId, string $reason): void
    {
        Gate::forUser($actor)->authorize('administrative-configuration');
        Validator::make(['reason' => $reason], ['reason' => 'required|string|max:1000'])->validate();
        $this->verified($candidateId, $this->policy($candidateId, recovery: true));
        DB::transaction(function () use ($actor, $candidateId, $reason): void {
            DB::table('identity_registry')->where('id', 1)->lockForUpdate()->first();
            $control = DB::table('appliance_control')->where('id', 1)->lockForUpdate()->first();
            $unfinished = DB::table('appliance_updates')->whereNotIn('state', ['complete_replay', 'rolled_back_replay', 'rejected'])->lockForUpdate()->get();
            $failed = $unfinished->count() === 1 ? $unfinished->first() : null;
            $recovering = $control->state === 'maintenance' && $failed !== null && $failed->state === 'recovery_required' && $failed->id === $control->owner_id && $failed->fence === $control->fence && $failed->step_token === null;
            if (! $recovering && ($control->state !== 'idle' || $unfinished->isNotEmpty())) {
                throw new RuntimeException('recovery_candidate_unavailable');
            }
            DB::table('appliance_control')->where('id', 1)->update(['recovery_candidate_id' => $candidateId]);
            app(ApplianceEvidence::class)->record($candidateId, 'recovery_authorized', ['actor_id' => $actor->getKey(), 'reason' => $reason, 'mode' => 'replay']);
        });
    }

    /** @return array<string, mixed> */
    private function policy(?string $candidateId = null, bool $installedRollback = false, bool $recovery = false): array
    {
        $control = DB::table('appliance_control')->where('id', 1)->first();

        $savedCandidate = $candidateId === null ? null : DB::table('release_candidates')->where('id', $candidateId)->first();
        if ($savedCandidate !== null && ($recovery || $control->recovery_candidate_id === $candidateId || ($installedRollback && $savedCandidate->manifest_hash === $control->installed_manifest))) {
            $saved = DB::table('release_candidates')->where('id', $candidateId)->first();
            $manifest = CanonicalJson::decode($saved->document)['manifest'];

            return ['channel' => $manifest['channel'], 'minimum_sequence' => $manifest['sequence'], 'minimum_version' => $manifest['version'], 'bootstrap_version' => config('appliance.bootstrap_version'), 'schema_version' => DB::table('migrations')->count(), 'revoked_digests' => config('appliance.revoked_digests')];
        }

        return ['channel' => $control->channel, 'minimum_sequence' => max(1, $control->minimum_sequence), 'minimum_version' => $control->minimum_version, 'bootstrap_version' => config('appliance.bootstrap_version'), 'schema_version' => DB::table('migrations')->count(), 'revoked_digests' => config('appliance.revoked_digests')];
    }

    /** @param array<string, mixed> $manifest */
    private function artifacts(array $manifest, string $directory): void
    {
        try {
            if (! is_dir($directory) || is_link($directory) || is_link(dirname($directory))) {
                throw new RuntimeException('release_artifacts_unavailable');
            }
            foreach ($manifest['artifacts'] as $name => $expected) {
                $file = $directory.'/'.$name;
                if (! is_file($file) || is_link($file) || filesize($file) !== $expected['size'] || ! hash_equals($expected['sha256'], hash_file('sha256', $file))) {
                    throw new RuntimeException('release_artifact_integrity_failed');
                }
            }
            $compose = CanonicalJson::decode($this->read($directory.'/compose.json', 1048576));
            $expectedCompose = CanonicalJson::decode(file_get_contents(resource_path('release/compose-v1.json')));
            foreach ($expectedCompose['services'] as &$service) {
                $role = substr($service['image'], strlen('@image.'));
                $service['image'] = $manifest['images'][$role]['reference'];
                $service['platform'] = $manifest['images'][$role]['platform'];
            }
            unset($service);
            if (CanonicalJson::encode($compose) !== CanonicalJson::encode($expectedCompose)) {
                throw new RuntimeException('release_compose_mismatch');
            }
            $provenance = CanonicalJson::decode($this->read($directory.'/provenance.json', 1048576));
            if (($provenance['predicate']['runDetails']['builder']['id'] ?? null) !== config('appliance.expected_builder') || config('appliance.expected_builder') === '') {
                throw new RuntimeException('release_provenance_mismatch');
            }
            $definition = $provenance['predicate']['buildDefinition'] ?? [];
            $parameters = ['source_sha' => $manifest['source_sha'], 'version' => $manifest['version'], 'channel' => $manifest['channel']];
            if (($provenance['_type'] ?? null) !== 'https://in-toto.io/Statement/v1' || ($provenance['predicateType'] ?? null) !== 'https://slsa.dev/provenance/v1' || ($definition['buildType'] ?? null) !== 'https://github.com/RandomDevelopment/asic-testbench/release/v1' || CanonicalJson::encode($definition['externalParameters'] ?? []) !== CanonicalJson::encode($parameters)) {
                throw new RuntimeException('release_provenance_mismatch');
            }
            $materials = $definition['resolvedDependencies'] ?? null;
            if (! is_array($materials) || ! array_is_list($materials) || count($materials) < 1 || count($materials) > 256) {
                throw new RuntimeException('release_provenance_mismatch');
            }
            $sourceSeen = false;
            $seen = [];
            foreach ($materials as $material) {
                $uri = $material['uri'] ?? null;
                if (! is_string($uri) || ! preg_match('/^[\x21-\x7e]{1,1024}$/D', $uri) || isset($seen[$uri])) {
                    throw new RuntimeException('release_provenance_mismatch');
                }
                $seen[$uri] = true;
                if ($uri === 'git+https://github.com/RandomDevelopment/asic-testbench') {
                    $sourceSeen = ($material['digest'] ?? null) === ['gitCommit' => $manifest['source_sha']];
                    if (! $sourceSeen) {
                        throw new RuntimeException('release_provenance_mismatch');
                    }
                } elseif (! is_string($material['digest']['sha256'] ?? null) || ! preg_match('/^[a-f0-9]{64}$/D', $material['digest']['sha256'])) {
                    throw new RuntimeException('release_provenance_mismatch');
                }
            }
            $metadata = $provenance['predicate']['runDetails']['metadata'] ?? [];
            $started = $metadata['startedOn'] ?? '';
            $finished = $metadata['finishedOn'] ?? '';
            $invocation = parse_url($metadata['invocationId'] ?? '');
            if (! $sourceSeen || ! preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z$/D', $started) || ! preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z$/D', $finished) || strtotime($started) === false || strtotime($finished) === false || strtotime($started) > strtotime($finished) || strtotime($finished) > $manifest['created_at'] || ($invocation['scheme'] ?? null) !== 'https' || empty($invocation['host']) || isset($invocation['user']) || isset($invocation['pass']) || isset($invocation['query']) || isset($invocation['fragment'])) {
                throw new RuntimeException('release_provenance_mismatch');
            }
            $expectedSubjects = [];
            foreach ($manifest['artifacts'] as $name => $value) {
                if ($name !== 'provenance.json') {
                    $expectedSubjects[$name] = $value['sha256'];
                }
            }
            foreach ($manifest['images'] as $role => $value) {
                $expectedSubjects['oci/'.$role] = substr($value['reference'], -64);
            }
            $actual = [];
            foreach ($provenance['subject'] ?? [] as $subject) {
                if (isset($actual[$subject['name']])) {
                    throw new RuntimeException('release_provenance_mismatch');
                }
                $actual[$subject['name']] = $subject['digest']['sha256'] ?? null;
            }
            ksort($actual);
            ksort($expectedSubjects);
            if ($actual !== $expectedSubjects || ($provenance['predicate']['buildDefinition']['externalParameters']['source_sha'] ?? null) !== $manifest['source_sha']) {
                throw new RuntimeException('release_provenance_mismatch');
            }
        } catch (\Throwable) {
            throw new RuntimeException('release_artifact_verification_failed');
        }
    }

    private function read(string $path, int $limit): string
    {
        if (! is_file($path) || is_link($path) || filesize($path) > $limit) {
            throw new RuntimeException('release_input_unavailable');
        }

        return file_get_contents($path);
    }
}
