<?php

$root = dirname(__DIR__, 2);
$paths = [];
foreach (['app', 'bootstrap', 'config', 'routes', 'database', 'miner-agent', 'tests'] as $directory) {
    if (! is_dir($root.'/'.$directory)) {
        continue;
    }
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$directory));
    foreach ($files as $file) {
        if ($file->isFile() && $file->getExtension() === 'php') {
            $paths[] = escapeshellarg($file->getPathname());
        }
    }
}

if ($paths !== []) {
    // The locked PHP supports linting multiple files without executing their source.
    passthru(escapeshellarg(PHP_BINARY).' -l '.implode(' ', $paths), $status);
    exit($status);
}
