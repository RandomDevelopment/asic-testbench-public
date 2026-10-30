<?php

namespace App\Domain;

use RuntimeException;

final class BackupArchive
{
    private const string HEADER = "ASICBACKUP2\n";

    /** @param array<string, mixed> $document */
    public static function seal(array $document): string
    {
        $raw = CanonicalJson::encode($document);
        if (strlen($raw) > 67108864) {
            throw new RuntimeException('backup_size_limit');
        }
        $payload = gzencode($raw);

        return self::HEADER.hash('sha256', $payload, true).$payload;
    }

    /** @return array<string, mixed> */
    public static function open(string $archive): array
    {
        try {
            if (strlen($archive) > 67108864 || ! str_starts_with($archive, self::HEADER)) {
                throw new RuntimeException;
            }
            $offset = strlen(self::HEADER);
            $payload = substr($archive, $offset + 32);
            if (! hash_equals(substr($archive, $offset, 32), hash('sha256', $payload, true))) {
                throw new RuntimeException;
            }
            $document = @gzdecode($payload, 67108864);
            $value = $document === false ? null : CanonicalJson::decode($document);
            if (! is_array($value) || ($value['schema_version'] ?? null) !== 'database-snapshot-1.0') {
                throw new RuntimeException;
            }

            return $value;
        } catch (\Throwable) {
            throw new RuntimeException('backup_integrity_failed');
        }
    }
}
