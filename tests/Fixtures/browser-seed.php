<?php

use App\Application\Accounts;
use Illuminate\Contracts\Console\Kernel;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! $app->environment('testing')) {
    throw new RuntimeException('Synthetic browser users require the disposable test environment.');
}
$app->make(Accounts::class)->bootstrap('browser@example.invalid', 'Synthetic browser administrator', 'synthetic-browser-password-42');
