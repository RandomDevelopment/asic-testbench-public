<?php

namespace App\Application;

use App\Models\User;
use Illuminate\Cache\DatabaseLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use RuntimeException;

class Accounts
{
    public function bootstrap(string $email, string $name, string $password): User
    {
        Validator::make(compact('email', 'name', 'password'), ['email' => 'required|email|max:255', 'name' => 'required|string|max:255', 'password' => 'required|string|min:16|max:255'])->validate();

        return (new DatabaseLock(DB::connection(), 'cache_locks', 'administrator-bootstrap', 30))->block(5, function () use ($email, $name, $password) {
            return DB::transaction(function () use ($email, $name, $password) {
                if (User::query()->exists()) {
                    throw new RuntimeException('Administrator bootstrap is disabled after the first account.');
                }
                $user = User::query()->create(['email' => strtolower($email), 'name' => $name, 'password' => $password, 'administrator' => true]);
                self::record($user, 'administrator-bootstrap');

                return $user;
            });
        });
    }

    public static function record(User $user, string $action): void
    {
        DB::table('account_events')->insert(['user_id' => $user->getKey(), 'action' => $action]);
    }
}
