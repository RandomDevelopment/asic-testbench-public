<?php

namespace App\Infrastructure\Reporting;

use App\Domain\CanonicalJson;
use App\Domain\TextReport;
use Dompdf\Adapter\CPDF;
use Dompdf\Dompdf;
use Dompdf\Options;
use RuntimeException;

final class PdfReport
{
    public function options(): Options
    {
        $fonts = dirname((new \ReflectionClass(Dompdf::class))->getFileName(), 2).'/lib/fonts';
        $cache = sys_get_temp_dir().'/asic-report-fonts-'.substr(hash('sha256', __DIR__), 0, 16);
        if (! is_dir($cache) && ! mkdir($cache, 0700, true) && ! is_dir($cache)) {
            throw new RuntimeException('PDF font cache unavailable.');
        }
        $options = new Options;
        $options->setPdfBackend('CPDF');
        $options->setIsRemoteEnabled(false);
        $options->setIsJavascriptEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setAllowedProtocols(['file://']);
        $options->setAllowedRemoteHosts([]);
        $options->setChroot([$fonts]);
        $options->setFontDir($fonts);
        $options->setFontCache($cache);
        $options->setTempDir($cache);
        $options->setDefaultFont('DejaVu Sans');
        $options->setIsFontSubsettingEnabled(false);

        return $options;
    }

    /** @param array<string, mixed> $data */
    public function html(array $data, string $audience): string
    {
        $lines = TextReport::lines($data, $audience);
        $content = '';
        foreach ($lines as $line) {
            $content .= '<p>'.htmlspecialchars($line === '' ? ' ' : $line, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'</p>';
        }
        $header = htmlspecialchars($data['report_id'].' / version '.$data['version'].' / '.$audience, ENT_QUOTES, 'UTF-8');

        return '<!doctype html><html><head><meta charset="UTF-8"><style>@page{size:A4 portrait;margin:48pt 36pt 44pt}body{font-family:"DejaVu Sans";font-size:8pt;line-height:1.25}header{position:fixed;top:-30pt;font-size:7pt}p{margin:0 0 2pt;white-space:pre-wrap;overflow-wrap:break-word;word-wrap:break-word}</style></head><body><header>ASIC Testbench '.$header.'</header>'.$content.'</body></html>';
    }

    /** @param array<string, mixed> $data */
    public function render(array $data, string $audience): string
    {
        $dompdf = new Dompdf($this->options());
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->loadHtml($this->html($data, $audience), 'UTF-8');
        $dompdf->render();
        $canvas = $dompdf->getCanvas();
        if (! $canvas instanceof CPDF) {
            throw new RuntimeException('The pinned PDF backend is required.');
        }
        $hash = hash('sha256', CanonicalJson::encode($data));
        $at = new \DateTimeImmutable($data['issued_at']);
        foreach (['Title' => 'ASIC Testbench '.$data['report_id'].' v'.$data['version'], 'Subject' => 'Snapshot SHA256 '.$hash, 'Creator' => $data['templates']['pdf'], 'Producer' => 'dompdf 3.1.6 / CPDF', 'CreationDate' => 'D:'.$at->format('YmdHis')."+00'00'", 'ModDate' => 'D:'.$at->format('YmdHis')."+00'00'"] as $key => $value) {
            $canvas->add_info($key, $value);
        }
        $canvas->get_cpdf()->fileIdentifier = hash('sha256', $hash.':'.$audience.':'.$data['templates']['pdf']);
        $font = $dompdf->getFontMetrics()->getFont('DejaVu Sans');
        $canvas->page_text(36, 815, $data['report_id'].' v'.$data['version'].' | {PAGE_NUM}/{PAGE_COUNT}', $font, 6);

        // Font maps still use zlib, so byte stability requires the pinned runtime.
        return $dompdf->output(['compress' => false]);
    }
}
