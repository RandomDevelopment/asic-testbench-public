<?php

namespace App\Infrastructure\Printing;

final class Ipp
{
    public const array LANGUAGE_ATTRIBUTES = ['attributes-charset' => [0x47, ['utf-8']], 'attributes-natural-language' => [0x48, ['en']]];

    /** @param array<string, array{int, list<string|int|bool>}> $attributes */
    public static function group(int $tag, array $attributes): string
    {
        $bytes = chr($tag);
        foreach ($attributes as $name => [$type, $values]) {
            foreach ($values as $index => $value) {
                $key = $index === 0 ? $name : '';
                $encoded = match ($type) {
                    0x21, 0x23 => pack('N', $value),
                    0x22 => chr((int) $value),
                    default => (string) $value,
                };
                $bytes .= chr($type).pack('n', strlen($key)).$key.pack('n', strlen($encoded)).$encoded;
            }
        }

        return $bytes;
    }

    public static function request(int $operation, int $requestId, string $uri, string $name, string $document = '', ?int $jobId = null, int $copies = 1): string
    {
        $attributes = self::LANGUAGE_ATTRIBUTES + ['printer-uri' => [0x45, [$uri]]];
        if ($operation === 2) {
            $attributes += ['requesting-user-name' => [0x42, ['asic-testbench']], 'job-name' => [0x42, [$name]], 'ipp-attribute-fidelity' => [0x22, [true]], 'document-format' => [0x49, ['application/pdf']]];
        } elseif ($jobId !== null) {
            $attributes += ['job-id' => [0x21, [$jobId]], 'requesting-user-name' => [0x42, ['asic-testbench']]];
            if ($operation === 9) {
                $attributes['requested-attributes'] = [0x44, ['job-id', 'job-state', 'job-name', 'job-printer-uri', 'job-state-reasons']];
            }
        } else {
            $attributes['requested-attributes'] = [0x44, ['printer-state', 'printer-is-accepting-jobs', 'document-format-supported', 'operations-supported', 'printer-uuid']];
        }
        $body = pack('CCnN', 1, 1, $operation, $requestId).self::group(1, $attributes);
        if ($operation === 2) {
            $body .= self::group(2, ['copies' => [0x21, [$copies]]]);
        }

        return $body.chr(3).$document;
    }

    /** @return array{status: int, attributes: array<string, list<array{tag: int, value: string|int|bool, group: int}>>} */
    public static function response(string $bytes, int $requestId): array
    {
        if (strlen($bytes) < 9 || strlen($bytes) > 65536 || ord($bytes[8]) !== 1) {
            throw new PrintFailure('malformed_response');
        }
        $header = unpack('Cmajor/Cminor/nstatus/Nid', substr($bytes, 0, 8));
        if (! in_array([$header['major'], $header['minor']], [[1, 0], [1, 1], [2, 0]], true) || $header['id'] !== $requestId) {
            throw new PrintFailure('malformed_response');
        }
        $offset = 8;
        $group = 0;
        $name = '';
        $attributes = [];
        while ($offset < strlen($bytes)) {
            $tag = ord($bytes[$offset++]);
            if ($tag === 3) {
                if ($offset !== strlen($bytes)) {
                    throw new PrintFailure('malformed_response');
                }

                if (self::one($attributes, 'attributes-charset', 0x47, 1) !== 'utf-8' || ! preg_match('/\A[a-z]{1,8}(?:-[a-z0-9]{1,8})*\z/iD', (string) self::one($attributes, 'attributes-natural-language', 0x48, 1))) {
                    throw new PrintFailure('malformed_response');
                }

                return ['status' => $header['status'], 'attributes' => $attributes];
            }
            if ($tag < 0x10) {
                if (! in_array($tag, [1, 2, 4, 5], true) || ($tag === 1 && $group !== 0)) {
                    throw new PrintFailure('malformed_response');
                }
                $group = $tag;
                $name = '';

                continue;
            }
            if ($group === 0 || $offset + 2 > strlen($bytes)) {
                throw new PrintFailure('malformed_response');
            }
            $length = unpack('n', substr($bytes, $offset, 2))[1];
            $offset += 2;
            if ($offset + $length + 2 > strlen($bytes)) {
                throw new PrintFailure('malformed_response');
            }
            if ($length !== 0) {
                $name = substr($bytes, $offset, $length);
                if (! preg_match('/\A[a-z][a-z0-9-]{0,254}\z/D', $name)) {
                    throw new PrintFailure('malformed_response');
                }
            } elseif ($name === '') {
                throw new PrintFailure('malformed_response');
            }
            $offset += $length;
            $length = unpack('n', substr($bytes, $offset, 2))[1];
            $offset += 2;
            if ($offset + $length > strlen($bytes)) {
                throw new PrintFailure('malformed_response');
            }
            $value = substr($bytes, $offset, $length);
            $offset += $length;
            if (in_array($tag, [0x21, 0x23], true)) {
                if ($length !== 4) {
                    throw new PrintFailure('malformed_response');
                }
                $value = unpack('N', $value)[1];
            } elseif ($tag === 0x22) {
                if ($length !== 1 || ! in_array($value, ["\0", "\1"], true)) {
                    throw new PrintFailure('malformed_response');
                }
                $value = $value === "\1";
            }
            $attributes[$name][] = ['tag' => $tag, 'value' => $value, 'group' => $group];
        }
        throw new PrintFailure('malformed_response');
    }

    /** @param array<string, list<array{tag: int, value: string|int|bool, group: int}>> $attributes */
    public static function one(array $attributes, string $name, int $tag, int $group): string|int|bool
    {
        $values = $attributes[$name] ?? [];
        if (count($values) !== 1 || $values[0]['tag'] !== $tag || $values[0]['group'] !== $group) {
            throw new PrintFailure('malformed_response');
        }

        return $values[0]['value'];
    }
}
