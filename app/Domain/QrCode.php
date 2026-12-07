<?php

namespace App\Domain;

use InvalidArgumentException;

/**
 * Offline ISO/IEC 18004 Byte-mode QR code encoder (Error Correction Level M, Versions 1-4).
 */
final class QrCode
{
    /** @var array<int, array{size: int, blocks: int, data_per_block: int, ec_per_block: int, alignment: list<int>, max_bytes: int}> */
    private const array VERSIONS = [
        1 => ['size' => 21, 'blocks' => 1, 'data_per_block' => 16, 'ec_per_block' => 10, 'alignment' => [], 'max_bytes' => 14],
        2 => ['size' => 25, 'blocks' => 1, 'data_per_block' => 28, 'ec_per_block' => 16, 'alignment' => [6, 18], 'max_bytes' => 26],
        3 => ['size' => 29, 'blocks' => 1, 'data_per_block' => 44, 'ec_per_block' => 26, 'alignment' => [6, 22], 'max_bytes' => 42],
        4 => ['size' => 33, 'blocks' => 2, 'data_per_block' => 32, 'ec_per_block' => 18, 'alignment' => [6, 26], 'max_bytes' => 62],
    ];

    /**
     * Encode a payload into a square boolean module matrix (true = dark, false = light).
     *
     * @return list<list<bool>>
     */
    public static function matrix(string $payload): array
    {
        $length = strlen($payload);
        if ($length === 0) {
            throw new InvalidArgumentException('QR payload cannot be empty.');
        }

        $version = self::selectVersion($length);
        $spec = self::VERSIONS[$version];
        $codewords = self::encodeCodewords($payload, $spec['blocks'], $spec['data_per_block'], $spec['ec_per_block']);
        $bits = self::codewordsToBits($codewords);

        $size = $spec['size'];
        [$modules, $reserved] = self::buildFunctionPatterns($version, $size, $spec['alignment']);
        $modules = self::placeDataBits($modules, $reserved, $bits, $size);

        $bestMask = 0;
        $bestPenalty = PHP_INT_MAX;
        $bestGrid = [];

        for ($mask = 0; $mask < 8; $mask++) {
            $candidate = self::applyMask($modules, $reserved, $size, $mask);
            $candidate = self::writeFormatInfo($candidate, $size, $mask);
            $penalty = self::evaluatePenalty($candidate, $size);
            if ($penalty < $bestPenalty) {
                $bestPenalty = $penalty;
                $bestMask = $mask;
                $bestGrid = $candidate;
            }
        }

        // Write final format info onto the winning mask explicitly for clarity.
        return self::writeFormatInfo($bestGrid, $size, $bestMask);
    }

    /**
     * Render an offline self-contained SVG string with the requested quiet zone.
     */
    public static function svg(string $payload, int $quietZone = 4): string
    {
        if ($quietZone < 0 || $quietZone > 16) {
            throw new InvalidArgumentException('Quiet zone must be between 0 and 16 modules.');
        }

        $matrix = self::matrix($payload);
        $size = count($matrix);
        $total = $size + ($quietZone * 2);
        $paths = [];

        foreach ($matrix as $y => $row) {
            $x = 0;
            while ($x < $size) {
                if (! $row[$x]) {
                    $x++;

                    continue;
                }
                $start = $x;
                while ($x < $size && $row[$x]) {
                    $x++;
                }
                $width = $x - $start;
                $px = $start + $quietZone;
                $py = $y + $quietZone;
                $paths[] = "M{$px},{$py}h{$width}v1h-{$width}z";
            }
        }

        $d = implode('', $paths);

        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 '.$total.' '.$total
            .'" shape-rendering="crispEdges"><rect width="100%" height="100%" fill="#ffffff"/>'
            .'<path fill="#000000" d="'.$d.'"/></svg>';
    }

    /**
     * Render a base64 SVG data URI for offline <img> rendering without external fetches.
     */
    public static function svgDataUri(string $payload, int $quietZone = 4): string
    {
        return 'data:image/svg+xml;base64,'.base64_encode(self::svg($payload, $quietZone));
    }

    private static function selectVersion(int $byteLength): int
    {
        foreach (self::VERSIONS as $version => $spec) {
            if ($byteLength <= $spec['max_bytes']) {
                return $version;
            }
        }

        throw new InvalidArgumentException('QR payload exceeds supported Version 4 capacity (62 bytes).');
    }

