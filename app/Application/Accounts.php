<?php

namespace App\Application;

use App\Models\User;
use Illuminate\Cache\DatabaseLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class Accounts
{
    public function bootstrap(string $email, string $name, string $password): User
    {
        Validator::make(compact('email', 'name', 'password'), ['email' => 'required|email|max:255', 'name' => 'required|string|max:255', 'password' => 'required|string|min:16|max:255'])->validate();
        self::validatePasswordLength($password);

        $lock = new DatabaseLock(DB::connection(), 'cache_locks', 'administrator-bootstrap', 30);

        return $lock->block(5, function () use ($email, $name, $password, $lock) {
            return DB::transaction(function () use ($email, $name, $password, $lock) {
                $claim = DB::table('cache_locks')->where('key', 'administrator-bootstrap')->lockForUpdate()->first();
                if ($claim === null || $claim->owner !== $lock->owner()) {
                    throw new RuntimeException('Administrator bootstrap lost its lock before the transaction.');
                }
                if (User::query()->exists()) {
                    throw new RuntimeException('Administrator bootstrap is disabled after the first account.');
                }
                $user = User::query()->create(['email' => strtolower($email), 'name' => $name, 'password' => Hash::make($password), 'administrator' => true]);
                self::record($user, 'administrator-bootstrap');

                return $user;
            });
        });
    }

    public static function record(User $target, string $action, ?User $actor = null): void
    {
        DB::table('account_events')->insert([
            'user_id' => $target->getKey(),
            'actor_user_id' => $actor?->getKey(),
            'action' => $action,
        ]);
    }

    public static function validatePasswordLength(string $password): void
    {
        if (str_contains($password, "\0")) {
            throw ValidationException::withMessages(['password' => 'Passwords cannot contain null bytes.']);
        }
        if (strlen($password) > 72) {
            throw ValidationException::withMessages(['password' => 'Passwords must be no more than 72 bytes.']);
        }
    }
}
