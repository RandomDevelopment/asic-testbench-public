<?php

namespace App\Application;

use App\Domain\FirmwareTarget;
use App\Models\User;
use Illuminate\Cache\DatabaseLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class Accounts
{
    public function bootstrap(string $email, string $name, string $password, ?FirmwareTarget $firmware = null): User
    {
        Validator::make(compact('email', 'name', 'password'), ['email' => 'required|email|max:255', 'name' => 'required|string|max:255', 'password' => 'required|string|min:16|max:255'])->validate();
        self::validatePasswordLength($password);

        return $this->createFirst($email, $name, $password, false, $firmware) ?? throw new RuntimeException('Administrator bootstrap is disabled after the first account.');
    }

    public function applianceOperator(): ?User
    {
        if (! config('development.appliance_mode')) {
            return null;
        }
        $user = User::query()->where('appliance_local', true)->first();
        if ($user !== null || User::query()->exists()) {
            return $user;
        }

        return $this->createFirst('appliance@localhost.invalid', 'Appliance operator', Str::random(64), true);
    }

    private function createFirst(string $email, string $name, string $password, bool $local, ?FirmwareTarget $firmware = null): ?User
    {
        $lock = new DatabaseLock(DB::connection(), 'cache_locks', 'administrator-bootstrap', 30);

        return $lock->block(5, function () use ($email, $name, $password, $lock, $local, $firmware) {
            return DB::transaction(function () use ($email, $name, $password, $lock, $local, $firmware) {
                $claim = DB::table('cache_locks')->where('key', 'administrator-bootstrap')->lockForUpdate()->first();
                if ($claim === null || $claim->owner !== $lock->owner()) {
                    throw new RuntimeException('Administrator bootstrap lost its lock before the transaction.');
                }
                if (User::query()->exists()) {
                    return $local ? User::query()->where('appliance_local', true)->first() : null;
                }
                $user = new User(['email' => strtolower($email), 'name' => $name, 'password' => Hash::make($password), 'administrator' => true]);
                $user->forceFill(['appliance_local' => $local])->save();
                self::record($user, $local ? 'appliance-local-bootstrap' : 'administrator-bootstrap');
                if ($firmware !== null) {
                    DB::table('appliance_control')->where('id', 1)->update(['target_firmware' => $firmware->value]);
                }

                return $user;
            });
        });
    }

    public function protectAppliance(User $actor, string $email, string $password): void
    {
        Gate::forUser($actor)->authorize('administrative-configuration');
        Validator::make(compact('email', 'password'), ['email' => 'required|email|max:255', 'password' => 'required|string|min:16|max:72'])->validate();
        self::validatePasswordLength($password);
        DB::transaction(function () use ($actor, $email, $password): void {
            /** @var User $user */
            $user = User::query()->where('id', $actor->getKey())->lockForUpdate()->firstOrFail();
            abort_unless(config('development.appliance_mode') && $user->getAttribute('appliance_local') && $user->getAttribute('administrator'), 403);
            $user->forceFill(['email' => strtolower($email), 'password' => Hash::make($password), 'remember_token' => null, 'appliance_local' => false])->save();
            DB::table('sessions')->where('user_id', $user->getKey())->delete();
            self::record($user, 'appliance-protection-enabled', $actor);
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
