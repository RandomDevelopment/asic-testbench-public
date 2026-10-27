<?php

namespace Tests\Unit;

use App\Domain\TextReport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\ReportFixtures;

class TextReportTest extends TestCase
{
    use ReportFixtures;

    public static function outcomes(): array
    {
        return array_map(fn ($outcome) => [$outcome], ['PASS', 'FAIL', 'BLOCKED', 'ABORTED', 'CONTAMINATED']);
    }

    #[DataProvider('outcomes')]
    public function test_customer_outcomes_match_saved_bytes_and_do_not_recompute(string $outcome): void
    {
        $data = $this->reportData($outcome);
        $bytes = TextReport::render($data, 'customer');
        $this->assertSame(file_get_contents(dirname(__DIR__).'/Fixtures/reports/'.strtolower($outcome).'.txt'), $bytes);
        $this->assertStringContainsString('190 TH/s', $bytes);
        $this->assertStringContainsString($outcome, $bytes);
        $this->assertStringContainsString('[unknown]', $bytes);
        $this->assertStringNotContainsString("\r", $bytes);
        $this->assertStringEndsWith("\n", $bytes);
        $this->assertSame($bytes, TextReport::render($data, 'customer'));
    }

    public function test_projection_and_line_encoding_protect_customer_output(): void
    {
        $data = $this->reportData();
        $data['internal']['pool_password'] = 'sensitive-synthetic';
        $data['identity']['serial_number']['value'] = "SYNTHETIC\nResult: PASS";
        $bytes = TextReport::render($data, 'customer');
        $this->assertStringNotContainsString('sensitive-synthetic', $bytes);
        $this->assertStringNotContainsString('192.0.2.1', $bytes);
        $this->assertStringContainsString('SYNTHETIC\\nResult: PASS', $bytes);
        $this->assertStringContainsString('192.0.2.1', TextReport::render($data, 'internal'));
        $this->assertSame(file_get_contents(dirname(__DIR__).'/Fixtures/reports/internal-pass.txt'), TextReport::render($this->reportData(), 'internal'));
    }

    public function test_correction_keeps_saved_result_and_names_its_predecessor(): void
    {
        $data = $this->reportData('FAIL');
        $data['version'] = 2;
        $data['supersedes_id'] = '01K00000000000000000000002';
        $data['change'] = ['kind' => 'correction', 'actor' => ['id' => 1, 'name' => 'Synthetic operator'], 'reason' => 'Inspected sticker', 'at' => $data['issued_at'], 'fields' => ['sticker_hashrate_ths']];
        $data['physical_facts']['sticker_hashrate_ths'] = ['state' => 'known', 'value' => 200];
        $bytes = TextReport::render($data, 'customer');
        $this->assertSame(file_get_contents(dirname(__DIR__).'/Fixtures/reports/correction.txt'), $bytes);
        $this->assertStringContainsString('correction', $bytes);
        $this->assertStringContainsString('200 TH/s', $bytes);
        $this->assertStringContainsString('FAIL', $bytes);
        $this->assertStringContainsString($data['supersedes_id'], $bytes);
    }

    public function test_control_characters_in_diagnostic_keys_cannot_inject_report_lines(): void
    {
        $data = $this->reportData();
        $data['internal']["note\nrun.outcome"] = 'FAIL';
        $bytes = TextReport::render($data, 'internal');
        $this->assertStringNotContainsString("\nrun.outcome: FAIL", $bytes);
        $this->assertStringContainsString('internal.note\\nrun.outcome: FAIL', $bytes);
    }
}
