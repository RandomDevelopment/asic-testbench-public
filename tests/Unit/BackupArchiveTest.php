<?php

namespace Tests\Unit;

use App\Domain\BackupArchive;
use App\Domain\CanonicalJson;
use PHPUnit\Framework\TestCase;

class BackupArchiveTest extends TestCase
{
    public function test_archive_round_trip_needs_no_key_and_contains_a_compressed_snapshot(): void
    {
        $snapshot = ['schema_version' => 'database-snapshot-1.0', 'tables' => [], 'configuration' => ['private' => 'synthetic-private-value']];
        $archive = BackupArchive::seal($snapshot);
        $this->assertSame(CanonicalJson::encode($snapshot), gzdecode(substr($archive, strlen("ASICBACKUP2\n") + 32)));
        $this->assertSame(CanonicalJson::encode($snapshot), CanonicalJson::encode(BackupArchive::open($archive)));
    }

    public function test_archive_rejects_truncation_changed_bytes_and_the_old_encrypted_format(): void
    {
        $archive = BackupArchive::seal(['schema_version' => 'database-snapshot-1.0', 'tables' => []]);
        foreach ([substr($archive, 0, 30), substr($archive, 0, -1).chr(ord(substr($archive, -1)) ^ 1), "ASICBACKUP1\n".substr($archive, strlen("ASICBACKUP2\n"))] as $bytes) {
            try {
                BackupArchive::open($bytes);
                $this->fail('Corrupt backup accepted');
            } catch (\RuntimeException $failure) {
                $this->assertSame('backup_integrity_failed', $failure->getMessage());
            }
        }
    }

    public function test_archive_rejects_invalid_compression_and_schema_even_with_a_matching_checksum(): void
    {
        foreach (['not gzip', gzencode('{"schema_version":"unsupported"}')] as $payload) {
            try {
                BackupArchive::open("ASICBACKUP2\n".hash('sha256', $payload, true).$payload);
                $this->fail('Invalid backup payload accepted');
            } catch (\RuntimeException $failure) {
                $this->assertSame('backup_integrity_failed', $failure->getMessage());
            }
        }
    }
}
