<?php

use App\Application\ExactTargets;
use App\Application\FirmwareTransitions;
use App\Infrastructure\Firmware\ReplaySession;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! $app->environment('testing')) {
    throw new RuntimeException('Catalog lock probes require disposable testing.');
}
DB::statement('SET SESSION innodb_lock_wait_timeout = 5');
$notified = false;
try {
    if ($argv[1] === 'execute') {
        DB::listen(function (QueryExecuted $query) use (&$notified): void {
            if ($notified || ! str_contains($query->sql, '`identity_registry`') || ! str_contains($query->sql, 'for update')) {
                return;
            }
            foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
                if (($frame['class'] ?? null) === ReplaySession::class && ($frame['function'] ?? null) === 'apply') {
                    $notified = true;
                    echo "executor_registry_locked\n";
                    fflush(STDOUT);
                    if (trim(fgets(STDIN) ?: '') !== 'continue') {
                        throw new RuntimeException('Missing catalog synchronization signal.');
                    }
                    break;
                }
            }
        });
        $result = app(ExactTargets::class)->execute($argv[2]);
        echo json_encode($result)."\n";
        exit($result['state'] === 'verified' ? 0 : 1);
    }
    DB::connection()->beforeExecuting(function (string $query) use (&$notified): void {
        if (! $notified && str_contains($query, '`identity_registry`') && str_contains($query, 'for update')) {
            $notified = true;
            echo "planner_registry_requested\n";
            fflush(STDOUT);
        }
    });
    $actor = User::query()->findOrFail($argv[2]);
    $request = json_decode(file_get_contents($argv[4]), true, flags: JSON_THROW_ON_ERROR);
    $id = app(FirmwareTransitions::class)->plan($actor, $argv[3], $request, (string) Str::uuid());
    echo json_encode(['planned' => $id])."\n";
} catch (Throwable $failure) {
    echo json_encode(['failure' => get_class($failure), 'sqlstate' => $failure instanceof QueryException ? $failure->errorInfo[0] : null, 'code' => $failure->getCode()])."\n";
    exit(1);
}
