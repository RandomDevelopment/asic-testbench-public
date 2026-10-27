<?php

namespace Tests\Unit;

use App\Domain\TextReport;
use App\Infrastructure\Reporting\PdfReport;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\ReportFixtures;

class PdfRenderedPageTest extends TestCase
{
    use ReportFixtures;

    public function test_offline_poppler_semantics_pagination_and_rendered_pages_are_repeatable(): void
    {
        if (! is_executable('/usr/bin/pdftoppm') || ! is_executable('/usr/bin/pdftotext')) {
            $this->markTestSkipped('Poppler tools run in the canonical test image, unavailable on this host.');
        }
        $root = (is_writable('/artifacts') ? '/artifacts' : sys_get_temp_dir()).'/report-pages-'.bin2hex(random_bytes(6));
        mkdir($root, 0700, true);
        $data = $this->reportData('FAIL');
        $data['version'] = 2;
        $data['supersedes_id'] = '01K00000000000000000000002';
        $data['change'] = ['kind' => 'correction', 'actor' => ['id' => 1, 'name' => 'Synthetic operator'], 'reason' => 'Inspected sticker', 'at' => $data['issued_at'], 'fields' => ['sticker_hashrate_ths']];
        foreach (range(1, 80) as $index) {
            $data['evaluation']['value']['result']['faults'][] = ['code' => 'dead_fan', 'severity' => 'error', 'component' => 'fan/'.$index, 'terminal' => true, 'classification' => 'hardware'];
        }
        file_put_contents($root.'/report.pdf', (new PdfReport)->render($data, 'customer'));
        file_put_contents($root.'/report-second.pdf', (new PdfReport)->render($data, 'customer'));
        $extract = new Process(['/usr/bin/pdftotext', '-layout', $root.'/report.pdf', $root.'/report.txt']);
        $extract->mustRun();
        $text = preg_replace('/\s+/u', '', file_get_contents($root.'/report.txt'));
        foreach (TextReport::lines($data, 'customer') as $line) {
            $this->assertStringContainsString(preg_replace('/\s+/u', '', $line), $text);
        }
        foreach (['first', 'second'] as $round) {
            $pdf = $round === 'first' ? '/report.pdf' : '/report-second.pdf';
            (new Process(['/usr/bin/pdftoppm', '-r', '36', '-png', $root.$pdf, $root.'/'.$round]))->mustRun();
        }
        $golden = json_decode(file_get_contents(dirname(__DIR__).'/Fixtures/reports/pdf-layout.json'), true, flags: JSON_THROW_ON_ERROR);
        $pages = glob($root.'/first-*.png');
        $this->assertCount($golden['page_count'], $pages, 'Version 1 layout must preserve the ten-page long-fault fixture.');
        foreach ($pages as $page) {
            $this->assertSame($golden['page_pixels'], array_slice(getimagesize($page), 0, 2));
            $this->assertGreaterThan(1024, filesize($page));
            $this->assertSame($golden['sha256'][basename($page)], hash_file('sha256', $page));
            $this->assertSame(hash_file('sha256', $page), hash_file('sha256', str_replace('/first-', '/second-', $page)));
        }
    }
}
