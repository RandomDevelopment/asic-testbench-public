<?php

namespace App\Domain;

final class TestEvaluator
{
    public const VERSION = 'evaluator-1.2';

    public const COMPONENT_PARSER = 'asicrs-components-1.3';

    public const MAX_INPUT_BYTES = 2097152;

    /** @param array<string, mixed> $policy
     * @param  array<string, mixed>  $timing
     * @param  list<array<string, mixed>>  $samples
     * @param  list<array<string, mixed>>  $components
     * @return array<string, mixed>
     */
    public static function evaluate(array $policy, array $timing, array $samples, array $components, bool $identityVerified, bool $configurationVerified, bool $final, bool $evidenceLimitExceeded = false, bool $evidenceMissing = false): array
    {
        $faults = [];
        $evidenceLimitExceeded = $evidenceLimitExceeded || count($samples) > 512;
        $incomplete = $evidenceLimitExceeded || $evidenceMissing;
        if ($evidenceMissing) {
            $faults[] = self::fault('missing_compatible_interpretation', 'blocking', 'evidence', [], false, 'evidence');
        }
        if ($evidenceLimitExceeded) {
            $faults[] = self::fault('evidence_limit_exceeded', 'blocking', 'evidence', [], false, 'evidence');
        }
        $hardwareFailure = false;
        $terminal = false;
        $bySample = [];
        foreach ($components as $component) {
            if (isset($bySample[$component['sample_id']])) {
                $incomplete = true;
            }
            $bySample[$component['sample_id']] = $component;
        }
        $summarySamples = [];
        $lastAt = null;
        $intervalFirst = $intervalLast = null;
        $startupFailed = false;
        $latestSourceAt = $samples === [] ? null : max(array_column($samples, 'source_at_ms'));
        $sourceHashes = $ambiguousSources = [];
        foreach ($samples as $sample) {
            $at = $sample['source_at_ms'];
            if ((isset($sourceHashes[$at]) && $sourceHashes[$at] !== $sample['raw_sha256']) || ! in_array($sample['ordering'], ['ordered', 'duplicate'], true)) {
                $ambiguousSources[$at] = true;
            }
            $sourceHashes[$at] = $sample['raw_sha256'];
        }
        $firstShares = $lastShares = null;
        $firstShareSource = $lastShareSource = $shareResetSource = [];
        $shareReset = false;
        if (! $identityVerified || ! $configurationVerified) {
            $faults[] = self::fault(! $identityVerified ? 'identity_conflict' : 'configuration_unverified', 'blocking', 'target', [], false, 'authorization');
        }
        if (($policy['version'] ?? null) !== TestTiming::VERSION || ($timing['version'] ?? null) !== TestTiming::VERSION) {
            $incomplete = true;
        }
        foreach ($samples as $sample) {
            if (! $identityVerified || ! $configurationVerified) {
                continue;
            }
            if ($timing['started_at_ms'] !== null && $sample['source_at_ms'] < $timing['started_at_ms']) {
                $startup = self::evaluate($policy, TestTiming::initial($policy), [$sample], isset($bySample[$sample['id']]) ? [$bySample[$sample['id']]] : [], $identityVerified, $configurationVerified, false);
                $collectedInInterval = ($sample['collected_at_ms'] ?? $sample['source_at_ms']) >= $timing['started_at_ms'];
                $incomplete = $incomplete || ($collectedInInterval && ! $startup['eligible']);
                foreach ($startup['faults'] as $fault) {
                    if ($collectedInInterval || in_array($fault['classification'], ['hardware', 'performance'], true)) {
                        $faults[] = $fault;
                    }
                }

                continue;
            }
            $source = ['sample_id' => $sample['id'], 'component_id' => $bySample[$sample['id']]['id'] ?? null, 'path' => '$'];
            if (($sample['ordering'] ?? null) === 'duplicate') {
                continue;
            }
            $component = $bySample[$sample['id']] ?? null;
            $valid = $sample['schema_version'] === TelemetrySample::VERSION && $sample['parser_version'] === TelemetrySample::PARSER && $sample['source_class'] === 'synthetic' && $sample['ordering'] === 'ordered' && $component !== null && $component['parser_version'] === self::COMPONENT_PARSER && $component['schema_version'] === ComponentEvidence::VERSION && $component['raw_sha256'] === $sample['raw_sha256'] && $component['source_at_ms'] === $sample['source_at_ms'] && ! array_intersect($component['warnings'], ['malformed_payload', 'unsupported_payload']) && ! array_filter($sample['warnings'], fn ($warning) => $warning === 'stale_source' || str_starts_with($warning, 'missing_provenance:') || str_starts_with($warning, 'unsupported_provenance:') || in_array($warning, ['identity_conflict', 'identity_unverified', 'firmware_conflict', 'pool_configuration_conflict', 'configuration_binding_missing'], true));
            if (! $valid || ($lastAt !== null && $sample['source_at_ms'] <= $lastAt)) {
                $incomplete = true;
                $faults[] = self::fault('conflicting_evidence', 'blocking', 'evidence', $source, false, 'evidence');

                continue;
            }
            $lastAt = $sample['source_at_ms'];
            $fanIds = [];
            foreach ($component['facts'] as $fact) {
                if ($fact['kind'] === 'fan' && $fact['field'] === 'id' && $fact['state'] === 'present') {
                    $fanIds[$fact['component']] = ($fanIds[$fact['component']] ?? 0) + 1;
                }
            }
            $optionalFans = [];
            foreach ($component['facts'] as $fact) {
                if ($fact['kind'] === 'fan' && $fact['field'] === 'required' && $fact['state'] === 'present' && $fact['value'] === false && ($fanIds[$fact['component']] ?? 0) === 1) {
                    $optionalFans[$fact['component']] = true;
                }
            }
            $ungradedFans = $optionalFans;
            foreach ($component['facts'] as $fact) {
                if ($fact['kind'] === 'fan' && $fact['field'] === 'required' && $fact['state'] !== 'absent' && ($fact['state'] !== 'present' || $fact['value'] !== true)) {
                    $ungradedFans[$fact['component']] = true;
                }
            }
            $ignoredWarnings = [];
            $component['facts'] = array_values(array_filter($component['facts'], function ($fact) use ($optionalFans, &$ignoredWarnings): bool {
                if ($fact['kind'] === 'fan' && isset($optionalFans[$fact['component']]) && in_array($fact['field'], ['rpm', 'status'], true)) {
                    $ignoredWarnings[] = $fact['path'].':'.$fact['state'];

                    return false;
                }

                return true;
            }));
            $component['warnings'] = array_values(array_diff($component['warnings'], $ignoredWarnings));
            if ($optionalFans !== [] && $component['groups']['fans'] !== 'absent' && ! array_filter($component['facts'], fn ($fact) => $fact['kind'] === 'fan' && ! in_array($fact['state'], ['present', 'absent'], true)) && ! array_filter($component['warnings'], fn ($warning) => str_contains($warning, '.fan_rpm') || preg_match('/(?:^|\.)fans(?:\[|:)/', $warning)) && ! in_array($component['groups']['boards'], ['stale', 'malformed', 'conflicting', 'unreadable', 'unsupported'], true)) {
                $component['groups']['fans'] = 'present';
            }
            $sampleInvalid = false;
            $activity = [];
            $observedCounts = [];
            $conflictingChipExpectations = [];
            $conflictingComponents = [];
            foreach ($component['facts'] as $fact) {
                if ($fact['field'] === 'expected_chips' && $fact['state'] !== 'absent' && ($fact['state'] !== 'present' || $fact['value'] !== $policy['thresholds']['expected_chips_per_chain'])) {
                    $key = preg_replace('#^board/#', 'chain/', $fact['component']);
                    $conflictingChipExpectations[$key] = true;
                    $sampleInvalid = $incomplete = true;
                    $faults[] = self::fault('conflicting_evidence', 'blocking', $key, array_replace($source, ['path' => $fact['path']]), false, 'evidence', $fact['value'], $policy['thresholds']['expected_chips_per_chain']);
                }
                if ($fact['field'] === 'observed_chips' && $fact['state'] === 'present') {
                    $key = preg_replace('#^board/#', 'chain/', $fact['component']);
                    if (isset($observedCounts[$key]) && $observedCounts[$key]['value'] !== $fact['value']) {
                        $conflictingComponents[$key] = true;
                        $sampleInvalid = $incomplete = true;
                    }
                    $observedCounts[$key] = $fact;
                }
            }

            $minimumChips = max(1, $policy['thresholds']['expected_chips_per_chain'] - $policy['thresholds']['chip_tolerance']);
            foreach ($component['facts'] as $fact) {
                if (! in_array($fact['kind'], ['board', 'chain'], true) || ! in_array($fact['field'], ['active', 'status'], true)) {
                    continue;
                }
                $key = preg_replace('#^board/#', 'chain/', $fact['component']);
                $factSource = ['sample_id' => $sample['id'], 'component_id' => $component['id'], 'path' => $fact['path']];
                if ($fact['state'] !== 'present') {
                    if ($fact['state'] !== 'absent') {
                        $conflictingComponents[$key] = true;
                        $sampleInvalid = $incomplete = true;
                        $faults[] = self::fault('conflicting_evidence', 'blocking', $key, $factSource, false, 'evidence', $fact['state'], 'present');
                    }

                    continue;
                }
                if ($fact['field'] === 'status' && ! in_array($fact['value'], ['healthy', 'active', 'running', 'failed'], true)) {
                    $conflictingComponents[$key] = true;
                    $sampleInvalid = $incomplete = true;
                    $faults[] = self::fault('unclassified_component_status', 'blocking', $key, $factSource, false, 'evidence', $fact['value'], ['healthy', 'active', 'running', 'failed']);

                    continue;
                }
                if ($fact['field'] === 'status' && $fact['value'] === 'failed') {
                    continue;
                }
                if ($fact['field'] === 'status' && isset($observedCounts[$key]) && $observedCounts[$key]['value'] < $minimumChips) {
                    $conflictingComponents[$key] = true;
                    $sampleInvalid = $incomplete = true;
                    $faults[] = self::fault('conflicting_evidence', 'blocking', $key, array_replace($factSource, ['path' => $observedCounts[$key]['path'], 'status_path' => $fact['path']]), false, 'evidence', $observedCounts[$key]['value'], $minimumChips);

                    continue;
                }
                $active = $fact['field'] === 'active' ? $fact['value'] : true;
                if (isset($activity[$key]) && $activity[$key] !== $active) {
                    $conflictingComponents[$key] = true;
                    $sampleInvalid = $incomplete = true;
                    $faults[] = self::fault('conflicting_activity', 'blocking', $key, $factSource, false, 'evidence', $active, $activity[$key]);
                }
                $activity[$key] = $active;
            }

            $fields = $sample['fields'];
            $runtimeFacts = [];
            foreach ($component['facts'] as $fact) {
                if ($fact['kind'] === 'runtime') {
                    $runtimeFacts[$fact['field']] = $fact;
                }
            }
            $runtimeConsistent = true;
            foreach (['mining', 'paused'] as $name) {
                $fact = $runtimeFacts[$name] ?? null;
                if ($fact === null || $fact['state'] !== 'present' || $fields[$name]['state'] !== 'present' || $fact['value'] !== $fields[$name]['value']) {
                    $runtimeConsistent = false;
                    $sampleInvalid = $incomplete = true;
                    $faults[] = self::fault('conflicting_evidence', 'blocking', 'runtime', array_replace($source, ['path' => $fact['path'] ?? '$.'.$name]), false, 'evidence');
                }
            }
            $runtimeMining = $runtimeConsistent && $fields['mining']['value'] === true && $fields['paused']['value'] === false;
            $required = ['hashrate_ths', 'power_w', 'temperature_c', 'mining', 'paused', 'boards', 'pools', 'faults', 'messages'];
            if ($policy['shares_must_increase']) {
                $required[] = 'shares';
            }
            $sampleComplete = ! array_filter($required, fn ($field) => ($fields[$field]['state'] ?? null) !== 'present');
            $sampleInvalid = $sampleInvalid || ! $sampleComplete || $component['warnings'] !== [];
            $incomplete = $incomplete || $sampleInvalid;
            foreach ($component['warnings'] as $warning) {
                if (str_contains($warning, ':duplicate_component') || str_contains($warning, ':missing_component_id')) {
                    $prefix = substr($warning, 0, strpos($warning, ':'));
                    foreach ($component['facts'] as $fact) {
                        if ($fact['field'] === 'id' && str_starts_with($fact['path'], $prefix.'.')) {
                            $conflictingComponents[preg_replace('#^(board|chain)/([^/]+).*#', 'chain/$2', $fact['component'])] = true;
                        }
                    }
                }
            }
            if (($fields['mining']['value'] ?? null) === true && ($fields['paused']['value'] ?? null) === true) {
                $sampleInvalid = $incomplete = true;
                $runtimeConsistent = false;
                $faults[] = self::fault('contradictory_runtime', 'blocking', 'runtime', $source, false, 'evidence');
            }
            if (($fields['faults']['state'] ?? null) === 'present' && $fields['faults']['value'] !== []) {
                $sampleInvalid = $incomplete = true;
                $faults[] = self::fault('vendor_fault_unclassified', 'blocking', 'vendor', array_replace($source, ['path' => '$.faults']), false, 'evidence');
            }
            if ($fields['shares']['state'] === 'present') {
                $accepted = $fields['shares']['value']['accepted'];
                $shareSource = array_replace($source, ['path' => '$.shares.accepted']);
                if ($lastShares !== null && $accepted < $lastShares && ! $shareReset) {
                    $shareResetSource = $shareSource + ['sample_ids' => [$lastShareSource['sample_id'], $sample['id']], 'accepted_counts' => [$lastShares, $accepted]];
                    $shareReset = true;
                }
                if ($firstShares === null) {
                    $firstShares = $accepted;
                    $firstShareSource = $shareSource;
                }
                $lastShares = $accepted;
                $lastShareSource = $shareSource;
            }
            $thresholds = $policy['thresholds'];
            $temperature = $fields['temperature_c'];
            if ($temperature['state'] === 'present' && $temperature['value'] > $thresholds['max_temperature_c']) {
                $faults[] = self::fault('unsafe_temperature', 'error', 'miner', array_replace($source, ['path' => '$.temperature_c']), in_array('unsafe_temperature', $policy['terminal_faults'], true), 'hardware', $temperature['value'], $thresholds['max_temperature_c']);
            }
            $fanCount = $sensorCount = 0;
            $fanConflict = false;
            $counts = [];
            $activityBoards = $boardKeys = $sensorsByBoard = $messages = $healthyFans = $failedFans = $fanRpmPresent = $invalidFanStatuses = [];
            foreach ($component['facts'] as $fact) {
                if ($fact['kind'] === 'fan' && $fact['field'] === 'status' && ! isset($ungradedFans[$fact['component']]) && $fact['state'] !== 'absent' && ($fact['state'] !== 'present' || ! in_array($fact['value'], ['healthy', 'active', 'running', 'failed'], true))) {
                    $invalidFanStatuses[$fact['component']] = true;
                    $fanConflict = true;
                }
                if ($fact['kind'] === 'fan' && $fact['field'] === 'status' && $fact['state'] === 'present' && $fact['value'] === 'failed') {
                    $failedFans[$fact['component']] = true;
                }
                if ($fact['kind'] === 'fan' && $fact['field'] === 'rpm' && $fact['state'] === 'present') {
                    $fanRpmPresent[$fact['component']] = true;
                }
                if ($fact['kind'] === 'fan' && $fact['field'] === 'status' && $fact['state'] === 'present' && in_array($fact['value'], ['healthy', 'active', 'running'], true)) {
                    $healthyFans[$fact['component']] = $fact['path'];
                }
                if ($fact['kind'] === 'message' && $fact['state'] === 'present') {
                    $messages[$fact['component']][$fact['field']] = $fact;
                }
                if ($fact['kind'] === 'board' && $fact['field'] === 'id' && $fact['state'] === 'present') {
                    $boardKeys[preg_replace('#^board/#', 'chain/', $fact['component'])] = true;
                }
            }
            $boardIds = count($boardKeys);
            $topologyConflict = $extraBoards = $boardIds > $thresholds['expected_boards'];
            if ($extraBoards) {
                $sampleInvalid = $incomplete = true;
                $faults[] = self::fault('topology_conflict', 'blocking', 'boards', $source, false, 'evidence');
            }
            foreach ($component['facts'] as $fact) {
                $factSource = ['sample_id' => $sample['id'], 'component_id' => $component['id'], 'path' => $fact['path']];
                if ($fact['kind'] === 'message' && $fact['field'] === 'level' && $fact['state'] !== 'present') {
                    $sampleInvalid = $incomplete = true;
                    $faults[] = self::fault('vendor_error_unclassified', 'blocking', $fact['component'], $factSource, false, 'evidence');
                }
                if ($fact['state'] !== 'present') {
                    if (in_array($fact['state'], ['stale', 'malformed', 'conflicting', 'unreadable'], true)) {
                        $sampleInvalid = $incomplete = true;
                    }

                    continue;
                }
                if ($fact['field'] !== 'temperature' && isset($conflictingComponents[preg_replace('#^(board|chain)/([^/]+).*#', 'chain/$2', $fact['component'])])) {
                    continue;
                }
                if ($fact['kind'] === 'fan' && $fact['field'] === 'status' && ! isset($ungradedFans[$fact['component']]) && ! in_array($fact['value'], ['healthy', 'active', 'running', 'failed'], true)) {
                    $sampleInvalid = $incomplete = true;
                    $faults[] = self::fault('unclassified_component_status', 'blocking', $fact['component'], $factSource, false, 'evidence', $fact['value'], ['healthy', 'active', 'running', 'failed']);
                }
                if ($fact['kind'] === 'message' && $fact['field'] === 'level' && $fact['value'] === 'error') {
                    $message = $messages[$fact['component']];
                    $vendorCode = $message['code']['value'] ?? null;
                    $chain = $message['chain']['value'] ?? null;
                    $code = match ($vendorCode) {
                        '2004' => 'dead_fan',
                        '1005' => $chain === null ? null : 'failed_chain',
                        default => null,
                    };
                    if ($code === 'failed_chain' && ($extraBoards || (($boardKeys !== [] || $component['groups']['boards'] === 'present') && ! isset($boardKeys['chain/'.$chain])))) {
                        $sampleInvalid = $incomplete = true;
                        $topologyConflict = true;
                        $faults[] = self::fault('topology_conflict', 'blocking', 'chain/'.$chain, $factSource, false, 'evidence');

                        continue;
                    }
                    if ($code !== null) {
                        $faults[] = self::fault($code, 'error', $code === 'failed_chain' ? 'chain/'.$chain : 'fans', array_replace($factSource, ['path' => $message['code']['path'], 'vendor_code' => $vendorCode, 'vendor_message' => $message['text']['value'] ?? null]), in_array($code, $policy['terminal_faults'], true), 'hardware', $vendorCode, 'no vendor fault');

                        continue;
                    }
                }
                if ($fact['kind'] === 'message' && $fact['field'] === 'level' && ! in_array($fact['value'], ['info', 'warning'], true)) {
                    $sampleInvalid = $incomplete = true;
                    $faults[] = self::fault('vendor_error_unclassified', 'blocking', $fact['component'], $factSource, false, 'evidence');
                }
                $code = null;
                if ($extraBoards && preg_match('#^(board|chain)/#', $fact['component']) && $fact['field'] !== 'temperature') {
                    continue;
                }
                $boardKey = preg_replace('#^(board|chain)/([^/]+).*#', 'chain/$2', $fact['component']);
                if (($boardKeys !== [] || $component['groups']['boards'] === 'present') && in_array($fact['kind'], ['board', 'chain'], true) && ! isset($boardKeys[$boardKey])) {
                    $sampleInvalid = $incomplete = true;
                    $topologyConflict = true;
                    $faults[] = self::fault('topology_conflict', 'blocking', $boardKey, $factSource, false, 'evidence');

                    continue;
                }
                if (isset($boardKeys[$boardKey]) && in_array($fact['kind'], ['board', 'chain'], true) && ($fact['field'] === 'active' || ($fact['field'] === 'status' && in_array($fact['value'], ['healthy', 'active', 'running', 'failed'], true)))) {
                    $activityBoards[preg_replace('#^board/#', 'chain/', $fact['component'])] = true;
                }
                if (isset($boardKeys[$boardKey]) && in_array($fact['kind'], ['board', 'chain'], true) && $fact['field'] === 'active' && $fact['value'] === false && $runtimeMining) {
                    $code = 'dead_board';
                } elseif ($fact['kind'] === 'chain' && $fact['field'] === 'status' && $fact['value'] === 'failed') {
                    $code = 'failed_chain';
                } elseif ($fact['kind'] === 'fan' && $fact['field'] === 'status' && $fact['value'] === 'failed' && ! isset($ungradedFans[$fact['component']])) {
                    $code = 'dead_fan';
                    if (! isset($fanRpmPresent[$fact['component']])) {
                        $fanCount++;
                    }
                } elseif ($fact['field'] === 'observed_chips') {
                    if (! isset($boardKeys[$boardKey])) {
                        $sampleInvalid = $incomplete = true;

                        continue;
                    }
                    $counts[$boardKey] = $fact['value'];
                    if ($runtimeMining && ! isset($conflictingChipExpectations[$boardKey])) {
                        $code = $fact['value'] === 0 ? 'failed_chain' : ($fact['value'] < $thresholds['expected_chips_per_chain'] - $thresholds['chip_tolerance'] ? 'dead_chip' : null);
                    }
                    if ($fact['value'] > $thresholds['expected_chips_per_chain']) {
                        $sampleInvalid = $incomplete = true;
                    }
                } elseif ($fact['field'] === 'rpm') {
                    if (isset($ungradedFans[$fact['component']]) || isset($invalidFanStatuses[$fact['component']])) {
                        continue;
                    }
                    $fanCount++;
                    $code = $runtimeMining && $fact['value'] < $thresholds['min_fan_rpm'] ? 'dead_fan' : null;
                    if ($code !== null && isset($healthyFans[$fact['component']])) {
                        $fanConflict = $sampleInvalid = $incomplete = true;
                        $faults[] = self::fault('conflicting_evidence', 'blocking', $fact['component'], $factSource + ['status_path' => $healthyFans[$fact['component']]], false, 'evidence', $fact['value'], $thresholds['min_fan_rpm']);

                        continue;
                    }
                } elseif ($fact['field'] === 'temperature') {
                    $sensorCount++;
                    $sensorsByBoard[$boardKey][$fact['component']] = true;
                    $code = $fact['value'] > $thresholds['max_temperature_c'] ? 'unsafe_temperature' : null;
                }
                if ($code !== null) {
                    $faults[] = self::fault($code, 'error', $fact['component'], $factSource, in_array($code, $policy['terminal_faults'], true), 'hardware', $fact['value'], match ($fact['field']) {
                        'rpm' => $thresholds['min_fan_rpm'], 'temperature' => $thresholds['max_temperature_c'], 'active' => true, 'observed_chips' => $thresholds['expected_chips_per_chain'] - $thresholds['chip_tolerance'], default => 'healthy'
                    });
                }
            }
            $chainEvidenceUsable = array_intersect([$component['groups']['chains'], $component['groups']['chips']], ['conflicting', 'malformed', 'unsupported', 'unreadable', 'stale']) === [];
            if (! $topologyConflict && $chainEvidenceUsable && $runtimeMining && $sampleComplete && $conflictingComponents === [] && $component['groups']['boards'] === 'present' && $boardIds < $thresholds['expected_boards']) {
                $boardPath = preg_replace('/\.[^.]+$/', '.boards', $runtimeFacts['mining']['path']);
                $faults[] = self::fault('dead_board', 'error', 'boards', array_replace($source, ['path' => $boardPath]), in_array('dead_board', $policy['terminal_faults'], true), 'hardware', $boardIds, $thresholds['expected_boards']);
            }
            $fanEvidenceComplete = ! $fanConflict && $component['groups']['fans'] === 'present' && ! array_filter($component['facts'], fn ($fact) => $fact['kind'] === 'fan' && $fact['field'] === 'rpm' && ! isset($ungradedFans[$fact['component']]) && (($fact['state'] !== 'present' && ! ($fact['state'] === 'absent' && isset($failedFans[$fact['component']]))) || isset($conflictingComponents[preg_replace('#^(board|chain)/([^/]+).*#', 'chain/$2', $fact['component'])])));
            if (! $extraBoards && $runtimeMining && $fanEvidenceComplete && $fanCount < $thresholds['min_required_fans']) {
                $faults[] = self::fault('dead_fan', 'error', 'fans', $source, in_array('dead_fan', $policy['terminal_faults'], true), 'hardware', $fanCount, $thresholds['min_required_fans']);
            }
            if ($component['groups']['boards'] !== 'present' || ! $chainEvidenceUsable || ! $fanEvidenceComplete || ($boardKeys !== [] && $component['groups']['sensors'] !== 'present') || array_diff(array_keys($boardKeys), array_keys($counts)) !== [] || count($activityBoards) < count($boardKeys) || array_filter(array_keys($boardKeys), fn ($key) => count($sensorsByBoard[$key] ?? []) < $thresholds['min_sensors_per_board']) !== []) {
                $sampleInvalid = $incomplete = true;
            }
            if (! $sampleInvalid && $conflictingComponents === []) {
                $summarySamples[] = $sample;
            }
            $healthy = $sampleComplete && $runtimeMining && $fields['hashrate_ths']['value'] > 0 && $fields['power_w']['value'] > 0;
            if ($timing['started_at_ms'] !== null && $sample['source_at_ms'] >= $timing['started_at_ms']) {
                if (! $healthy || ($intervalLast !== null && $sample['source_at_ms'] - $intervalLast > $policy['max_gap_seconds'] * 1000)) {
                    $incomplete = true;
                    $faults[] = self::fault('runtime_interruption', 'error', 'runtime', $source, false, 'interval');
                }
                foreach (['power_w' => 'min_power_w'] as $field => $threshold) {
                    if ($fields[$field]['state'] === 'present' && $fields[$field]['value'] < $thresholds[$threshold]) {
                        $faults[] = self::fault('performance_below_threshold', 'error', $field, array_replace($source, ['path' => '$.'.$field]), false, 'performance', $fields[$field]['value'], $thresholds[$threshold]);
                    }
                }
                $intervalFirst ??= $sample['source_at_ms'];
                $intervalLast = $sample['source_at_ms'];
            }
            if ($runtimeConsistent && $timing['status'] === 'startup_timeout' && $timing['startup_at_ms'] !== null) {
                $deadlineAt = $timing['startup_at_ms'] + $policy['startup_timeout_seconds'] * 1000;
                $decisionAt = max($deadlineAt, $timing['watermark_ms'] ?? 0, $timing['last_at_ms'] ?? 0);
                $freshStartupSource = ! isset($ambiguousSources[$sample['source_at_ms']]) && $sample['source_at_ms'] === $latestSourceAt && $sample['source_at_ms'] >= $decisionAt - $policy['max_gap_seconds'] * 1000;
                if ($freshStartupSource && ($fields['mining']['value'] === false || $fields['paused']['value'] === true || ($fields['hashrate_ths']['state'] === 'present' && $fields['hashrate_ths']['value'] === 0))) {
                    $startupFailed = true;
                    foreach (['mining' => false, 'paused' => true, 'hashrate_ths' => 0] as $field => $notStarted) {
                        if ($fields[$field]['state'] === 'present' && $fields[$field]['value'] === $notStarted) {
                            $faults[] = self::fault('no_start', 'error', 'runtime', array_replace($source, ['path' => $fields[$field]['path']]), in_array('no_start', $policy['terminal_faults'], true), 'hardware', $notStarted, match ($field) {
                                'mining' => true, 'paused' => false, 'hashrate_ths' => '> 0',
                            });
                        }
                    }
                } elseif ($freshStartupSource && $runtimeMining) {
                    foreach (['hashrate_ths' => 'min_hashrate_ths', 'power_w' => 'min_power_w'] as $field => $threshold) {
                        if ($fields[$field]['state'] === 'present' && $fields[$field]['value'] < $thresholds[$threshold]) {
                            $faults[] = self::fault('performance_below_threshold', 'error', $field, array_replace($source, ['path' => '$.'.$field]), false, 'performance', $fields[$field]['value'], $thresholds[$threshold]);
                        }
                    }
                }
            }
        }
        foreach ($faults as $fault) {
            $hardwareFailure = $hardwareFailure || in_array($fault['classification'], ['hardware', 'performance'], true);
            $terminal = $terminal || $fault['terminal'];
        }
        if ($timing['status'] === 'startup_timeout') {
            $faults[] = self::fault('startup_deadline', 'blocking', 'runtime', [], false, 'evidence');
        }
        $sharesProgress = $firstShares !== null && $lastShares !== null && $lastShares > $firstShares && ! $shareReset;
        if ($policy['shares_must_increase'] && ($shareReset || ($final && ! $sharesProgress))) {
            $incomplete = true;
            $faults[] = self::fault('shares_not_progressing', 'blocking', 'shares', $shareReset ? $shareResetSource : ($lastShareSource === [] ? [] : $lastShareSource + ['sample_ids' => [$firstShareSource['sample_id'], $lastShareSource['sample_id']], 'accepted_counts' => [$firstShares, $lastShares]]), false, 'evidence');
        }
        $coverage = $samples !== [] && $timing['status'] === 'complete' && $intervalFirst === $timing['started_at_ms'] && $intervalLast !== null && $intervalLast - $intervalFirst >= $policy['duration_seconds'] * 1000;
        if ($incomplete || ($final && ! $coverage)) {
            $faults[] = self::fault('incomplete_evidence', 'blocking', 'evidence', [], false, 'evidence');
        }

        $summaries = [];
        foreach (['hashrate_ths', 'rolling_hashrate_ths', 'theoretical_hashrate_ths', 'power_w', 'temperature_c'] as $name) {
            $values = [];
            $withinMs = 0;
            $prior = null;
            foreach ($summarySamples as $sample) {
                if ($timing['started_at_ms'] !== null && $sample['source_at_ms'] < $timing['started_at_ms']) {
                    continue;
                }
                $field = $sample['fields'][$name] ?? null;
                if ($sample['ordering'] !== 'ordered' || $field === null || $field['state'] !== 'present') {
                    $prior = null;

                    continue;
                }
                $value = $field['value'];
                $inside = match ($name) {
                    'hashrate_ths', 'rolling_hashrate_ths' => $value >= $policy['thresholds']['min_hashrate_ths'],
                    'power_w' => $value >= $policy['thresholds']['min_power_w'],
                    'temperature_c' => $value <= $policy['thresholds']['max_temperature_c'],
                    default => null,
                };
                if ($prior !== null && $inside && $prior['inside'] && $sample['source_at_ms'] - $prior['at'] <= $policy['max_gap_seconds'] * 1000) {
                    $withinMs += max(0, $sample['source_at_ms'] - $prior['at']);
                }
                $prior = ['at' => $sample['source_at_ms'], 'inside' => $inside];
                $values[] = $value;
            }
            $average = $values === [] ? null : array_sum($values) / count($values);
            $variance = $values === [] ? null : array_sum(array_map(fn ($value) => ($value - $average) ** 2, $values)) / count($values);
            $summaries[$name] = ['count' => count($values), 'average' => $average, 'final' => $values === [] ? null : $values[count($values) - 1], 'minimum' => $values === [] ? null : min($values), 'maximum' => $values === [] ? null : max($values), 'standard_deviation' => $variance === null ? null : sqrt($variance), 'within_threshold_ms' => $name === 'theoretical_hashrate_ths' ? null : $withinMs];
        }

        if ($final && $coverage) {
            foreach (['average' => 'min_average_hashrate_ths', 'final' => 'min_final_hashrate_ths'] as $metric => $threshold) {
                $value = $summaries['hashrate_ths'][$metric];
                if ($value === null) {
                    $incomplete = true;
                } elseif ($value < $policy['thresholds'][$threshold]) {
                    $hardwareFailure = true;
                    $last = $summarySamples[array_key_last($summarySamples)];
                    $source = ['sample_id' => $last['id'], 'component_id' => $bySample[$last['id']]['id'], 'path' => '$.hashrate_ths'];
                    if ($metric === 'average') {
                        $source += ['aggregation' => 'interval_average', 'sample_ids' => array_column($summarySamples, 'id')];
                    }
                    $faults[] = self::fault('hashrate_'.$metric.'_below_threshold', 'error', 'hashrate_ths', $source, false, 'performance', $value, $policy['thresholds'][$threshold]);
                }
            }
        }
        $outcome = match (true) {
            $evidenceLimitExceeded || ! $identityVerified || ! $configurationVerified => 'BLOCKED',
            $terminal || $startupFailed => 'FAIL',
            $timing['status'] === 'contaminated' => 'CONTAMINATED',
            $timing['status'] === 'startup_timeout' && $hardwareFailure => 'FAIL',
            $timing['status'] === 'startup_timeout' => 'BLOCKED',
            $final && ($incomplete || ! $coverage) => 'BLOCKED',
            $final && $hardwareFailure => 'FAIL',
            $final => 'PASS',
            default => null,
        };

        return ['evaluator_version' => self::VERSION, 'policy_version' => $policy['version'], 'outcome' => $outcome, 'terminal' => $terminal, 'eligible' => ! $incomplete && $identityVerified && $configurationVerified, 'coverage_proven' => $coverage, 'shares_progress' => $sharesProgress, 'summaries' => $summaries, 'faults' => $faults, 'input_sha256' => hash('sha256', CanonicalJson::encode([$policy, $timing, $samples, $components, $identityVerified, $configurationVerified, $final, $evidenceLimitExceeded, $evidenceMissing]))];
    }

