<?php

try {
    $index = filter_var($argv[2] ?? null, FILTER_VALIDATE_INT);
    $total = filter_var($argv[3] ?? null, FILTER_VALIDATE_INT);
    if ($total !== 6 || $index === false || $index < 1 || $index > $total || count($argv) !== 5) {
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
    $methods = array_values(array_unique($ids));
    sort($methods, SORT_STRING);
    $selectedMethods = array_values(array_filter($methods, fn ($method, $position) => $position % $total === $index - 1, ARRAY_FILTER_USE_BOTH));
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
