<?php

namespace App\Console\Commands;

use App\Application\Accounts;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class RecoverAccount extends Command
{
    protected $signature = 'app:recover-account {email}';

    protected $description = 'Reset a local account through authorized container console access';

    public function handle(): int
    {
        $user = User::query()->where('email', (string) $this->argument('email'))->firstOrFail();
        $password = (string) $this->secret('New password, at least 16 characters');
        Validator::make(['password' => $password], ['password' => 'required|string|min:16|max:255'])->validate();
        if ($password !== (string) $this->secret('Confirm password')) {
            return self::FAILURE;
        }
        DB::transaction(function () use ($user, $password) {
            $user->update(['password' => $password, 'remember_token' => null]);
            DB::table('sessions')->where('user_id', $user->getKey())->delete();
            Accounts::record($user, 'console-account-recovery');
        });
        $this->info('Password changed and database sessions revoked.');

        return self::SUCCESS;
    }
}
