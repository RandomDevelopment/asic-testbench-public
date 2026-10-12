<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

if (getenv('APP_ENV') !== 'testing') {
    throw new RuntimeException('Queue timeout probes require a disposable testing environment.');
}
require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

class QueueTimeoutProbe implements ShouldQueue
{
    use Queueable;

    public bool $failOnTimeout = true;

    public function handle(): void
    {
        sleep(10);
        DB::table('container_probe')->insert(['id' => 2]);
    }
}

switch ($argv[1] ?? '') {
    case 'dispatch':
        QueueTimeoutProbe::dispatch()->onQueue('timeout-probe');
        break;
    case 'work':
        exit($kernel->call('queue:work', ['--queue' => 'timeout-probe', '--stop-when-empty' => true, '--timeout' => 1, '--sleep' => 0, '--tries' => 1]));
    case 'check':
        if (DB::table('container_probe')->where('id', 2)->exists() || DB::table('failed_jobs')->where('queue', 'timeout-probe')->where('exception', 'like', '%TimeoutExceededException%')->count() !== 1) {
            throw new RuntimeException('The bounded worker must fail the timed-out job before its effect.');
        }
        echo "Continuous queue worker timeout passed.\n";
        break;
    default:
        throw new RuntimeException('Choose dispatch, work, or check.');
}
