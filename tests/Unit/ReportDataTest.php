<?php

namespace Tests\Unit;

use App\Domain\CanonicalJson;
use App\Domain\ReportData;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\ReportFixtures;

class ReportDataTest extends TestCase
{
    use ReportFixtures;

    public static function outcomes(): array
    {
        return array_map(fn ($outcome) => [$outcome], ['PASS', 'FAIL', 'BLOCKED', 'ABORTED', 'CONTAMINATED']);
    }

    #[DataProvider('outcomes')]
    public function test_frozen_outcomes_are_preserved_without_evaluation(string $outcome): void
    {
        $data = $this->reportData($outcome);
        ReportData::validate($data);
        $golden = json_decode(file_get_contents(dirname(__DIR__).'/Fixtures/reports/data-hashes.json'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($golden[$outcome], hash('sha256', CanonicalJson::encode($data)));
        $this->assertSame($outcome, ReportData::project($data, 'customer')['run']['outcome']);
        $this->assertSame(CanonicalJson::encode($data), CanonicalJson::encode(ReportData::project($data, 'internal')));
    }

    public function test_customer_projection_allowlists_fields_instead_of_filtering_secret_text(): void
    {
        $data = $this->reportData();
        $data['internal']['target']['pool_password'] = 'sensitive-synthetic';
        $data['configuration']['value']['worker'] = 'sensitive-synthetic';
        $data['evaluation']['value']['result']['faults'][] = ['code' => 'vendor_error_unclassified', 'severity' => 'error', 'component' => 'board', 'explanation' => 'sensitive-synthetic', 'observed' => 'sensitive-synthetic', 'source' => ['network' => 'sensitive-synthetic']];
        $data['components'][] = ['schema_version' => 'component-evidence-1.0', 'parser_version' => 'asicrs-components-1.0', 'facts' => [], 'raw' => 'sensitive-synthetic'];
        $projected = ReportData::project($data, 'customer');
        $this->assertStringNotContainsString('sensitive-synthetic', CanonicalJson::encode($projected));
        $this->assertArrayNotHasKey('owner', $projected['physical_facts']);
        $this->assertArrayNotHasKey('internal', $projected);
    }

    public function test_missing_evaluation_is_explicit_and_cannot_claim_a_pass(): void
    {
        $data = $this->reportData('ABORTED');
        $data['evaluation'] = ['state' => 'unavailable', 'value' => null];
        $data['configuration'] = ['state' => 'unavailable', 'value' => null];
        ReportData::validate($data);
        $this->assertSame('unavailable', ReportData::project($data, 'customer')['evaluation']['state']);
        $data['run']['outcome'] = 'PASS';
        $this->expectException(\InvalidArgumentException::class);
        ReportData::validate($data);
    }

    #[DataProvider('savedVersions')]
    public function test_retained_evaluator_and_parser_versions_remain_readable(string $evaluator, string $parser): void
    {
        $data = $this->reportData();
        $data['evaluation']['value']['evaluator_version'] = $evaluator;
        $data['components'][] = ['schema_version' => 'component-evidence-1.0', 'parser_version' => $parser, 'facts' => []];
        $this->assertSame($evaluator, ReportData::project($data, 'customer')['evaluation']['value']['evaluator_version']);
        $this->assertSame($parser, ReportData::project($data, 'customer')['components'][0]['parser_version']);
    }

    public static function savedVersions(): array
    {
        return [['evaluator-1.0', 'asicrs-components-1.0'], ['evaluator-1.1', 'asicrs-components-1.1'], ['evaluator-1.2', 'asicrs-components-1.2'], ['evaluator-1.3', 'asicrs-components-1.3'], ['evaluator-1.3', 'asicrs-components-1.4'], ['evaluator-1.3', 'asicrs-components-1.5']];
    }

    #[DataProvider('unknownVersions')]
    public function test_unknown_evaluator_and_parser_versions_are_rejected(string $evaluator, string $parser): void
    {
        $data = $this->reportData();
        $data['evaluation']['value']['evaluator_version'] = $evaluator;
        $data['components'][] = ['schema_version' => 'component-evidence-1.0', 'parser_version' => $parser, 'facts' => []];
        $this->expectException(\InvalidArgumentException::class);
        ReportData::validate($data);
    }

    public static function unknownVersions(): array
    {
        return [['evaluator-99.0', 'asicrs-components-1.0'], ['evaluator-1.0', 'asicrs-components-99.0']];
    }

    public function test_unknown_unavailable_blocked_and_not_applicable_remain_distinct(): void
    {
        $data = $this->reportData();
        foreach (['unknown', 'unavailable', 'blocked', 'not_applicable'] as $state) {
            $data['physical_facts']['sticker_hashrate_ths'] = ['state' => $state, 'value' => null];
            $this->assertSame($state, ReportData::project($data, 'customer')['physical_facts']['sticker_hashrate_ths']['state']);
        }
    }

    public function test_safety_and_correction_versions_retain_the_result(): void
    {
        $data = $this->reportData('FAIL');
        $data['version'] = 2;
        $data['supersedes_id'] = '01K00000000000000000000002';
        $data['change']['kind'] = 'safety';
        $data['safety'] = ['state' => 'attention_required', 'reason' => 'not_stopped', 'event' => ['schema_version' => 'terminal-safety-1.0', 'state' => 'attention_required', 'reason' => 'not_stopped']];
        ReportData::validate($data);
        $this->assertSame('FAIL', ReportData::project($data, 'customer')['run']['outcome']);
        $data['change'] = ['kind' => 'correction', 'actor' => ['id' => 1, 'name' => 'Synthetic operator'], 'reason' => 'Inspected sticker', 'at' => $data['issued_at'], 'fields' => ['sticker_hashrate_ths']];
        ReportData::validate($data);
        $this->assertSame('correction', ReportData::project($data, 'customer')['change']['kind']);
    }

    public function test_unknown_schema_and_bad_references_are_rejected(): void
    {
        foreach (['schema', 'ref', 'hash', 'extra', 'state'] as $corruption) {
            $data = $this->reportData();
            match ($corruption) {
                'schema' => $data['schema_version'] = 'report-data-99.0',
                'ref' => $data['evidence'][0]['ref'] = '../../secret',
                'hash' => $data['evidence'][0]['sha256'] = 'bad',
                'extra' => $data['plausible_default'] = true,
                'state' => $data['physical_facts']['owner'] = ['state' => 'known', 'value' => null],
            };
            try {
                ReportData::validate($data);
                $this->fail('Rejected '.$corruption.' was accepted.');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_same_millisecond_facts_are_unavailable_instead_of_guessing_their_order(): void
    {
        $at = '2026-10-15T06:00:00.000Z';
        $row = ['id' => '01K00000000000000000000001', 'schema_version' => 'chassis-facts-1.0', 'recorded_at' => $at, 'facts' => ['sticker_model' => 'S21', 'sticker_hashrate_ths' => 188, 'owner' => null, 'visual_condition' => null]];
        $physical = ReportData::factsAt($row, $at);
        $this->assertSame(['state' => 'unavailable', 'value' => null], $physical['facts']['sticker_hashrate_ths']);
        $this->assertSame('unavailable', $physical['source']['state']);
        $row['recorded_at'] = '2026-10-15T05:59:59.999Z';
        $this->assertSame(['state' => 'known', 'value' => 188], ReportData::factsAt($row, $at)['facts']['sticker_hashrate_ths']);
    }
}
