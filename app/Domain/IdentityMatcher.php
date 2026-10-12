<?php

namespace App\Domain;

final class IdentityMatcher
{
    public const VERSION = 'identity-1.4';

    /** @param array<string, mixed> $facts
     * @return array<string, string|null>
     */
    public static function normalize(array $facts): array
    {
        $normalized = [];
        foreach (['model', 'mac_address', 'serial_number', 'controller_id'] as $field) {
            $value = $facts[$field] ?? null;
            if ($value !== null && (! is_string($value) || ! preg_match('/^[a-zA-Z0-9:._-]{1,80}$/D', $value))) {
                throw new \InvalidArgumentException('Invalid identity evidence.');
            }
            if ($field === 'mac_address' && is_string($value)) {
                $hex = str_replace([':', '-', '.'], '', $value);
                $value = preg_match('/^[a-fA-F0-9]{12}$/D', $hex) ? implode(':', str_split(strtolower($hex), 2)) : strtolower($value);
            }
            $normalized[$field] = $value;
        }

        return $normalized;
    }

    /** @param array<string, mixed> $facts
     * @param  list<array{id: string, facts: array<string, mixed>}>  $known
     * @return array{outcome: string, reason: string, candidates: list<string>}
     */
    public static function decide(array $facts, array $known): array
    {
        $facts = self::normalize($facts);
        $hits = [];
        $changes = [];
        foreach ($known as $miner) {
            // Retained legacy model labels need not follow the incoming identifier grammar.
            $previous = self::normalize(array_replace($miner['facts'], ['model' => null]));
            $previous['model'] = $miner['facts']['model'] ?? null;
            $matches = 0;
            $changed = false;
            foreach (['mac_address', 'serial_number', 'controller_id'] as $field) {
                if ($facts[$field] !== null && $previous[$field] !== null) {
                    $matches += (int) ($facts[$field] === $previous[$field]);
                    $changed = $changed || $facts[$field] !== $previous[$field];
                }
            }
            if ($matches > 0) {
                $hits[$miner['id']] = $matches;
                $changes[$miner['id']] = $changed || ($facts['model'] !== null && $previous['model'] !== null && $facts['model'] !== $previous['model']);
            }
        }
        $ids = array_keys($hits);
        sort($ids);
        if (count($ids) > 1) {
            return ['outcome' => 'conflicting', 'reason' => 'Identifiers point to multiple miners.', 'candidates' => $ids];
        }
        if (count($ids) === 1 && $changes[$ids[0]]) {
            return ['outcome' => 'conflicting', 'reason' => 'Known identifiers or model changed. Review component history.', 'candidates' => $ids];
        }
        if (count($ids) === 1 && $hits[$ids[0]] >= 2) {
            return ['outcome' => 'matched', 'reason' => 'At least two independent identifiers agree.', 'candidates' => $ids];
        }
        $identifiers = count(array_filter(array_intersect_key($facts, array_flip(['mac_address', 'serial_number', 'controller_id'])), fn ($value) => $value !== null));
        if ($ids === [] && $identifiers >= 2) {
            return ['outcome' => 'new', 'reason' => 'No known identifier matches; at least two identifiers are present.', 'candidates' => []];
        }

        return ['outcome' => 'ambiguous', 'reason' => 'Insufficient independent evidence. Operator review is required.', 'candidates' => $ids];
    }
}
