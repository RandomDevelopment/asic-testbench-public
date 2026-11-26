<?php

namespace App\Console\Commands;

use App\Application\Backups;
use App\Application\Maintenance;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class DevelopmentUpdate extends Command
{
    protected $signature = 'app:development-update {action} {owner} {fence=0}';

    protected $description = 'Local appliance updater maintenance and backup boundary';

    public function handle(): int
    {
        $owner = (string) $this->argument('owner');
        if (! preg_match('/^[0-7][0-9A-HJKMNP-TV-Z]{25}$/D', $owner)) {
            return self::FAILURE;
        }
        $action = (string) $this->argument('action');
        $fence = (int) $this->argument('fence');
        if ($action === 'acquire') {
            $this->line(json_encode(['fence' => app(Maintenance::class)->acquire($owner, (int) config('appliance.idle_seconds'))], JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }
        if ($action === 'health') {
            DB::select('SELECT 1');
            $this->line(json_encode(['version' => config('development.version'), 'revision' => config('app.revision'), 'database' => 'ok'], JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }
        $control = DB::table('appliance_control')->where('id', 1)->first();
        if ($action === 'lease') {
            $fence = $control?->state === 'maintenance' && $control->owner_id === $owner ? $control->fence : 0;
            $this->line(json_encode(['fence' => $fence], JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }
        $holdsLease = $control?->state === 'maintenance' && $control->owner_id === $owner && $control->fence === $fence;
        $alreadyReleased = $fence > 0 && $control?->state === 'idle' && $control->owner_id === null && $control->fence === $fence;
        if ($action === 'release' && ($holdsLease || $alreadyReleased)) {
            app(Maintenance::class)->release($owner, $fence);
            $this->line('{"released":true}');

            return self::SUCCESS;
        }
        if ($action === 'backup' && $holdsLease) {
            /** @var User|null $actor */
            $actor = User::query()->where('administrator', true)->orderBy('id')->first();
            if (! $actor instanceof User) {
                return self::FAILURE;
            }
            $id = app(Backups::class)->create($actor, 'Automatic development application update', $owner, $fence);
            $this->line(json_encode(['backup' => $id], JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }

        return self::FAILURE;
    }
}
