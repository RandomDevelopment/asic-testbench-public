<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

class DatabaseShardTest extends TestCase
{
    private function select(string $xml, int $index, int $total): array
    {
        $directory = sys_get_temp_dir().'/database-shard-'.bin2hex(random_bytes(8));
        mkdir($directory);
        file_put_contents($directory.'/inventory.xml', $xml);
        $process = new Process([PHP_BINARY, dirname(__DIR__, 2).'/scripts/testing/database-shard.php', $directory.'/inventory.xml', (string) $index, (string) $total, $directory.'/selection.json']);
        try {
            $status = $process->run();
            $selection = is_file($directory.'/selection.json') ? json_decode(file_get_contents($directory.'/selection.json'), true, flags: JSON_THROW_ON_ERROR) : null;

            return [$status, $process->getOutput(), $selection];
        } finally {
            foreach (glob($directory.'/*') as $file) {
                unlink($file);
            }
            rmdir($directory);
        }
    }

    public function test_partitions_are_complete_disjoint_and_keep_datasets_together(): void
    {
        $ids = ['Tests\\Database\\Alpha::test_first', 'Tests\\Database\\Alpha::test_second#0', 'Tests\\Database\\Alpha::test_second#1', 'Tests\\Database\\Beta::test_third', 'Tests\\Database\\Gamma::test_fourth', 'Tests\\Database\\Gamma::test_fifth', 'Tests\\Database\\Gamma::test_sixth'];
        $xml = '<testSuite xmlns="https://xml.phpunit.de/testSuite"><tests><testClass>';
        foreach (array_reverse($ids) as $id) {
            $xml .= '<testMethod id="'.$id.'"/>';
        }
        $xml .= '</testClass></tests></testSuite>';
        $partitions = [];
        foreach (range(1, 6) as $index) {
            [$status, $filter, $selection] = $this->select($xml, $index, 6);
            $this->assertSame(0, $status);
            $this->assertStringStartsWith('~^', $filter);
            $this->assertSame(count($ids), $selection['discovered']);
            $partitions[] = $selection['selected'];
        }
        $combined = array_merge(...$partitions);
        sort($combined);
        sort($ids);
        $this->assertSame($ids, $combined);
        $this->assertSame([], array_values(array_intersect(...$partitions)));
        foreach ($partitions as $partition) {
            $this->assertTrue(in_array('Tests\\Database\\Alpha::test_second#0', $partition, true) === in_array('Tests\\Database\\Alpha::test_second#1', $partition, true));
        }
    }

    public function test_invalid_inventory_and_shards_fail_closed(): void
    {
        $valid = '<testSuite><testMethod id="Tests\\Database\\Alpha::test_first"/></testSuite>';
        [$status] = $this->select($valid, 1, 6);
        $this->assertSame(0, $status);
        foreach ([['<broken>', 1, 6], ['<testSuite/>', 1, 6], [$valid, 0, 6], [$valid, 7, 6], [$valid, 1, 2], [$valid, 1, 3], [$valid, 1, 4], ['<!DOCTYPE testSuite [<!ENTITY x SYSTEM "file:///etc/passwd">]>'.$valid, 1, 6]] as [$xml, $index, $total]) {
            [$status, $filter, $selection] = $this->select($xml, $index, $total);
            $this->assertNotSame(0, $status);
            $this->assertSame('', $filter);
            $this->assertNull($selection);
        }
    }
}
