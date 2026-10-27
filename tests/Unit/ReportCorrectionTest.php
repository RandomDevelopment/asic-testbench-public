<?php

namespace Tests\Unit;

use App\Domain\CanonicalJson;
use App\Domain\ReportCorrection;
use App\Domain\TextReport;
use PHPUnit\Framework\TestCase;
use Tests\Support\ReportFixtures;

class ReportCorrectionTest extends TestCase
{
    use ReportFixtures;

    /** @return array<string, mixed> */
    private function attribution(int $version): array
    {
        return ['report_id' => sprintf('01K%023d', $version), 'issued_at' => '2026-10-15T06:00:00.123Z', 'actor' => ['id' => 1, 'name' => 'Synthetic operator'], 'reason' => 'Inspected physical chassis label.', 'source' => ['ref' => 'report-corrections/'.sprintf('01K%023d', $version), 'sha256' => str_repeat('a', 64)]];
    }

    public function test_multiple_corrections_copy_the_frozen_result_and_preserve_original_bytes(): void
    {
        $original = $this->reportData('FAIL');
        $originalBytes = TextReport::render($original, 'customer');
        $a = ReportCorrection::apply($original, ['sticker_hashrate_ths' => 200], $this->attribution(2));
        $b = ReportCorrection::apply($a, ['owner' => 'Synthetic corrected owner'], $this->attribution(3));
        $this->assertSame($originalBytes, TextReport::render($original, 'customer'));
        foreach (['evaluation', 'profile', 'components', 'identity', 'run', 'firmware', 'configuration', 'safety', 'print', 'internal'] as $field) {
            $this->assertSame(CanonicalJson::encode($original[$field]), CanonicalJson::encode($b[$field]));
        }
        $this->assertSame($original['evidence'], array_slice($b['evidence'], 0, count($original['evidence'])));
        $this->assertSame($a['report_id'], $b['supersedes_id']);
        $this->assertSame(3, $b['version']);
        $this->assertSame(['owner'], $b['change']['fields']);
        $this->assertSame('Synthetic operator', $b['change']['actor']['name']);
    }

    public function test_nonphysical_fields_empty_reasons_and_noop_edits_are_rejected(): void
    {
        foreach (['outcome', 'evidence', 'threshold', 'empty_reason', 'noop', 'invalid_rating'] as $case) {
            $changes = ['sticker_hashrate_ths' => 200];
            $attribution = $this->attribution(2);
            if (in_array($case, ['outcome', 'evidence', 'threshold'], true)) {
                $changes = [$case => 'tampered'];
            } elseif ($case === 'empty_reason') {
                $attribution['reason'] = ' ';
            } elseif ($case === 'noop') {
                $changes = ['owner' => 'Synthetic owner'];
            } else {
                $changes['sticker_hashrate_ths'] = -1;
            }
            try {
                ReportCorrection::apply($this->reportData(), $changes, $attribution);
                $this->fail('Invalid correction accepted: '.$case);
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_forty_correction_versions_round_trip_without_recursive_provenance(): void
    {
        $data = $this->reportData();
        foreach (range(2, 41) as $version) {
            $previous = $data['report_id'];
            $data = ReportCorrection::apply($data, ['owner' => 'Synthetic owner '.$version], $this->attribution($version));
            $data = CanonicalJson::decode(CanonicalJson::encode($data));
            $this->assertSame($version, $data['version']);
            $this->assertSame($previous, $data['supersedes_id']);
        }
    }

    public function test_integer_and_float_representations_of_an_unchanged_rating_are_a_noop(): void
    {
        $data = $this->reportData();
        $data['physical_facts']['sticker_hashrate_ths'] = ['state' => 'known', 'value' => 200];
        $this->expectException(\InvalidArgumentException::class);
        ReportCorrection::apply($data, ['sticker_hashrate_ths' => 200.0], $this->attribution(2));
    }
}
