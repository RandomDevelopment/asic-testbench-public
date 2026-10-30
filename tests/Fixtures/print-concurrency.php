<?php

use App\Application\Printing;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Queue;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
Queue::fake();
fwrite(STDOUT, "ready\n");
fflush(STDOUT);
fgets(STDIN);
try {
    if ($argv[1] === 'request') {
        $actor = User::query()->findOrFail((int) $argv[2]);
        $id = app(Printing::class)->request($actor, $argv[3], null);
    } else {
        $id = $argv[2];
        app(Printing::class)->submit($id);
    }
    fwrite(STDOUT, $id."\n");
} catch (Throwable) {
    fwrite(STDERR, "Concurrent print operation failed.\n");
    exit(1);
}
