<?php

namespace Tests\Unit;

use App\Application\ApplianceAddress;
use App\Domain\QrCode;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class QrCodeTest extends TestCase
{
    public function test_svg_encodes_ipv4_urls_offline_across_versions_and_round_trips_through_independent_decoder(): void
    {
        $cases = [
            'http://1.1.1.1' => 21,
            'http://10.0.3.116/' => 25,
            'http://192.168.100.250/' => 25,
            'https://192.168.100.250:8443/' => 29,
            'http://192.168.100.250:8080/long-version-four-roundtrip-check/' => 33,
        ];

        foreach ($cases as $payload => $expectedSize) {
            $svg = QrCode::svg($payload);
            $withoutXmlns = str_replace('xmlns="http://www.w3.org/2000/svg"', '', $svg);
            $this->assertStringNotContainsString('http://', $withoutXmlns);
            $this->assertStringNotContainsString('https://', $withoutXmlns);
            $this->assertStringNotContainsString('<script', strtolower($svg));
            $this->assertStringStartsWith('<svg xmlns="http://www.w3.org/2000/svg"', $svg);

            $dataUri = QrCode::svgDataUri($payload);
            $this->assertStringStartsWith('data:image/svg+xml;base64,', $dataUri);
            $this->assertSame($svg, base64_decode(substr($dataUri, strlen('data:image/svg+xml;base64,')), true));

            $decoded = $this->decodeSvgQr($svg, $expectedSize);
            $this->assertSame($payload, $decoded);
        }
    }

    public function test_invalid_qr_payload_lengths_and_quiet_zones_are_rejected(): void
    {
        foreach (['', str_repeat('a', 63)] as $payload) {
            try {
                QrCode::matrix($payload);
                $this->fail('Expected InvalidArgumentException for payload length '.strlen($payload));
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        try {
            QrCode::svg('http://10.0.3.116/', -1);
            $this->fail('Expected InvalidArgumentException for negative quiet zone');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_appliance_url_normalizer_rejects_secrets_paths_and_unusable_addresses(): void
    {
        $this->assertSame('http://10.0.3.116/', ApplianceAddress::normalizeUrl('http://10.0.3.116'));
        $this->assertSame('http://10.0.3.116/', ApplianceAddress::normalizeUrl('HTTP://10.0.3.116:80/'));
        $this->assertSame('https://10.0.3.116/', ApplianceAddress::normalizeUrl('https://10.0.3.116:443/'));
        $this->assertSame('http://192.168.1.42:8080/', ApplianceAddress::normalizeUrl('http://192.168.1.42:8080/'));

        foreach ([
            '',
            'http://localhost/',
            'http://127.0.0.1/',
            'http://169.254.1.10/',
            'http://0.0.0.0/',
            'http://224.0.0.1/',
            'http://255.255.255.255/',
            'http://user:secret@10.0.3.116/',
            'http://10.0.3.116/?token=secret',
            'http://10.0.3.116/onboarding?setup_code=secret',
            'http://10.0.3.116/#fragment',
            'ftp://10.0.3.116/',
            'http://10.0.3.116:0/',
            'http://10.0.3.116:65536/',
            'http://10.0.3.116:080/',
        ] as $rejected) {
            $this->assertNull(ApplianceAddress::normalizeUrl($rejected), $rejected);
        }
    }

    private function decodeSvgQr(string $svg, int $expectedSize): string
    {
        $this->assertSame(1, preg_match('/viewBox="0 0 (\d+) (\d+)"/', $svg, $box));
        $total = (int) $box[1];
        $this->assertSame($total, (int) $box[2]);
        $quiet = 4;
        $this->assertSame($expectedSize + (2 * $quiet), $total);

        $grid = array_fill(0, $total, array_fill(0, $total, false));
        $this->assertSame(1, preg_match('/<path fill="#000000" d="([^"]*)"/', $svg, $pathMatch));
        preg_match_all('/M(\d+),(\d+)h(\d+)v1h-\d+z/', $pathMatch[1], $runs, PREG_SET_ORDER);
        foreach ($runs as $run) {
            $x0 = (int) $run[1];
            $y0 = (int) $run[2];
            $width = (int) $run[3];
            for ($dx = 0; $dx < $width; $dx++) {
                $grid[$y0][$x0 + $dx] = true;
            }
        }

        // Verify full 4-module white quiet zone on all edges.
        for ($r = 0; $r < $total; $r++) {
            for ($c = 0; $c < $total; $c++) {
                if ($r < $quiet || $r >= $total - $quiet || $c < $quiet || $c >= $total - $quiet) {
                    $this->assertFalse($grid[$r][$c], "Quiet zone violation at ({$r}, {$c})");
                }
            }
        }

        $size = $expectedSize;
        $version = intdiv($size - 17, 4);
        $matrix = [];
        for ($r = 0; $r < $size; $r++) {
            $matrix[] = array_slice($grid[$r + $quiet], $quiet, $size);
        }

        // Read both format copies and verify BCH(15,5) integrity and agreement.
        $copy1 = 0;
        foreach ([0, 1, 2, 3, 4, 5, 7, 8] as $col) {
            $copy1 = ($copy1 << 1) | ($matrix[8][$col] ? 1 : 0);
        }
        foreach ([7, 5, 4, 3, 2, 1, 0] as $row) {
            $copy1 = ($copy1 << 1) | ($matrix[$row][8] ? 1 : 0);
        }

        $copy2 = 0;
        for ($i = 0; $i < 7; $i++) {
            $copy2 = ($copy2 << 1) | ($matrix[$size - 1 - $i][8] ? 1 : 0);
        }
        for ($i = 0; $i < 8; $i++) {
            $copy2 = ($copy2 << 1) | ($matrix[8][$size - 8 + $i] ? 1 : 0);
        }

        $this->assertSame($copy1, $copy2, 'Format information copies disagree');
        $rawFormat = $copy1 ^ 0x5412;
        $rem = $rawFormat;
        for ($bit = 14; $bit >= 10; $bit--) {
            if (($rem & (1 << $bit)) !== 0) {
                $rem ^= 0x537 << ($bit - 10);
            }
        }
        $this->assertSame(0, $rem, 'Format BCH syndrome is non-zero');
        $dataFormat = $rawFormat >> 10;
        $this->assertSame(0, ($dataFormat >> 3) & 0x3, 'Expected EC level M (0b00)');
        $mask = $dataFormat & 0x7;

        // Mark function modules identically to ISO/IEC 18004 to extract data bits.
        $reserved = array_fill(0, $size, array_fill(0, $size, false));
        foreach ([[0, 0], [0, $size - 7], [$size - 7, 0]] as [$top, $left]) {
            for ($dr = -1; $dr <= 7; $dr++) {
                for ($dc = -1; $dc <= 7; $dc++) {
                    $r = $top + $dr;
                    $c = $left + $dc;
                    if ($r >= 0 && $r < $size && $c >= 0 && $c < $size) {
                        $reserved[$r][$c] = true;
                    }
                }
            }
        }
        $alignments = match ($version) {
            1 => [],
            2 => [6, 18],
            3 => [6, 22],
            4 => [6, 26],
            default => throw new InvalidArgumentException('Unexpected version'),
        };
        foreach ($alignments as $cr) {
            foreach ($alignments as $cc) {
                if ($reserved[$cr][$cc]) {
                    continue;
                }
                for ($dr = -2; $dr <= 2; $dr++) {
                    for ($dc = -2; $dc <= 2; $dc++) {
                        $reserved[$cr + $dr][$cc + $dc] = true;
                    }
                }
            }
        }
        for ($i = 8; $i < $size - 8; $i++) {
            $reserved[6][$i] = true;
            $reserved[$i][6] = true;
        }
        $this->assertTrue($matrix[(4 * $version) + 9][8], 'Dark module missing');
        $reserved[(4 * $version) + 9][8] = true;
        for ($i = 0; $i <= 8; $i++) {
            $reserved[8][$i] = true;
            $reserved[$i][8] = true;
        }
        for ($i = $size - 8; $i < $size; $i++) {
            $reserved[8][$i] = true;
        }
        for ($i = $size - 7; $i < $size; $i++) {
            $reserved[$i][8] = true;
        }

        // Read unmasked zig-zag bitstream.
        $bits = [];
        $upward = true;
        for ($right = $size - 1; $right >= 1; $right -= 2) {
            if ($right === 6) {
                $right = 5;
            }
            for ($step = 0; $step < $size; $step++) {
                $row = $upward ? ($size - 1 - $step) : $step;
                for ($offset = 0; $offset < 2; $offset++) {
                    $col = $right - $offset;
                    if ($reserved[$row][$col]) {
                        continue;
                    }
                    $masked = match ($mask) {
                        0 => (($row + $col) % 2) === 0,
                        1 => ($row % 2) === 0,
                        2 => ($col % 3) === 0,
                        3 => (($row + $col) % 3) === 0,
                        4 => ((intdiv($row, 2) + intdiv($col, 3)) % 2) === 0,
                        5 => ((($row * $col) % 2) + (($row * $col) % 3)) === 0,
                        6 => (((($row * $col) % 2) + (($row * $col) % 3)) % 2) === 0,
                        7 => (((($row + $col) % 2) + (($row * $col) % 3)) % 2) === 0,
                    };
                    $bits[] = ($matrix[$row][$col] xor $masked) ? 1 : 0;
                }
            }
            $upward = ! $upward;
        }

        [$blocks, $dataPerBlock, $ecPerBlock] = match ($version) {
            1 => [1, 16, 10],
            2 => [1, 28, 16],
            3 => [1, 44, 26],
            4 => [2, 32, 18],
        };
        $totalCodewords = $blocks * ($dataPerBlock + $ecPerBlock);
        $codewords = [];
        for ($i = 0; $i < $totalCodewords; $i++) {
            $word = 0;
            for ($b = 0; $b < 8; $b++) {
                $word = ($word << 1) | $bits[($i * 8) + $b];
            }
            $codewords[] = $word;
        }

        // De-interleave blocks and independently verify all Reed-Solomon syndromes equal zero.
        $dataBlocks = array_fill(0, $blocks, []);
        $ecBlocks = array_fill(0, $blocks, []);
        $idx = 0;
        for ($i = 0; $i < $dataPerBlock; $i++) {
            for ($b = 0; $b < $blocks; $b++) {
                $dataBlocks[$b][] = $codewords[$idx++];
            }
        }
        for ($i = 0; $i < $ecPerBlock; $i++) {
            for ($b = 0; $b < $blocks; $b++) {
                $ecBlocks[$b][] = $codewords[$idx++];
            }
        }

        $exp = array_fill(0, 512, 0);
        $log = array_fill(0, 256, 0);
        $val = 1;
        for ($i = 0; $i < 255; $i++) {
            $exp[$i] = $val;
            $log[$val] = $i;
            $val <<= 1;
            if (($val & 0x100) !== 0) {
                $val ^= 0x11D;
            }
        }
        for ($i = 255; $i < 512; $i++) {
            $exp[$i] = $exp[$i - 255];
        }
        for ($b = 0; $b < $blocks; $b++) {
            $block = array_merge($dataBlocks[$b], $ecBlocks[$b]);
            for ($root = 0; $root < $ecPerBlock; $root++) {
                $eval = 0;
                $x = $exp[$root];
                foreach ($block as $coeff) {
                    $eval = $eval === 0 ? $coeff : ($exp[$log[$eval] + $log[$x]] ^ $coeff);
                }
                $this->assertSame(0, $eval, "RS syndrome {$root} failed in block {$b}");
            }
        }

        $dataBytes = array_merge(...$dataBlocks);
        $dataBits = [];
        foreach ($dataBytes as $byte) {
            for ($s = 7; $s >= 0; $s--) {
                $dataBits[] = ($byte >> $s) & 1;
            }
        }
        $mode = ($dataBits[0] << 3) | ($dataBits[1] << 2) | ($dataBits[2] << 1) | $dataBits[3];
        $this->assertSame(0b0100, $mode, 'Expected Byte mode indicator');
        $count = 0;
        for ($i = 0; $i < 8; $i++) {
            $count = ($count << 1) | $dataBits[4 + $i];
        }
        $out = '';
        for ($i = 0; $i < $count; $i++) {
            $ch = 0;
            for ($b = 0; $b < 8; $b++) {
                $ch = ($ch << 1) | $dataBits[12 + ($i * 8) + $b];
            }
            $out .= chr($ch);
        }

        return $out;
    }
}
