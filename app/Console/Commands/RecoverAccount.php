<?php

namespace App\Console\Commands;

use App\Application\Accounts;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

class RecoverAccount extends Command
{
    protected $signature = 'app:recover-account {email} {--actor= : Administrator email performing the recovery}';

    protected $description = 'Reset a local account through authorized container console access';

    public function handle(): int
    {
        $user = User::query()->where('email', (string) $this->argument('email'))->firstOrFail();
        $actorEmail = (string) $this->option('actor');
        $actor = User::query()->where('email', $actorEmail)->where('administrator', true)->first();
        if (! $actor) {
            $this->error('An administrator actor is required.');

            return self::FAILURE;
        }
        $password = (string) $this->secret('New password, at least 16 characters');
        Validator::make(['password' => $password], ['password' => 'required|string|min:16|max:255'])->validate();
        Accounts::validatePasswordLength($password);
        if ($password !== (string) $this->secret('Confirm password')) {
            $this->error('Passwords do not match.');

            return self::FAILURE;
        }
        DB::transaction(function () use ($user, $actor, $password) {
            $user->forceFill(['password' => Hash::make($password), 'remember_token' => null, 'appliance_local' => false]);
            $user->save();
            DB::table('sessions')->where('user_id', $user->getKey())->delete();
            Accounts::record($user, 'console-account-recovery', $actor);
        });
        $this->info('Password changed and database sessions revoked.');

        return self::SUCCESS;
    }
}
