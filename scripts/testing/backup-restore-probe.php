<?php

use App\Application\ApplianceEvidence;
use App\Application\Backups;
use App\Infrastructure\TestDatabaseGuard;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

try {
    require '/workspace/vendor/autoload.php';
    $app = require '/workspace/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();

    $targetToken = $argv[1] ?? '';
    if (! preg_match('/^[a-f0-9]{12}$/D', $targetToken) || getenv('APP_ENV') !== 'testing') {
        throw new RuntimeException('Invalid disposable restore identity.');
    }
    $actor = User::query()->create(['name' => 'Synthetic restore operator', 'email' => 'restore@example.invalid', 'password' => bin2hex(random_bytes(24)), 'administrator' => true]);
    config(['appliance.backup_key' => base64_encode(random_bytes(32))]);
    DB::statement('ALTER TABLE container_probe ADD amount DOUBLE NULL');
    DB::statement('UPDATE container_probe SET amount = 0.12345678901234567 WHERE id = 1');
    $auditId = (string) Str::ulid();
    app(ApplianceEvidence::class)->record($auditId, 'synthetic_audit_seed', ['actor_id' => $actor->getKey()]);
    $backup = app(Backups::class)->create($actor, 'isolated_restore_probe');
    $source = app(Backups::class)->verify($backup);
    $connection = config('database.connections.mariadb');
    $connection['database'] = $connection['username'] = 'tbtest'.$targetToken;
    config(['database.connections.restore' => $connection]);
    TestDatabaseGuard::assertSafe($connection, $targetToken);
    if (Artisan::call('migrate', ['--database' => 'restore', '--force' => true]) !== 0) {
        throw new RuntimeException('Disposable restore schema failed.');
    }
    DB::connection('restore')->statement('CREATE TABLE container_probe (id INT PRIMARY KEY, amount DOUBLE NULL)');
    $directory = sys_get_temp_dir().'/testbench-restore-'.Str::ulid();
    try {
        app(Backups::class)->restoreIsolated($actor, $backup, DB::connection('restore'), $targetToken, $directory);
        foreach (['sites', 'bench_slots', 'miners', 'users', 'report_versions', 'report_artifacts', 'print_jobs'] as $table) {
            if (DB::table($table)->count() !== DB::connection('restore')->table($table)->count()) {
                throw new RuntimeException('Restored data count mismatch.');
            }
        }
        if (DB::selectOne('SELECT CAST(amount AS CHAR) AS value FROM container_probe WHERE id = 1')->value !== DB::connection('restore')->selectOne('SELECT CAST(amount AS CHAR) AS value FROM container_probe WHERE id = 1')->value) {
            throw new RuntimeException('Restored floating point data changed.');
        }
        if (DB::connection('restore')->table('appliance_control')->value('state') !== 'recovery_required') {
            throw new RuntimeException('Restore silently reactivated the application.');
        }
        if (! DB::connection('restore')->table('appliance_events')->where('operation_id', $auditId)->exists() || DB::connection('restore')->table('appliance_backups')->where('id', $backup)->value('state') !== 'interrupted') {
            throw new RuntimeException('Restore lost appliance audit history or resumed a backup.');
        }
        echo "Encrypted backup restored into a fresh disposable schema. Reactivation remains blocked.\n";
    } finally {
        foreach (glob($directory.'/*') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($directory)) {
            rmdir($directory);
        }
    }

} catch (Throwable $failure) {
    $reason = preg_match('/^[a-z_]{1,80}$/D', $failure->getMessage()) ? $failure->getMessage() : 'database_or_runtime_error';
    fwrite(STDERR, 'Isolated backup/restore verification failed: '.$reason.' at '.basename($failure->getFile()).':'.$failure->getLine().".\n");
    exit(1);
}
