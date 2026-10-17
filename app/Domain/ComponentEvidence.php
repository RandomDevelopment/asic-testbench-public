<?php

namespace App\Domain;

final class ComponentEvidence
{
    public const VERSION = 'component-evidence-1.0';

    public const PARSER = 'asicrs-components-1.2';

    /** @return array<string, mixed> */
    public static function parse(string $json, int $sourceAtMs, int $collectedAtMs, int $maxAgeMs, string $ordering = 'ordered'): array
    {
        $facts = [];
        $warnings = [];
        $chipIdentityStates = [];
        $boardIdentityStates = [];
        $boardFansReported = [];
        $groups = array_fill_keys(['boards', 'chains', 'chips', 'fans', 'sensors', 'messages', 'runtime'], 'absent');
        $state = 'present';
        $prefix = '$';
        if (! in_array($ordering, ['ordered', 'duplicate', 'conflicting', 'out_of_order'], true)) {
            $state = 'malformed';
        }
        $envelope = null;
        try {
            if (strlen($json) > 65536) {
                throw new \JsonException('Component payload exceeds its parser limit');
            }
            $envelope = CanonicalJson::decode($json, false);
            $data = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
            if (! is_array($data) || ! str_starts_with(ltrim($json), '{')) {
                $data = [];
                $state = 'malformed';
            }
        } catch (\JsonException) {
            $data = [];
            $state = 'malformed';
        }
        if (array_key_exists('minerStatus', $data) && ! array_key_exists('apiVersion', $data)) {
            $state = 'malformed';
        }
        if (array_key_exists('apiVersion', $data)) {
            if (! in_array($data['apiVersion'], ['synthetic-vnish-status-v1', 'synthetic-vnish-startup-v1', 'synthetic-miner-status-v1'], true)) {
                $state = 'unsupported';
            } elseif (! is_object($envelope->minerStatus ?? null) || ! is_array($data['minerStatus'] ?? null)) {
                $state = 'malformed';
            } else {
                $envelope = $envelope->minerStatus;
                $data = $data['minerStatus'];
                $prefix = '$.minerStatus';
            }
        }
        $stale = $sourceAtMs < 0 || $sourceAtMs > $collectedAtMs || $collectedAtMs - $sourceAtMs > $maxAgeMs;
        if ($state !== 'present') {
            $groups = array_fill_keys(array_keys($groups), $state);
            $warnings[] = $state.'_payload';
        } else {
            foreach (['boards', 'chains', 'fans', 'messages'] as $group) {
                $tracksChips = in_array($group, ['boards', 'chains'], true);
                if (! array_key_exists($group, $data)) {
                    continue;
                }
                if ($data[$group] === null) {
                    $groups[$group] = 'unreadable';
                    if ($tracksChips) {
                        $chipIdentityStates[] = 'unreadable';
                    }

                    continue;
                }
                if (! is_array($envelope->{$group} ?? null) || ! is_array($data[$group]) || ! array_is_list($data[$group]) || count($data[$group]) > ($group === 'boards' ? 16 : 256)) {
                    $groups[$group] = self::state([$groups[$group], 'malformed']);
                    $warnings[] = $group.':malformed';
                    if ($tracksChips) {
                        $chipIdentityStates[] = 'malformed';
                    }

                    continue;
                }
                $groups[$group] = $stale ? 'stale' : 'present';
                $seen = [];
                foreach ($data[$group] as $index => $item) {
                    $path = $prefix.'.'.$group.'['.$index.']';
                    if (! is_object($envelope->{$group}[$index] ?? null) || ! is_array($item)) {
                        $groups[$group] = self::state([$groups[$group], 'malformed']);
                        $warnings[] = $path.':malformed';
                        if ($tracksChips) {
                            $chipIdentityStates[] = 'malformed';
                        }

                        continue;
                    }
                    if ($group === 'messages') {
                        foreach (['code', 'text', 'level', 'chain'] as $field) {
                            $fact = self::fact($item, [$field], 'message/'.$index, 'message', $field, $field === 'chain' ? 'integer' : 'text', null, $path, $sourceAtMs, $stale, $warnings);
                            $facts[] = $fact;
                            $groups['messages'] = self::state([$groups['messages'], $fact['state']]);
                        }

                        continue;
                    }
                    $aliases = $group === 'fans' ? ['fan'] : ['chain', 'chainId', 'boardId'];
                    $id = self::fact($item, $aliases, $group.'/'.$index, $group === 'boards' ? 'board' : ($group === 'chains' ? 'chain' : 'fan'), 'id', 'integer', null, $path, $sourceAtMs, $stale, $warnings);
                    if (! in_array($id['state'], ['present', 'stale'], true)) {
                        $groups[$group] = self::state([$groups[$group], $id['state'] === 'absent' ? 'malformed' : $id['state']]);
                        $warnings[] = $path.':missing_component_id';
                        if ($tracksChips) {
                            $chipIdentityStates[] = $id['state'] === 'absent' ? 'malformed' : $id['state'];
                        }
                    }
                    $identity = $id['state'] === 'present' || $id['state'] === 'stale' ? $id['value'] : 'index-'.$index;
                    $component = ($group === 'boards' ? 'board' : ($group === 'chains' ? 'chain' : 'fan')).'/'.$identity;
                    if (isset($seen[$component])) {
                        $warnings[] = $path.':duplicate_component';
                        if ($tracksChips) {
                            $chipIdentityStates[] = 'conflicting';
                        }
                        $groups[$group] = self::state([$groups[$group], 'conflicting']);
                    }
                    if ($group === 'boards') {
                        if ($id['state'] === 'conflicting') {
                            foreach ($aliases as $alias) {
                                $candidate = $item[$alias] ?? null;
                                if (is_int($candidate) && $candidate >= 0 && $candidate <= 1000000) {
                                    $boardIdentityStates['board/'.$candidate] = 'conflicting';
                                }
                            }
                        }
                        $boardIdentityStates[$component] = self::state([$boardIdentityStates[$component] ?? 'absent', $id['state'] === 'absent' ? 'malformed' : $id['state'], isset($seen[$component]) ? 'conflicting' : 'absent']);
                    }
                    $seen[$component] = true;
                    $id['component'] = $component;
                    $facts[] = $id;
                    if ($group === 'fans') {
                        $facts[] = self::fact($item, ['rpm'], $component, 'fan', 'rpm', 'rpm', 'rpm', $path, $sourceAtMs, $stale, $warnings);
                        $facts[] = self::fact($item, ['required'], $component, 'fan', 'required', 'boolean', null, $path, $sourceAtMs, $stale, $warnings);
                        $facts[] = self::fact($item, ['status'], $component, 'fan', 'status', 'text', null, $path, $sourceAtMs, $stale, $warnings);

                        continue;
                    }
                    $facts[] = self::fact($item, ['active'], $component, $group === 'boards' ? 'board' : 'chain', 'active', 'boolean', null, $path, $sourceAtMs, $stale, $warnings);
                    $facts[] = self::fact($item, ['status'], $component, 'chain', 'status', 'text', null, $path, $sourceAtMs, $stale, $warnings);
                    $facts[] = self::fact($item, ['asic_count', 'asicCount', 'chipCount'], $component, 'chain', 'observed_chips', 'integer', 'chips', $path, $sourceAtMs, $stale, $warnings);
                    $facts[] = self::fact($item, ['expectedChipCount'], $component, 'chain', 'expected_chips', 'integer', 'chips', $path, $sourceAtMs, $stale, $warnings);
                    if ($group === 'boards') {
                        foreach (['chip_temp_c', 'pcb_temp_c'] as $sensor) {
                            $facts[] = self::fact($item, [$sensor], $component.'/'.$sensor, 'sensor', 'temperature', 'number', 'C', $path, $sourceAtMs, $stale, $warnings);
                        }
                        if (array_key_exists('fan_rpm', $item)) {
                            $boardFansReported[$component] = true;
                            if ($item['fan_rpm'] === null) {
                                $groups['fans'] = self::state([$groups['fans'], 'unreadable']);
                                $warnings[] = $path.'.fan_rpm:unreadable';
                            } elseif (! is_array($envelope->{$group}[$index]->fan_rpm ?? null) || ! is_array($item['fan_rpm']) || ! array_is_list($item['fan_rpm']) || count($item['fan_rpm']) > 16) {
                                $groups['fans'] = self::state([$groups['fans'], 'malformed']);
                                $warnings[] = $path.'.fan_rpm:malformed';
                            } else {
                                $groups['fans'] = self::state([$groups['fans'], $stale ? 'stale' : 'present']);
                                foreach ($item['fan_rpm'] as $fan => $rpm) {
                                    $facts[] = self::fact(['rpm' => $rpm], ['rpm'], $component.'/fan/'.$fan, 'fan', 'rpm', 'rpm', 'rpm', $path.'.fan_rpm['.$fan.']', $sourceAtMs, $stale, $warnings, true);
                                }
                            }
                        }
                    }
                }
            }
            $boardIdentityState = $groups['boards'];
            $groups['fans'] = self::state([$groups['fans'], ...array_values(array_intersect_key($boardIdentityStates, $boardFansReported))]);
            foreach ($facts as $fact) {
                if (preg_match('#^(board|chain)/[^/]+$#', $fact['component'], $match)) {
                    $group = $match[1] === 'board' ? 'boards' : 'chains';
                    $groups[$group] = self::state([$groups[$group], $fact['state']]);
                }
            }
            $measurements = [];
            foreach ($facts as $index => $fact) {
                if ($fact['kind'] === 'fan' && preg_match('#^(board/[^/]+)/fan/#', $fact['component'], $owner)) {
                    $identityState = $boardIdentityStates[$owner[1]] ?? 'absent';
                    if (in_array($identityState, ['conflicting', 'malformed', 'unreadable', 'unsupported'], true)) {
                        $facts[$index]['state'] = self::state([$fact['state'], $identityState]);
                        $facts[$index]['value'] = null;
                        $warnings[] = $fact['path'].':'.$identityState;
                    }
                }
                if (in_array($fact['state'], ['present', 'stale'], true) && preg_match('#^(board|chain)/([^/]+)$#', $fact['component'], $match)) {
                    $key = $match[2].':'.$fact['field'];
                    foreach ($measurements[$key] ?? [] as $prior) {
                        if ($facts[$prior]['value'] !== $fact['value']) {
                            $facts[$prior]['state'] = $facts[$index]['state'] = 'conflicting';
                            $groups['chains'] = 'conflicting';
                            if (str_starts_with($facts[$prior]['component'], 'board/') || str_starts_with($fact['component'], 'board/')) {
                                $groups['boards'] = 'conflicting';
                            }
                            $warnings[] = $fact['path'].':conflicting';
                        }
                    }
                    $measurements[$key][] = $index;
                }
            }
            $groups['chains'] = self::state([$groups['chains'], $groups['boards']]);
            foreach (['mining' => ['mining', 'isMining'], 'paused' => ['paused', 'isPaused']] as $field => $aliases) {
                $facts[] = self::fact($data, $aliases, 'runtime', 'runtime', $field, 'boolean', null, $prefix, $sourceAtMs, $stale, $warnings);
            }
            foreach (['chips' => ['observed_chips', 'expected_chips'], 'sensors' => ['temperature'], 'runtime' => ['mining', 'paused'], 'fans' => ['rpm', 'required', 'status']] as $group => $fields) {
                $states = [$group === 'fans' ? $groups['fans'] : ($group === 'chips' ? self::state($chipIdentityStates) : 'absent')];
                foreach ($facts as $fact) {
                    if (in_array($fact['field'], $fields, true) && ($group !== 'fans' || $fact['kind'] === 'fan')) {
                        $states[] = $fact['state'];
                        if ($group === 'sensors' && $fact['state'] !== 'absent' && str_starts_with($fact['component'], 'board/') && in_array($boardIdentityState, ['conflicting', 'malformed', 'unreadable', 'unsupported'], true)) {
                            $states[] = $boardIdentityState;
                        }
                    }
                }
                if ($group === 'fans') {
                    foreach (['malformed', 'unreadable'] as $fanState) {
                        if (array_filter($warnings, fn ($warning) => str_ends_with($warning, '.fan_rpm:'.$fanState))) {
                            $states[] = $fanState;
                        }
                    }
                }
                $groups[$group] = self::state($states);
            }
        }
        if (in_array($ordering, ['conflicting', 'out_of_order'], true)) {
            $orderingState = $ordering === 'conflicting' ? 'conflicting' : 'stale';
            foreach ($groups as $group => $groupState) {
                if ($groupState !== 'absent') {
                    $groups[$group] = self::state([$groupState, $orderingState]);
                }
            }
            $warnings[] = 'sample_ordering:'.$ordering;
        }
        $locationWarnings = [];
        $light = self::fact($data, ['identify_light'], 'location', 'location', 'identify_light', 'boolean', null, $prefix, $sourceAtMs, $stale, $locationWarnings);
        if ($light['state'] !== 'absent' && in_array($ordering, ['conflicting', 'out_of_order'], true)) {
            $light['state'] = self::state([$light['state'], $ordering === 'conflicting' ? 'conflicting' : 'stale']);
            $locationWarnings[] = 'sample_ordering:'.$ordering;
        }
        if ($state !== 'present') {
            $light['state'] = $state;
            $light['value'] = null;
            $locationWarnings[] = $state.'_payload';
        }

        return ['schema_version' => self::VERSION, 'ordering' => $ordering, 'parser_version' => self::PARSER, 'raw_sha256' => hash('sha256', $json), 'source_at_ms' => $sourceAtMs, 'collected_at_ms' => $collectedAtMs, 'groups' => $groups, 'facts' => $facts, 'location' => ['identify_light' => $light, 'warnings' => $locationWarnings], 'warnings' => $warnings];
    }

