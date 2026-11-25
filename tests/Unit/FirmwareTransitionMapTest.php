<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class FirmwareTransitionMapTest extends TestCase
{
    public function test_document_and_runtime_map_cover_the_same_paths(): void
    {
        $root = dirname(__DIR__, 2);
        $map = json_decode(file_get_contents($root.'/config/firmware-transitions.json'), true, flags: JSON_THROW_ON_ERROR);
        $labels = [
            'Stock Bitmain' => 'stock',
            'Braiins OS' => 'braiins',
            'LuxOS' => 'luxos',
            'MegaMiner VNish' => 'megaminer',
            'Other VNish' => 'other-vnish',
            'Unknown' => 'unknown',
        ];
        $sections = preg_split('/^## /m', file_get_contents($root.'/docs/firmware-transitions.md'));
        $document = [];
        foreach (array_slice($sections, 1) as $section) {
            [$model] = explode("\n", $section, 2);
            preg_match_all('/^\| ([^|]+) \| ([^|]+) \| (verified|unverified|refused) \| ([^|]+) \| ([^|]+) \| ([^|]+) \| ([^|]+) \|$/m', $section, $rows, PREG_SET_ORDER);
            foreach ($rows as [, $from, $to, $status, $procedure, $package, $checks, $recovery]) {
                $key = $labels[$from].':'.$labels[$to];
                self::assertArrayNotHasKey($key, $document[$model] ?? []);
                $document[$model][$key] = compact('status', 'procedure', 'package', 'checks', 'recovery');
            }
        }
        self::assertSame($document, $map);
        self::assertSame(['Antminer S21', 'Antminer S19j Pro', 'Antminer S21 Pro', 'Antminer S19 family'], array_keys($map));
        foreach ($map as $model => $paths) {
            $firmwares = array_slice(array_values($labels), 0, 4);
            foreach ($firmwares as $from) {
                foreach ($firmwares as $to) {
                    self::assertArrayHasKey($from.':'.$to, $paths, $model);
                }
            }
        }
    }
}
