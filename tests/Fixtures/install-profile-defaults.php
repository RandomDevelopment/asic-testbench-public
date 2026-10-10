<?php

use App\Application\Profiles;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! $app->environment('testing')) {
    throw new RuntimeException('Concurrent profile checks require the disposable test environment.');
}
$app->make(Profiles::class)->installDefaults(User::query()->findOrFail($argv[1]));
echo "Default installation passed.\n";
