<?php

use App\Application\Discovery;
use App\Infrastructure\MinerAgent\ReplayDiscovery;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! $app->environment('testing')) {
    throw new RuntimeException('The synthetic probe requires the test environment.');
}

if ($argv[2] === 'cancel') {
    Carbon::setTestNow($argv[4]);
    Event::listen(TransactionCommitted::class, fn () => fwrite(STDOUT, "cancel requested\n"));
    $app->make(Discovery::class)->cancel(User::findOrFail($argv[3]), $argv[1]);

    exit(0);
}

Carbon::setTestNow($argv[3]);
$backend = new class extends ReplayDiscovery
{
    public function read(string $address, string $correlation, int $timeoutMs, Closure $cancelled): ?array
    {
        fwrite(STDOUT, $address."\n");
        if (fgets(STDIN) !== "continue\n") {
            throw new RuntimeException('The synthetic probe did not receive its release signal.');
        }

        return parent::read($address, $correlation, $timeoutMs, $cancelled);
    }
};
(new Discovery($backend))->advance($argv[1], (int) $argv[2], (int) ($argv[4] ?? 1));
