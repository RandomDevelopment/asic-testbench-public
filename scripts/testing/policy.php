<?php

require dirname(__DIR__, 2).'/vendor/autoload.php';

use App\Infrastructure\SourcePolicy;
use Illuminate\Filesystem\Filesystem;
use Illuminate\View\AnonymousComponent;
use Illuminate\View\Compilers\BladeCompiler;
use Illuminate\View\Compilers\ComponentTagCompiler;

$root = dirname(__DIR__, 2);
$errors = [];
$blade = new BladeCompiler(new Filesystem, sys_get_temp_dir());
$blade->withoutComponentTags();
// Resolve tag attributes for static scanning without booting application code.
$tags = new class([], [], $blade) extends ComponentTagCompiler
{
    public function componentClass(string $component): string
    {
        return AnonymousComponent::class;
    }
};
$blade->precompiler(fn (string $value) => $tags->compile($value));
foreach (['app', 'database', 'routes', 'bootstrap', 'config', 'public', 'resources/views', 'miner-agent'] as $directory) {
    if (! is_dir($root.'/'.$directory)) {
        continue;
    }
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$directory));
    foreach ($files as $file) {
        if ($file->isFile() && $file->getExtension() === 'php') {
            $path = substr($file->getPathname(), strlen($root) + 1);
            $source = @file_get_contents($file->getPathname());
            if ($source === false) {
                $errors[] = ['path' => $path, 'rule' => 'unreadable-source'];

                continue;
            }
            if (str_ends_with($path, '.blade.php')) {
                $source = $blade->compileString($source);
            }
            try {
                token_get_all($source, TOKEN_PARSE);
            } catch (ParseError) {
                $errors[] = ['path' => $path, 'rule' => 'php-syntax'];
            }
            foreach (SourcePolicy::violations($path, $source) as $rule) {
                $errors[] = ['path' => $path, 'rule' => $rule];
            }
        }
    }
}
$artisan = @file_get_contents($root.'/artisan');
if ($artisan === false) {
    $errors[] = ['path' => 'artisan', 'rule' => 'unreadable-source'];
    $artisan = '';
}
try {
    token_get_all($artisan, TOKEN_PARSE);
} catch (ParseError) {
    $errors[] = ['path' => 'artisan', 'rule' => 'php-syntax'];
}
foreach (SourcePolicy::violations('artisan', $artisan) as $rule) {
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
