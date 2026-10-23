<?php

namespace App\Application;

use App\Domain\CanonicalJson;
use App\Domain\FirmwareClassifier;
use App\Infrastructure\MinerAgent\Contract;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class FirmwareEvidence
{
    /** @return array<string, mixed> */
    public function candidate(string $candidateId): array
    {
        $candidate = DB::table('discovery_candidates')->where('id', $candidateId)->first();
        abort_unless($candidate !== null && $candidate->id === $candidateId, 404);
        $artifact = CanonicalJson::decode($candidate->artifact);
        if (! is_array($artifact) || ! is_string($artifact['sha256'] ?? null)) {
            throw new InvalidArgumentException('Invalid saved firmware evidence.');
        }
        if (CanonicalJson::encode($artifact) === CanonicalJson::encode(Contract::artifact())) {
            // This pinned replay stores an identity projection, with no firmware fields.
            Contract::data('observation', CanonicalJson::decode($candidate->observation));
        } elseif (! hash_equals(hash('sha256', $candidate->observation), $artifact['sha256'])) {
            throw new InvalidArgumentException('Invalid saved firmware evidence.');
        } else {
            FirmwareClassifier::parse($candidate->observation, $artifact, 'observation');
        }
        $reference = [
            'ref' => 'discovery-candidates/'.$candidate->id,
            'sha256' => hash('sha256', $candidate->observation),
            'source_class' => $artifact['source_class'] ?? null,
            'parser_version' => $artifact['parser_version'] ?? null,
        ];
        $result = FirmwareClassifier::parse($candidate->observation, $reference, 'observation');
        $result['source_artifact'] = $artifact;

        return $result;
    }
}
