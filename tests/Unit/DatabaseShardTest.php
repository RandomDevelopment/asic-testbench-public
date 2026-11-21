<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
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
        foreach (range(1, 24) as $index) {
            $ids[] = 'Tests\\Database\\Probe::test_case_'.$index;
        }
        $xml = '<testSuite xmlns="https://xml.phpunit.de/testSuite"><tests><testClass>';
        foreach (array_reverse($ids) as $id) {
            $xml .= '<testMethod id="'.$id.'"/>';
        }
        $xml .= '</testClass></tests></testSuite>';
        $partitions = [];
        foreach (range(1, 30) as $index) {
            [$status, $filter, $selection] = $this->select($xml, $index, 30);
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

    public function test_case_counts_balance_heavy_methods_and_ignore_discovery_order(): void
    {
        $ids = [];
        foreach (range(0, 89) as $index) {
            $method = 'Tests\\Database\\Probe::test_case_'.sprintf('%03d', $index);
            foreach ($index % 30 === 0 ? range(0, 13) : [null] as $dataset) {
                $ids[] = $method.($dataset === null ? '' : '#'.$dataset);
            }
        }
        $partitions = [];
        foreach ([$ids, array_reverse($ids)] as $order) {
            $xml = '<testSuite>';
            foreach ($order as $id) {
                $xml .= '<testMethod id="'.$id.'"/>';
            }
            $xml .= '</testSuite>';
            $selections = [];
            foreach ([1, 4, 30] as $index) {
                [$status, $filter, $selection] = $this->select($xml, $index, 30);
                $this->assertSame(0, $status);
                $this->assertSame(hash('sha256', $xml), $selection['inventory_sha256']);
                $selections[] = $selection['selected'];
                foreach ($selection['selected'] as $id) {
                    $name = str_replace('\\\\', '\\', explode('#', $id, 2)[0]);
                    $this->assertSame(1, preg_match($filter, $name.(str_contains($id, '#') ? ' with data set #0' : '')));
                }
            }
            $partitions[] = $selections;
        }
        $this->assertSame($partitions[0], $partitions[1]);
        $this->assertSame(14, max(array_map('count', $partitions[0])));
        $this->assertSame(14, count($partitions[0][0]));
        $this->assertSame('Tests\\Database\\Probe::test_case_000#0', $partitions[0][0][0]);
    }

    public static function expensiveWorkflows(): array
    {
        $history = 'Tests\\Database\\ReportTest::test_reports_page_keeps_runs_older_than_fifty_reachable_for_history_and_correction';
        $evaluation = 'Tests\\Database\\EvaluationTest::test_controlled_complete_interval_freezes_pass_with_reproducible_inputs_and_safety_pending';
        $stabilization = 'Tests\\Database\\EvaluationTest::test_final_grading_loads_nonterminal_stabilization_faults';

        return [
            'history' => [[$history]],
            'evaluation' => [[$evaluation]],
            'stabilization' => [[$stabilization]],
            'all' => [[$history, $evaluation, $stabilization]],
        ];
    }

    #[DataProvider('expensiveWorkflows')]
    public function test_expensive_workflows_have_their_own_shards_and_other_cases_execute_once(array $dedicated): void
    {
        $ids = $dedicated;
        foreach (range(0, 59) as $index) {
            $ids[] = 'Tests\\Database\\Probe::test_case_'.sprintf('%03d', $index);
        }
        $partitions = [];
        foreach ([$ids, array_reverse($ids)] as $order) {
            $xml = '<testSuite>';
            foreach ($order as $id) {
                $xml .= '<testMethod id="'.$id.'"/>';
            }
            $xml .= '</testSuite>';
            $selections = [];
            foreach (range(1, 30) as $index) {
                [$status, , $selection] = $this->select($xml, $index, 30);
                $this->assertSame(0, $status);
                $this->assertSame(count($ids), $selection['discovered']);
                $selections[] = $selection['selected'];
            }
            foreach ($dedicated as $position => $method) {
                $this->assertSame([$method], $selections[$position]);
            }
            $combined = array_merge(...$selections);
            sort($combined);
            $expected = $ids;
            sort($expected);
            $this->assertSame($expected, $combined);
            $this->assertLessThanOrEqual(3, max(array_map('count', array_slice($selections, count($dedicated)))));
            $partitions[] = $selections;
        }
        $this->assertSame($partitions[0], $partitions[1]);
    }

    public function test_invalid_inventory_and_shards_fail_closed(): void
    {
        $valid = '<testSuite><testMethod id="Tests\\Database\\Alpha::test_first"/></testSuite>';
        [$status] = $this->select($valid, 1, 30);
        $this->assertSame(0, $status);
        foreach ([['<broken>', 1, 30], ['<testSuite/>', 1, 30], [$valid, 0, 30], [$valid, 31, 30], [$valid, 2, 30], [$valid, 1, 2], [$valid, 1, 3], [$valid, 1, 4], [$valid, 1, 6], ['<!DOCTYPE testSuite [<!ENTITY x SYSTEM "file:///etc/passwd">]>'.$valid, 1, 30]] as [$xml, $index, $total]) {
            [$status, $filter, $selection] = $this->select($xml, $index, $total);
            $this->assertNotSame(0, $status);
            $this->assertSame('', $filter);
            $this->assertNull($selection);
        }
    }

    public function test_class_grouping_preserves_each_shards_case_count_and_complete_provider_families(): void
    {
        $dedicated = self::expensiveWorkflows()['all'][0];
        $ids = $dedicated;
        foreach (range(0, 26) as $group) {
            foreach (['a', 'b'] as $method) {
                foreach (range(0, 1) as $dataset) {
                    $ids[] = 'Tests\\Database\\Group'.sprintf('%03d', $group).'::test_'.$method.'#'.$dataset;
                }
            }
        }
        $partitions = [];
        foreach ([$ids, array_reverse($ids)] as $order) {
            $xml = '<testSuite>';
            foreach ($order as $id) {
                $xml .= '<testMethod id="'.$id.'"/>';
            }
            $xml .= '</testSuite>';
            $selections = [];
            foreach (range(1, 30) as $index) {
                [$status, $filter, $selection] = $this->select($xml, $index, 30);
                $this->assertSame(0, $status);
                $selected = $selection['selected'];
                $selections[] = $selected;
                $this->assertSame(hash('sha256', $xml), $selection['inventory_sha256']);
                if ($index <= 3) {
                    $this->assertSame([$dedicated[$index - 1]], $selected);

                    continue;
                }
                // The original least-loaded assignment has four expanded cases per ordinary shard.
                $this->assertCount(4, $selected);
                $owners = array_unique(array_map(fn ($id) => explode('::', $id, 2)[0], $selected));
                $this->assertCount(1, $owners);
                foreach (['a', 'b'] as $method) {
                    foreach (range(0, 1) as $dataset) {
                        $this->assertContains($owners[0].'::test_'.$method.'#'.$dataset, $selected);
                        $this->assertSame(1, preg_match($filter, $owners[0].'::test_'.$method.' with data set #'.$dataset));
                    }
                }
            }
            $combined = array_merge(...$selections);
            $expected = $ids;
            sort($combined);
            sort($expected);
            $this->assertSame($expected, $combined);
            $this->assertCount(count($ids), array_unique($combined));
            $partitions[] = $selections;
        }
        $this->assertSame($partitions[0], $partitions[1]);
    }
}