    /**
     * @return list<int>
     */
    private static function encodeCodewords(string $payload, int $blocks, int $dataPerBlock, int $ecPerBlock): array
    {
        $totalData = $blocks * $dataPerBlock;
        $bitStream = [];
        self::appendBits($bitStream, 0b0100, 4); // Byte mode
        self::appendBits($bitStream, strlen($payload), 8);

        $bytes = strlen($payload);
        for ($i = 0; $i < $bytes; $i++) {
            self::appendBits($bitStream, ord($payload[$i]), 8);
        }

        $capacityBits = $totalData * 8;
        $terminator = min(4, $capacityBits - count($bitStream));
        if ($terminator > 0) {
            self::appendBits($bitStream, 0, $terminator);
        }
        while ((count($bitStream) % 8) !== 0) {
            $bitStream[] = 0;
        }

        $dataCodewords = [];
        $bitCount = count($bitStream);
        for ($i = 0; $i < $bitCount; $i += 8) {
            $byte = 0;
            for ($b = 0; $b < 8; $b++) {
                $byte = ($byte << 1) | $bitStream[$i + $b];
            }
            $dataCodewords[] = $byte;
        }

        $padBytes = [0xEC, 0x11];
        $padIndex = 0;
        while (count($dataCodewords) < $totalData) {
            $dataCodewords[] = $padBytes[$padIndex % 2];
            $padIndex++;
        }

        $dataBlocks = [];
        $ecBlocks = [];
        $generator = self::rsGenerator($ecPerBlock);

        for ($b = 0; $b < $blocks; $b++) {
            $blockData = array_slice($dataCodewords, $b * $dataPerBlock, $dataPerBlock);
            $dataBlocks[] = $blockData;
            $ecBlocks[] = self::rsRemainder($blockData, $generator);
        }

        $interleaved = [];
        for ($i = 0; $i < $dataPerBlock; $i++) {
            for ($b = 0; $b < $blocks; $b++) {
                $interleaved[] = $dataBlocks[$b][$i];
            }
        }
        for ($i = 0; $i < $ecPerBlock; $i++) {
            for ($b = 0; $b < $blocks; $b++) {
                $interleaved[] = $ecBlocks[$b][$i];
            }
        }

        return $interleaved;
    }

    /**
     * @param  list<int>  $bits
     */
    private static function appendBits(array &$bits, int $value, int $length): void
    {
        for ($shift = $length - 1; $shift >= 0; $shift--) {
            $bits[] = ($value >> $shift) & 1;
        }
    }

    /**
     * @param  list<int>  $codewords
     * @return list<int>
     */
    private static function codewordsToBits(array $codewords): array
    {
        $bits = [];
        foreach ($codewords as $word) {
            self::appendBits($bits, $word, 8);
        }

        return $bits;
    }

    /**
     * @return list<int>
     */
    private static function rsGenerator(int $degree): array
    {
        $poly = [1];
        for ($i = 0; $i < $degree; $i++) {
            $poly = self::gfPolyMultiply($poly, [1, self::gfExp($i)]);
        }

        return $poly;
    }

    /**
     * @param  list<int>  $data
     * @param  list<int>  $generator
     * @return list<int>
     */
    private static function rsRemainder(array $data, array $generator): array
    {
        $ecLength = count($generator) - 1;
        $buffer = array_merge($data, array_fill(0, $ecLength, 0));
        $dataLength = count($data);

        for ($i = 0; $i < $dataLength; $i++) {
            $factor = $buffer[$i];
            if ($factor === 0) {
                continue;
            }
            for ($j = 0; $j <= $ecLength; $j++) {
                $buffer[$i + $j] ^= self::gfMultiply($generator[$j], $factor);
            }
        }

        return array_slice($buffer, $dataLength);
    }

    /**
     * @param  list<int>  $a
     * @param  list<int>  $b
     * @return list<int>
     */
    private static function gfPolyMultiply(array $a, array $b): array
    {
        $result = array_fill(0, count($a) + count($b) - 1, 0);
        foreach ($a as $i => $va) {
            foreach ($b as $j => $vb) {
                $result[$i + $j] ^= self::gfMultiply($va, $vb);
            }
        }

        return $result;
    }

    private static function gfMultiply(int $a, int $b): int
    {
        if ($a === 0 || $b === 0) {
            return 0;
        }
        $tables = self::gfTables();

        return $tables['exp'][$tables['log'][$a] + $tables['log'][$b]];
    }

    private static function gfExp(int $exponent): int
    {
        return self::gfTables()['exp'][$exponent];
    }

