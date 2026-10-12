<?php

namespace App\Domain;

use InvalidArgumentException;

final class ChassisFactsData
{
    public const VERSION = 'chassis-facts-1.0';

    /** @param array<string, mixed> $facts
     * @return array<string, mixed>
     */
    public static function validate(array $facts): array
    {
        $keys = array_keys($facts);
        sort($keys);
        if ($keys !== ['owner', 'sticker_hashrate_ths', 'sticker_model', 'visual_condition']) {
            throw new InvalidArgumentException('Supply only the approved chassis fact fields.');
        }
        foreach (['owner' => 255, 'sticker_model' => 255, 'visual_condition' => 1000] as $field => $limit) {
            $value = $facts[$field];
            if ($value !== null && (! is_string($value) || trim($value) === '' || mb_strlen($value) > $limit)) {
                throw new InvalidArgumentException('Use a bounded text value or unknown for '.$field.'.');
            }
        }
        $rating = $facts['sticker_hashrate_ths'];
        if ($rating !== null && ((! is_int($rating) && ! is_float($rating)) || ! is_finite((float) $rating) || $rating < 0 || $rating > 1000000)) {
            throw new InvalidArgumentException('Use a finite nonnegative sticker rating in TH/s, or unknown.');
        }

        return $facts;
    }
}
