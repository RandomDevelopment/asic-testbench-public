<?php

namespace Tests\Unit;

use JsonException;
use PHPUnit\Framework\TestCase;

class AutomaticUpdateMigrationPolicyTest extends TestCase
{
    public function test_policy_covers_every_checked_in_migration_with_exact_sha256(): void
    {
        $root = dirname(__DIR__, 2);
        $policyPath = $root.'/config/automatic-update-migrations.json';
        self::assertFileExists($policyPath);
        self::assertFalse(is_link($policyPath));

        try {
            $policy = json_decode((string) file_get_contents($policyPath), true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $failure) {
            self::fail('Invalid automatic-update-migrations.json: '.$failure->getMessage());
        }

        self::assertIsArray($policy);
        self::assertSame(['schema_version', 'migrations'], array_keys($policy));
        self::assertSame(1, $policy['schema_version']);
        self::assertIsArray($policy['migrations']);

        $files = glob($root.'/database/migrations/*.php') ?: [];
        sort($files, SORT_STRING);
        $expectedNames = array_map(basename(...), $files);
        $actualNames = array_keys($policy['migrations']);
        sort($actualNames, SORT_STRING);
        self::assertSame($expectedNames, $actualNames);

        foreach ($files as $file) {
            $entry = $policy['migrations'][basename($file)];
            self::assertIsArray($entry);
            self::assertSame(['sha256', 'classification'], array_keys($entry));
            self::assertSame(hash_file('sha256', $file), $entry['sha256']);
            self::assertContains($entry['classification'], ['additive', 'manual_only']);
        }
    }
}