    /**
     * @return array{exp: list<int>, log: list<int>}
     */
    private static function gfTables(): array
    {
        /** @var array{exp: list<int>, log: list<int>}|null $cache */
        static $cache = null;
        if ($cache !== null) {
            return $cache;
        }

        $exp = array_fill(0, 512, 0);
        $log = array_fill(0, 256, 0);
        $value = 1;
        for ($i = 0; $i < 255; $i++) {
            $exp[$i] = $value;
            $log[$value] = $i;
            $value <<= 1;
            if (($value & 0x100) !== 0) {
                $value ^= 0x11D;
            }
        }
        for ($i = 255; $i < 512; $i++) {
            $exp[$i] = $exp[$i - 255];
        }

        $cache = ['exp' => $exp, 'log' => $log];

        return $cache;
    }

    /**
     * @param  list<int>  $alignmentCenters
     * @return array{0: array<int, array<int, bool>>, 1: array<int, array<int, bool>>}
     */
    private static function buildFunctionPatterns(int $version, int $size, array $alignmentCenters): array
    {
        $modules = array_fill(0, $size, array_fill(0, $size, false));
        $reserved = array_fill(0, $size, array_fill(0, $size, false));

        // Finder patterns + 1-module white separators.
        foreach ([[0, 0], [0, $size - 7], [$size - 7, 0]] as [$top, $left]) {
            for ($dr = -1; $dr <= 7; $dr++) {
                for ($dc = -1; $dc <= 7; $dc++) {
                    $r = $top + $dr;
                    $c = $left + $dc;
                    if ($r < 0 || $r >= $size || $c < 0 || $c >= $size) {
                        continue;
                    }
                    $dark = $dr >= 0 && $dr <= 6 && $dc >= 0 && $dc <= 6 && (
                        $dr === 0 || $dr === 6 || $dc === 0 || $dc === 6
                        || ($dr >= 2 && $dr <= 4 && $dc >= 2 && $dc <= 4)
                    );
                    $modules[$r][$c] = $dark;
                    $reserved[$r][$c] = true;
                }
            }
        }

        // Alignment patterns (skip corners overlapping finder patterns).
        foreach ($alignmentCenters as $cr) {
            foreach ($alignmentCenters as $cc) {
                if ($reserved[$cr][$cc]) {
                    continue;
                }
                for ($dr = -2; $dr <= 2; $dr++) {
                    for ($dc = -2; $dc <= 2; $dc++) {
                        $r = $cr + $dr;
                        $c = $cc + $dc;
                        $modules[$r][$c] = abs($dr) === 2 || abs($dc) === 2 || ($dr === 0 && $dc === 0);
                        $reserved[$r][$c] = true;
                    }
                }
            }
        }

        // Timing patterns along row 6 and column 6.
        for ($i = 8; $i < $size - 8; $i++) {
            $dark = ($i % 2) === 0;
            $modules[6][$i] = $dark;
            $reserved[6][$i] = true;
            $modules[$i][6] = $dark;
            $reserved[$i][6] = true;
        }

        // Fixed dark module and reserved format information coordinates.
        $modules[(4 * $version) + 9][8] = true;
        $reserved[(4 * $version) + 9][8] = true;

        for ($i = 0; $i <= 8; $i++) {
            if ($i !== 6) {
                $reserved[8][$i] = true;
                $reserved[$i][8] = true;
            }
        }
        for ($i = $size - 8; $i < $size; $i++) {
            $reserved[8][$i] = true;
        }
        for ($i = $size - 7; $i < $size; $i++) {
            $reserved[$i][8] = true;
        }

        return [$modules, $reserved];
    }

