<?php

namespace App\Domain;

use InvalidArgumentException;

final class HistoryFacts
{
    public const VERSION = 'history-1.0';

    /** @param array<string, mixed> $observation
     * @return array<string, mixed>
     */
    public static function fromObservation(array $observation): array
    {
        $facts = IdentityMatcher::normalize($observation);
        foreach (['firmware_family', 'firmware_version'] as $field) {
            $value = $observation[$field] ?? null;
            if ($value !== null && (! is_string($value) || ! preg_match('/^[a-zA-Z0-9._-]{1,80}$/D', $value))) {
                throw new InvalidArgumentException('Invalid firmware observation.');
            }
            $facts[$field] = $value;
        }
        $boards = $observation['board_identifiers'] ?? null;
        if ($boards !== null) {
            if (! is_array($boards) || ! array_is_list($boards) || count($boards) > 16) {
                throw new InvalidArgumentException('Invalid board observations.');
            }
            foreach ($boards as $board) {
                if (! is_string($board) || ! preg_match('/^[a-zA-Z0-9._-]{1,80}$/D', $board)) {
                    throw new InvalidArgumentException('Invalid board identifier.');
                }
            }
        }
        $facts['board_identifiers'] = $boards;

        return $facts;
    }
}
