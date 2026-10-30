<?php

namespace Tests\Unit;

use App\Domain\CanonicalJson;
use App\Domain\SignedRelease;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\TestCase;
use Tests\Support\ReleaseFixtures;

class SignedReleaseTest extends TestCase
{
    use ReleaseFixtures;

    public function test_real_signature_and_policy_checks_reject_tampering_unknown_revoked_keys_and_downgrades(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-27T00:00:00Z'));
        try {
            [$raw, $keys, $policy] = $this->signedCandidate();
            $manifest = SignedRelease::verify($raw, $keys, $policy, Carbon::now()->getTimestamp());
            $this->assertSame(2, $manifest['sequence']);
            $envelope = CanonicalJson::decode($raw);
            foreach ([[$raw, [], $policy], [$raw, $keys, array_replace($policy, ['minimum_sequence' => 3])], [str_replace('1.0.0', '1.0.1', $raw), $keys, $policy]] as [$candidate, $trust, $rules]) {
                try {
                    SignedRelease::verify($candidate, $trust, $rules, Carbon::now()->getTimestamp());
                    $this->fail('Unsafe candidate accepted');
                } catch (\RuntimeException $failure) {
                    $this->assertSame('release_verification_failed', $failure->getMessage());
                }
            }
            $keys[$envelope['key_id']]['revoked'] = true;
            $this->expectException(\RuntimeException::class);
            SignedRelease::verify($raw, $keys, $policy, Carbon::now()->getTimestamp());
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_semantic_version_floors_compare_arbitrary_prereleases_without_numeric_overflow(): void
    {
        $versions = ['0.1.0-1', '0.1.0-alpha', '0.1.0-rc.2', '0.1.0-rc.10', '0.1.0-x', '0.1.0-z', '0.1.0', '1.0.0', '99999999999999999999.0.0', '100000000000000000000.0.0'];
        $actual = array_reverse($versions);
        usort($actual, SignedRelease::compareVersions(...));
        $this->assertSame($versions, $actual);
        $this->assertSame(0, SignedRelease::compareVersions('1.0.0-rc.2', '1.0.0-rc.2'));
    }
}
