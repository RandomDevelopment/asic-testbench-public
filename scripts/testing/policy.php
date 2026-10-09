<?php

require dirname(__DIR__, 2).'/vendor/autoload.php';

use App\Infrastructure\SourcePolicy;

$root = dirname(__DIR__, 2);
$errors = [];
foreach (['app', 'database/migrations', 'routes', 'bootstrap', 'config', 'public'] as $directory) {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$directory));
    foreach ($files as $file) {
        if ($file->isFile() && $file->getExtension() === 'php') {
            $path = substr($file->getPathname(), strlen($root) + 1);
            foreach (SourcePolicy::violations($path, file_get_contents($file->getPathname())) as $rule) {
                $errors[] = ['path' => $path, 'rule' => $rule];
            }
        }
    }
}
foreach (SourcePolicy::violations('artisan', file_get_contents($root.'/artisan')) as $rule) {
    $errors[] = ['path' => 'artisan', 'rule' => $rule];
}
$lock = json_decode(file_get_contents($root.'/composer.lock'), true, flags: JSON_THROW_ON_ERROR);
foreach (array_merge($lock['packages'], $lock['packages-dev']) as $package) {
    if (str_starts_with($package['version'], 'dev-') || str_ends_with($package['version'], '-dev') || empty($package['dist']['reference'])) {
        $errors[] = ['path' => 'composer.lock', 'rule' => 'immutable-dependency', 'package' => $package['name']];
    }
}
echo json_encode(['passed' => $errors === [], 'violations' => $errors], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL;
exit($errors === [] ? 0 : 1);
