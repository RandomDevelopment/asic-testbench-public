<?php

namespace App\Domain;

final class CanonicalJson
{
    public static function decode(string $json, bool $associative = true): mixed
    {
        $value = json_decode($json, $associative, 32, JSON_THROW_ON_ERROR);
        preg_match_all('/"(?:\\\\.|[^"\\\\])*"|[{}\[\]:,]/s', $json, $tokens);
        $frames = [];
        foreach ($tokens[0] as $token) {
            $index = array_key_last($frames);
            if ($token === '{' || $token === '[') {
                $frames[] = ['object' => $token === '{', 'key' => true, 'seen' => []];
            } elseif ($token === '}' || $token === ']') {
                array_pop($frames);
            } elseif ($index !== null && $frames[$index]['object']) {
                if ($token === ',' || $token === ':') {
                    $frames[$index]['key'] = $token === ',';
                } elseif ($frames[$index]['key'] && str_starts_with($token, '"')) {
                    $key = json_decode($token, true, 32, JSON_THROW_ON_ERROR);
                    if (! is_string($key) || isset($frames[$index]['seen'][$key])) {
                        throw new \JsonException('Duplicate JSON object member');
                    }
                    $frames[$index]['seen'][$key] = true;
                }
            }
        }

        return $value;
    }

    public static function encode(mixed $value): string
    {
        return json_encode(self::normalize($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private static function normalize(mixed $value): mixed
    {
        if (is_array($value)) {
            if (! array_is_list($value)) {
                ksort($value, SORT_STRING);
            }
            foreach ($value as &$child) {
                $child = self::normalize($child);
            }
        }

        return $value;
    }
}
