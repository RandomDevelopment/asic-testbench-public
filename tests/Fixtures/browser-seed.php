<?php

use App\Application\Accounts;
use App\Application\Benches;
use App\Application\Discovery;
use App\Application\MinerIdentity;
use App\Application\Profiles;
use App\Application\ReportArtifacts;
use App\Application\Reports;
use App\Infrastructure\TestDatabaseGuard;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\WorkflowFixtures;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! $app->environment('testing')) {
    throw new RuntimeException('Synthetic browser users require the disposable test environment.');
}
TestDatabaseGuard::assertSafe($app['config']->get('database.connections.'.DB::getDefaultConnection()), (string) getenv('TEST_RUN_TOKEN'));
// Avoid a server-side prepare round trip for each statement in the synthetic seed.
DB::connection()->getPdo()->setAttribute(PDO::ATTR_EMULATE_PREPARES, true);
$accounts = $app->make(Accounts::class);
if (in_array('--onboarding', $argv, true)) {
    config(['development.appliance_mode' => true]);
    $actor = $accounts->applianceOperator();
} else {
    $actor = $accounts->bootstrap('browser@example.invalid', 'Synthetic browser administrator', 'synthetic-browser-password-42');
}
$app->make(Discovery::class)->start($actor, '192.0.2.0/30', 30000);

// Retained synthetic history lets the browser exercise a retest without inventing a live stop.
Queue::fake();
$fixtures = new class
{
    use WorkflowFixtures;

    public function seed(User $actor, bool $renderExports): void
    {
        $candidate = $this->observation($actor, ['mac_address' => '020000000107', 'serial_number' => 'browser-retest-serial', 'controller_id' => 'browser-retest-controller', 'firmware_family' => 'vnish', 'firmware_version' => 'synthetic-1.0'], '192.0.2.3');
        $decision = app(MinerIdentity::class)->match($actor, $candidate);
        $benches = app(Benches::class);
        $site = $benches->createSite($actor, 'Replay history', 'UTC');
        $slot = $benches->createSlot($actor, $site, 'Historical position');
        $benches->assign($actor, $decision['id'], $slot, null, 'Synthetic historical placement.');
        $profile = app(Profiles::class)->create($actor, 'Synthetic browser history', config('profiles.defaults'));
        $profileVersion = DB::table('profile_versions')->where('profile_id', $profile)->value('id');
        for ($i = 0; $i < 51; $i++) {
            $run = $this->completedWorkflow(['actor' => $actor, 'miner' => $decision['miner_id'], 'slot' => $slot, 'profile' => $profileVersion]);
            app(Reports::class)->reconcile($run);
            if ($renderExports && ($i === 0 || $i === 50)) {
                app(ReportArtifacts::class)->render($run);
            }
        }
    }
};
$fixtures->seed($actor, ! in_array('--history-only', $argv, true));
