<?php

namespace App\Domain;

use RuntimeException;

final class BackupArchive
{
    private const string HEADER = "ASICBACKUP1\n";

    /** @param array<string, mixed> $document */
    public static function seal(array $document, string $key): string
    {
        if (strlen($key) !== 32) {
            throw new RuntimeException('backup_key_unavailable');
        }
        $raw = CanonicalJson::encode($document);
        if (strlen($raw) > 67108864) {
            throw new RuntimeException('backup_size_limit');
        }
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);

        return self::HEADER.$nonce.sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(gzencode($raw), self::HEADER, $nonce, $key);
    }

    /** @return array<string, mixed> */
    public static function open(string $archive, string $key): array
    {
        try {
            if (strlen($key) !== 32 || strlen($archive) > 67108864 || ! str_starts_with($archive, self::HEADER)) {
                throw new RuntimeException;
            }
            $offset = strlen(self::HEADER);
            $nonce = substr($archive, $offset, SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
            $raw = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($archive, $offset + strlen($nonce)), self::HEADER, $nonce, $key);
            $document = $raw === false ? false : gzdecode($raw, 67108864);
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
