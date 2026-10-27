<?php

namespace Tests\Unit;

use App\Domain\TextReport;
use App\Infrastructure\Reporting\PdfReport;
use Dompdf\Dompdf;
use PHPUnit\Framework\TestCase;
use Tests\Support\ReportFixtures;

class PdfReportTest extends TestCase
{
    use ReportFixtures;

    public function test_bundled_font_bytes_match_the_documented_provenance(): void
    {
        $fonts = dirname((new \ReflectionClass(Dompdf::class))->getFileName(), 2).'/lib/fonts/';
        $this->assertSame('7da195a74c55bef988d0d48f9508bd5d849425c1770dba5d7bfc6ce9ed848954', hash_file('sha256', $fonts.'DejaVuSans.ttf'));
        $this->assertSame('2bac7acfea072267e034c64c564d701fbd368bd67eb16c10ddd856fd0b5a7845', hash_file('sha256', $fonts.'DejaVuSans.ufm'));
    }

    public function test_pdf_has_stable_bytes_and_frozen_traceability_metadata(): void
    {
        $data = $this->reportData();
        $pdf = new PdfReport;
        $bytes = $pdf->render($data, 'customer');
        $this->assertStringStartsWith('%PDF-', $bytes);
        $this->assertSame(hash('sha256', $bytes), hash('sha256', $pdf->render($data, 'customer')));
        $this->assertStringContainsString('D:20261015060000', $bytes);
        $this->assertStringNotContainsString('192.0.2.1', $bytes);
        $this->assertStringNotContainsString('/JavaScript', $bytes);
        $this->assertStringNotContainsString('/URI', $bytes);
    }

    public function test_pdf_template_uses_exactly_the_text_fields_and_escapes_untrusted_markup(): void
    {
        $data = $this->reportData('FAIL');
        $data['identity']['serial_number']['value'] = '<img src="https://example.invalid/probe"><script>alert(1)</script>';
        $html = (new PdfReport)->html($data, 'customer');
        foreach (TextReport::lines($data, 'customer') as $line) {
            $this->assertStringContainsString(htmlspecialchars($line, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), $html);
        }
        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringNotContainsString('<script', $html);
        $options = (new PdfReport)->options();
        $this->assertFalse($options->getIsRemoteEnabled());
        $this->assertFalse($options->getIsJavascriptEnabled());
        $this->assertFalse($options->getIsPhpEnabled());
        $this->assertSame(['file://'], array_keys($options->getAllowedProtocols()));
    }

    public function test_long_faults_unknowns_and_corrections_create_multiple_pages(): void
    {
        $data = $this->reportData('FAIL');
        $data['version'] = 2;
        $data['supersedes_id'] = '01K00000000000000000000002';
        $data['change'] = ['kind' => 'correction', 'actor' => ['id' => 1, 'name' => 'Synthetic operator'], 'reason' => 'Inspected sticker', 'at' => $data['issued_at'], 'fields' => ['sticker_hashrate_ths']];
        foreach (range(1, 80) as $index) {
            $data['evaluation']['value']['result']['faults'][] = ['code' => 'dead_fan', 'severity' => 'error', 'component' => 'fan/'.$index, 'terminal' => true, 'classification' => 'hardware'];
        }
        $bytes = (new PdfReport)->render($data, 'customer');
        preg_match_all('#/Type\s*/Page\b#', $bytes, $pages);
        $this->assertGreaterThan(2, count($pages[0]));
        $this->assertTrue(str_contains($bytes, iconv('UTF-8', 'UTF-16BE', 'report-pdf-1.0')), 'Frozen template metadata is required.');
    }
}