    /** @param array<string, mixed> $data
     * @param  list<string>  $aliases
     * @param  list<string>  $warnings
     * @return array<string, mixed>
     */
    private static function fact(array $data, array $aliases, string $component, string $kind, string $field, string $type, ?string $unit, string $path, int $time, bool $stale, array &$warnings, bool $exactPath = false): array
    {
        $keys = array_values(array_filter($aliases, fn ($key) => array_key_exists($key, $data)));
        $key = $keys[0] ?? $aliases[0];
        $value = $data[$key] ?? null;
        $valid = match ($type) {
            'rpm' => is_int($value) && $value >= 0 && $value <= 100000,
            'integer' => is_int($value) && $value >= 0 && $value <= 1000000,
            'number' => (is_int($value) || is_float($value)) && is_finite((float) $value) && abs($value) <= 1000000,
            'boolean' => is_bool($value),
            default => is_string($value) && strlen($value) <= 4096,
        };
        $state = $keys === [] ? 'absent' : ($value === null ? 'unreadable' : ($valid ? ($stale ? 'stale' : 'present') : 'malformed'));
        foreach ($keys as $alias) {
            if ($data[$alias] !== $value) {
                $state = 'conflicting';
            }
        }
        if (in_array($state, ['malformed', 'conflicting'], true)) {
            $warnings[] = ($exactPath ? $path : $path.'.'.$key).':'.$state;
        }

        return ['component' => $component, 'kind' => $kind, 'field' => $field, 'value' => $valid && $state !== 'conflicting' ? $value : null, 'state' => $state, 'unit' => $unit, 'path' => $exactPath ? $path : $path.'.'.$key, 'source_at_ms' => $time];
    }

    /** @param list<string> $states */
    private static function state(array $states): string
    {
        foreach (['conflicting', 'malformed', 'unsupported', 'unreadable', 'stale', 'present', 'absent'] as $state) {
            if (in_array($state, $states, true)) {
                return $state;
            }
        }

        return 'absent';
    }
}
