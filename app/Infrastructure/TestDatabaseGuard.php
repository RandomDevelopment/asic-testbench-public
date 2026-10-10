<?php

namespace App\Infrastructure;

use RuntimeException;

final class TestDatabaseGuard
{
    /** @param array<string, mixed> $connection */
    public static function assertSafe(array $connection, string $token): void
    {
        $name = 'tbtest'.$token;
        if (! preg_match('/\A[a-f0-9]{12}\z/', $token)
            || ($connection['driver'] ?? null) !== 'mariadb'
            || ($connection['host'] ?? null) !== 'database'
            || (string) ($connection['port'] ?? '') !== '3306'
            || ($connection['database'] ?? null) !== $name
            || ($connection['username'] ?? null) !== $name
            || ! is_string($connection['password'] ?? null)
            || $connection['password'] === ''
            || ! empty($connection['url'])
            || ! empty($connection['unix_socket'])) {
            throw new RuntimeException('Refusing database access outside the disposable test lifecycle.');
        }
    }
}
