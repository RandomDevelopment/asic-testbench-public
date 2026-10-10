<?php

$root = dirname(__DIR__, 2);
foreach (['app', 'bootstrap', 'config', 'routes', 'database', 'tests'] as $directory) {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$directory));
    foreach ($files as $file) {
        if ($file->isFile() && $file->getExtension() === 'php') {
            passthru(escapeshellarg(PHP_BINARY).' -l '.escapeshellarg($file->getPathname()), $status);
            if ($status !== 0) {
                exit($status);
            }
        }
    }
}