    /**
     * @param  array<int, array<int, bool>>  $modules
     * @param  array<int, array<int, bool>>  $reserved
     * @param  list<int>  $bits
     * @return array<int, array<int, bool>>
     */
    private static function placeDataBits(array $modules, array $reserved, array $bits, int $size): array
    {
        $bitIndex = 0;
        $totalBits = count($bits);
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
                    $modules[$row][$col] = $bitIndex < $totalBits && $bits[$bitIndex] === 1;
                    $bitIndex++;
                }
            }
            $upward = ! $upward;
        }

        return $modules;
    }

    /**
     * @param  array<int, array<int, bool>>  $modules
     * @param  array<int, array<int, bool>>  $reserved
     * @return list<list<bool>>
     */
    private static function applyMask(array $modules, array $reserved, int $size, int $mask): array
    {
        $result = [];
        for ($r = 0; $r < $size; $r++) {
            $row = [];
            for ($c = 0; $c < $size; $c++) {
                $cell = $modules[$r][$c];
                if (! $reserved[$r][$c] && self::maskBit($mask, $r, $c)) {
                    $cell = ! $cell;
                }
                $row[] = $cell;
            }
            $result[] = $row;
        }

        return $result;
    }

    private static function maskBit(int $mask, int $r, int $c): bool
    {
        return match ($mask) {
            0 => (($r + $c) % 2) === 0,
            1 => ($r % 2) === 0,
            2 => ($c % 3) === 0,
            3 => (($r + $c) % 3) === 0,
            4 => ((intdiv($r, 2) + intdiv($c, 3)) % 2) === 0,
            5 => ((($r * $c) % 2) + (($r * $c) % 3)) === 0,
            6 => (((($r * $c) % 2) + (($r * $c) % 3)) % 2) === 0,
            7 => (((($r + $c) % 2) + (($r * $c) % 3)) % 2) === 0,
            default => throw new InvalidArgumentException('Unknown QR mask pattern.'),
        };
    }

    /**
     * @param  list<list<bool>>  $modules
     * @return list<list<bool>>
     */
    private static function writeFormatInfo(array $modules, int $size, int $mask): array
    {
        // Level M indicator is 0b00, so 5-bit format payload equals $mask (0..7).
        $data = $mask & 0x7;
        $rem = $data << 10;
        for ($bit = 14; $bit >= 10; $bit--) {
            if (($rem & (1 << $bit)) !== 0) {
                $rem ^= 0x537 << ($bit - 10);
            }
        }
        $format = (($data << 10) | $rem) ^ 0x5412;

        // Copy 1: top-left (MSB bit 14 at (8,0) down to LSB bit 0 at (0,8)).
        $copy1Cols = [0, 1, 2, 3, 4, 5, 7, 8];
        foreach ($copy1Cols as $idx => $col) {
            $modules[8][$col] = (($format >> (14 - $idx)) & 1) === 1;
        }
        $copy1Rows = [7, 5, 4, 3, 2, 1, 0];
        foreach ($copy1Rows as $idx => $row) {
            $modules[$row][8] = (($format >> (6 - $idx)) & 1) === 1;
        }

        // Copy 2: bottom-left vertical (bits 14..8) and top-right horizontal (bits 7..0).
        for ($i = 0; $i < 7; $i++) {
            $modules[$size - 1 - $i][8] = (($format >> (14 - $i)) & 1) === 1;
        }
        for ($i = 0; $i < 8; $i++) {
            $modules[8][$size - 8 + $i] = (($format >> (7 - $i)) & 1) === 1;
        }

        return array_map(array_values(...), $modules);
    }

    /**
     * @param  list<list<bool>>  $modules
     */
    private static function evaluatePenalty(array $modules, int $size): int
    {
        $penalty = 0;

        // N1 + N3 across rows and columns.
        for ($axis = 0; $axis < 2; $axis++) {
            for ($i = 0; $i < $size; $i++) {
                $runColor = false;
                $runLength = 0;
                $line = [];
                for ($j = 0; $j < $size; $j++) {
                    $cell = $axis === 0 ? $modules[$i][$j] : $modules[$j][$i];
                    $line[] = $cell ? 1 : 0;
                    if ($j === 0 || $cell !== $runColor) {
                        $runColor = $cell;
                        $runLength = 1;
                    } else {
                        $runLength++;
                        if ($runLength === 5) {
                            $penalty += 3;
                        } elseif ($runLength > 5) {
                            $penalty++;
                        }
                    }
                }
                for ($k = 0; $k <= $size - 11; $k++) {
                    $slice = array_slice($line, $k, 11);
                    if ($slice === [1, 0, 1, 1, 1, 0, 1, 0, 0, 0, 0] || $slice === [0, 0, 0, 0, 1, 0, 1, 1, 1, 0, 1]) {
                        $penalty += 40;
                    }
                }
            }
        }

        // N2: 2x2 blocks of identical color.
        for ($r = 0; $r < $size - 1; $r++) {
            for ($c = 0; $c < $size - 1; $c++) {
                $cell = $modules[$r][$c];
                if ($cell === $modules[$r][$c + 1]
                    && $cell === $modules[$r + 1][$c]
                    && $cell === $modules[$r + 1][$c + 1]) {
                    $penalty += 3;
                }
            }
        }

        // N4: balance of dark modules vs total modules.
        $dark = 0;
        foreach ($modules as $row) {
            foreach ($row as $cell) {
                if ($cell) {
                    $dark++;
                }
            }
        }
        $percent = ($dark * 100.0) / ($size * $size);
        $prev = intdiv((int) floor($percent), 5) * 5;
        $next = $prev + 5;
        $penalty += min(intdiv(abs($prev - 50), 5), intdiv(abs($next - 50), 5)) * 10;

        return $penalty;
    }
}
