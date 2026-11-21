<?php

try {
    $index = filter_var($argv[2] ?? null, FILTER_VALIDATE_INT);
    $total = filter_var($argv[3] ?? null, FILTER_VALIDATE_INT);
    if ($total !== 30 || $index === false || $index < 1 || $index > $total || count($argv) !== 5) {
        throw new RuntimeException('Invalid database shard.');
    }
    $source = file_get_contents($argv[1]);
    if ($source === false || strlen($source) > 1048576 || stripos($source, '<!DOCTYPE') !== false) {
        throw new RuntimeException('Invalid test inventory.');
    }
    libxml_use_internal_errors(true);
    $document = new DOMDocument;
    if (! $document->loadXML($source, LIBXML_NONET)) {
        throw new RuntimeException('Invalid test inventory.');
    }
    $ids = [];
    foreach ($document->getElementsByTagName('testMethod') as $method) {
        $id = $method->getAttribute('id');
        $base = explode('#', $id, 2)[0];
        if (! preg_match('/^Tests\\\\Database\\\\[a-zA-Z0-9_\\\\]+::[a-zA-Z0-9_]+$/D', $base) || isset($ids[$id])) {
            throw new RuntimeException('Invalid test inventory.');
        }
        $ids[$id] = $base;
    }
    $counts = array_count_values($ids);
    // These proofs perform many real workflow commits despite each counting as one case.
    $dedicated = array_values(array_filter([
        'Tests\\Database\\ReportTest::test_reports_page_keeps_runs_older_than_fifty_reachable_for_history_and_correction',
        'Tests\\Database\\EvaluationTest::test_controlled_complete_interval_freezes_pass_with_reproducible_inputs_and_safety_pending',
        'Tests\\Database\\EvaluationTest::test_final_grading_loads_nonterminal_stabilization_faults',
    ], fn ($method) => isset($counts[$method])));
    $reserved = count($dedicated);
    foreach ($dedicated as $method) {
        unset($counts[$method]);
    }
    $methods = array_keys($counts);
    usort($methods, fn ($left, $right) => ($counts[$right] <=> $counts[$left]) ?: strcmp($left, $right));
    $loads = array_fill(0, $total - $reserved, 0);
    $assignment = [];
    $classes = array_fill(0, count($loads), []);
    foreach ($methods as $method) {
        $shard = array_search(min($loads), $loads, true);
        $loads[$shard] += $counts[$method];
        $assignment[$method] = $shard;
        $class = explode('::', $method, 2)[0];
        $classes[$shard][$class] = ($classes[$shard][$class] ?? 0) + 1;
    }
    // One deterministic pass reduces class rebuilds without changing any shard's case count.
    foreach ($methods as $leftIndex => $left) {
        $leftClass = explode('::', $left, 2)[0];
        for ($rightIndex = $leftIndex + 1; $rightIndex < count($methods); $rightIndex++) {
            $right = $methods[$rightIndex];
            $rightClass = explode('::', $right, 2)[0];
            $a = $assignment[$left];
            $b = $assignment[$right];
            if ($a === $b || $leftClass === $rightClass || $counts[$left] !== $counts[$right]) {
                continue;
            }
            $change = (empty($classes[$a][$rightClass]) ? 1 : 0)
                + (empty($classes[$b][$leftClass]) ? 1 : 0)
                - ($classes[$a][$leftClass] === 1 ? 1 : 0)
                - ($classes[$b][$rightClass] === 1 ? 1 : 0);
            if ($change >= 0) {
                continue;
            }
            $classes[$a][$leftClass]--;
            $classes[$b][$rightClass]--;
            $classes[$a][$rightClass] = ($classes[$a][$rightClass] ?? 0) + 1;
            $classes[$b][$leftClass] = ($classes[$b][$leftClass] ?? 0) + 1;
            $assignment[$left] = $b;
            $assignment[$right] = $a;
        }
    }
    $selectedMethods = $index <= $reserved ? [$dedicated[$index - 1]] : [];
    foreach ($assignment as $method => $shard) {
        if ($shard === $index - 1 - $reserved) {
            $selectedMethods[] = $method;
        }
    }
    if ($selectedMethods === []) {
        throw new RuntimeException('Empty database shard.');
    }
    $selected = array_keys(array_filter($ids, fn ($base) => in_array($base, $selectedMethods, true)));
    sort($selected, SORT_STRING);
    $metadata = ['shard' => $index.'/'.$total, 'inventory_sha256' => hash('sha256', $source), 'discovered' => count($ids), 'selected' => $selected];
    if (file_put_contents($argv[4], json_encode($metadata, JSON_THROW_ON_ERROR)) === false) {
        throw new RuntimeException('Cannot retain shard selection.');
    }
    echo '~^(?:'.implode('|', array_map(fn ($method) => preg_quote($method, '~'), $selectedMethods)).')(?: with data set [\s\S]*)?$~';
} catch (Throwable) {
    fwrite(STDERR, 'Database shard selection failed.'.PHP_EOL);
    exit(64);
}