    /** @param array<string, mixed> $source
     * @return array<string, mixed>
     */
    private static function fault(string $code, string $severity, string $component, array $source, bool $terminal, string $classification, mixed $observed = null, mixed $expected = null): array
    {
        $explanation = match ($code) {
            'unclassified_component_status' => 'A component reports a status outside the supported vocabulary.',
            'conflicting_activity' => 'A component reports contradictory activity and status evidence.',
            'identity_conflict' => 'The observation does not match the approved miner identity.',
            'configuration_unverified' => 'The saved configuration is missing approval or conflicts with readback.',
            'dead_board' => 'A required hashboard is inactive or missing.',
            'failed_chain' => 'An ASIC chain explicitly failed or reported no detected chips.',
            'dead_chip' => 'The detected chip count is below the profile tolerance.',
            'dead_fan' => 'A required fan failed or is below its minimum speed.',
            'unsafe_temperature' => 'A reported temperature exceeds the profile safety limit.',
            'no_start' => 'Fresh runtime evidence confirms mining did not start before the deadline.',
            'startup_deadline' => 'The bounded startup deadline was reached.',
            'runtime_interruption' => 'The saved interval contains an interruption or an evidence gap.',
            'performance_below_threshold' => 'A saved measurement is below its required performance threshold.',
            'hashrate_average_below_threshold' => 'Average hashrate is below the frozen minimum.',
            'hashrate_final_below_threshold' => 'Final hashrate is below the frozen minimum.',
            'shares_not_progressing' => 'Accepted shares did not increase or the counter reset.',
            'topology_conflict' => 'Reported boards do not match the frozen topology.',
            'vendor_fault_unclassified', 'vendor_error_unclassified' => 'Firmware reported a fault without an approved classification.',
            'evidence_limit_exceeded' => 'Evidence exceeds the supported row or byte limit.',
            'contradictory_runtime' => 'Mining and paused flags contradict each other.',
            'conflicting_evidence' => 'Saved observations are conflicting or incompatible.',
            default => 'Required evidence is missing or cannot be verified.',
        };

        return ['explanation' => $explanation, 'observed' => $observed, 'expected' => $expected, 'code' => $code, 'severity' => $severity, 'component' => $component, 'source' => $source, 'terminal' => $terminal, 'classification' => $classification];
    }
}
