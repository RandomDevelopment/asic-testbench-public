<?php

namespace Tests\Unit;

use App\Domain\FirmwareArtifact;
use App\Domain\WorkflowFailure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\CatalogArtifacts;

class FirmwareArtifactTest extends TestCase
{
    public function test_complete_reviewable_synthetic_manifest(): void
    {
        FirmwareArtifact::validate(CatalogArtifacts::manifest());
        $this->addToAssertionCount(1);
    }

    #[DataProvider('invalidManifests')]
    public function test_unsafe_or_incomplete_metadata_is_rejected(array $manifest): void
    {
        $this->expectException(WorkflowFailure::class);
        FirmwareArtifact::validate($manifest);
    }

    public static function invalidManifests(): iterable
    {
        foreach (['notices', 'origin_ref', 'sha256', 'released_at', 'verification_policy'] as $key) {
            $manifest = CatalogArtifacts::manifest();
            unset($manifest[$key]);
            yield 'missing '.$key => [$manifest];
        }
        foreach (['notices' => '', 'origin_ref' => 'https://user:secret@example.invalid/latest?token=x', 'version' => 'latest', 'sha256' => str_repeat('z', 64), 'size_bytes' => 0, 'acquired_at' => 'tomorrow', 'verification_policy' => 'signature-required-1.0', 'models' => ['S21', 'S21'], 'support_status' => 'hardware-supported'] as $key => $value) {
            yield 'invalid '.$key => [array_replace(CatalogArtifacts::manifest(), [$key => $value])];
        }
        yield 'embedded secret' => [CatalogArtifacts::manifest() + ['password' => 'must-not-enter-metadata']];
        $manifest = CatalogArtifacts::manifest();
        $manifest['transition_requirements']['token'] = 'must-not-enter-metadata';
        yield 'nested secret' => [$manifest];
        foreach (['firmware.bin', 'stable', 'nightly', 'https://example.invalid/v2'] as $version) {
            yield 'mutable or filename '.$version => [array_replace(CatalogArtifacts::manifest(), ['version' => $version])];
        }
        yield 'user supplied claims synthetic support' => [array_replace(CatalogArtifacts::manifest(), ['source_class' => 'user-supplied', 'verification_policy' => 'operator-sha256-1.0'])];
    }
}
