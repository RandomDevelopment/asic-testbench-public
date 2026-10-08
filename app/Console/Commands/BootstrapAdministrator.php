<?php

namespace App\Console\Commands;

use App\Application\Accounts;
use Illuminate\Console\Command;

class BootstrapAdministrator extends Command
{
    protected $signature = 'app:bootstrap-admin {email} {--name=}';

    protected $description = 'Create the first local administrator without default credentials';

    public function handle(Accounts $accounts): int
    {
        $password = (string) $this->secret('New password, at least 16 characters');
        if ($password !== (string) $this->secret('Confirm password')) {
            $this->error('Passwords do not match.');

            return self::FAILURE;
        }
        $accounts->bootstrap((string) $this->argument('email'), (string) $this->option('name'), $password);
        $this->info('Administrator created.');

        return self::SUCCESS;
    }
}
