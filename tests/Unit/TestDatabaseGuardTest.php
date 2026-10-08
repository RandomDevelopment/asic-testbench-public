<?php

namespace Tests\Unit;

use App\Infrastructure\TestDatabaseGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class TestDatabaseGuardTest extends TestCase
{
    public static function unsafeConfigurations(): array
    {
        return [
            ['host', '127.0.0.1'], ['host', 'shared-db'], ['host', 'database.example.com'],
            ['database', 'developer'], ['database', 'tbtestabcdef123456other'],
            ['database', 'tb_test_abcdef123456'], ['username', 'root'],
            ['url', 'mysql://root@shared/production'], ['password', ''], ['port', '3307'],
            ['unix_socket', '/var/run/mysql.sock'], ['driver', 'mysql'],
        ];
    }

    #[DataProvider('unsafeConfigurations')]
    public function test_rejects_unsafe_database_before_any_connection(string $key, string $value): void
    {
        $connection = $this->connection();
        $connection[$key] = $value;
        $this->expectException(RuntimeException::class);
        TestDatabaseGuard::assertSafe($connection, 'abcdef123456');
    }

    public function test_accepts_only_run_owned_database_and_user(): void
    {
        TestDatabaseGuard::assertSafe($this->connection(), 'abcdef123456');
        $this->addToAssertionCount(1);
    }

    public function test_requires_a_valid_run_token(): void
    {
        $this->expectException(RuntimeException::class);
        TestDatabaseGuard::assertSafe($this->connection(), '');
    }

    private function connection(): array
    {
        return ['driver' => 'mariadb', 'unix_socket' => '', 'host' => 'database', 'port' => '3306', 'database' => 'tbtestabcdef123456',
            'username' => 'tbtestabcdef123456', 'password' => 'disposable', 'url' => null];
    }
}
