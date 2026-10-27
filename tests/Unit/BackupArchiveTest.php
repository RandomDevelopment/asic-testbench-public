<?php

namespace Tests\Unit;

use App\Domain\BackupArchive;
use App\Domain\CanonicalJson;
use PHPUnit\Framework\TestCase;

class BackupArchiveTest extends TestCase
{
    public function test_encrypted_archive_rejects_wrong_key_truncation_and_changed_bytes(): void
    {
        $key = random_bytes(32);
        $snapshot = ['schema_version' => 'database-snapshot-1.0', 'tables' => [], 'configuration' => ['private' => 'synthetic-private-value']];
        $archive = BackupArchive::seal($snapshot, $key);
        $this->assertStringNotContainsString('synthetic-private-value', $archive);
        $this->assertSame(CanonicalJson::encode($snapshot), CanonicalJson::encode(BackupArchive::open($archive, $key)));
        foreach ([[$archive, random_bytes(32)], [substr($archive, 0, 30), $key], [substr($archive, 0, -1).chr(ord(substr($archive, -1)) ^ 1), $key]] as [$bytes, $candidateKey]) {
            try {
                BackupArchive::open($bytes, $candidateKey);
                $this->fail('Corrupt backup accepted');
            } catch (\RuntimeException $failure) {
                $this->assertSame('backup_integrity_failed', $failure->getMessage());
            }
        }
    }
}
