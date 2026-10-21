<?php

namespace Tests\Unit;

use App\Domain\ComponentEvidence;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ComponentEvidenceTest extends TestCase
{
    /** @return array<string, array{string, string, mixed}> */
    public static function goldenCases(): array
    {
        return [
            'healthy' => ['{"boards":[{"chain":0,"asic_count":108,"fan_rpm":[4000],"chip_temp_c":50,"pcb_temp_c":40}]}', 'observed_chips', 108],
            'dead board' => ['{"apiVersion":"synthetic-vnish-status-v1","minerStatus":{"boards":[{"boardId":1,"active":false}]}}', 'active', false],
            'failed chain' => ['{"apiVersion":"synthetic-vnish-startup-v1","minerStatus":{"chains":[{"chain":1,"asicCount":0,"status":"failed"}]}}', 'status', 'failed'],
            'dead chip' => ['{"apiVersion":"synthetic-vnish-status-v1","minerStatus":{"chains":[{"chainId":1,"chipCount":107}]}}', 'observed_chips', 107],
            'fan' => ['{"apiVersion":"synthetic-vnish-startup-v1","minerStatus":{"fans":[{"fan":0,"required":true,"rpm":0}]}}', 'rpm', 0],
            'overheat' => ['{"boards":[{"chain":0,"chip_temp_c":100}]}', 'temperature', 100],
            'paused' => ['{"mining":false,"paused":true,"identify_light":true}', 'paused', true],
        ];
    }

    #[DataProvider('goldenCases')]
    public function test_golden_cases_extract_facts_without_deciding_policy(string $json, string $field, mixed $value): void
    {
        $document = ComponentEvidence::parse($json, 1000, 1000, 45000);
        $facts = array_values(array_filter($document['facts'], fn ($fact) => $fact['field'] === $field && $fact['state'] === 'present'));
        $this->assertContains($value, array_column($facts, 'value'));
        $this->assertSame(hash('sha256', $json), $document['raw_sha256']);
        $this->assertSame(ComponentEvidence::PARSER, $document['parser_version']);
        $this->assertArrayNotHasKey('outcome', $document);
        $this->assertArrayNotHasKey('faults', $document);
        foreach ($facts as $fact) {
            $this->assertStringStartsWith('$.', $fact['path']);
            $this->assertSame(1000, $fact['source_at_ms']);
        }
    }

    public function test_malformed_unsupported_absent_and_stale_are_distinct_and_lights_are_separate(): void
    {
        $this->assertSame('malformed', ComponentEvidence::parse('{', 0, 0, 45000)['groups']['boards']);
        $this->assertSame('unsupported', ComponentEvidence::parse('{"apiVersion":"future"}', 0, 0, 45000)['groups']['boards']);
        $this->assertSame('absent', ComponentEvidence::parse('{}', 0, 0, 45000)['groups']['boards']);
        $stale = ComponentEvidence::parse('{"boards":[{"chain":0,"asic_count":0}],"identify_light":false}', 0, 45001, 45000);
        $this->assertSame('stale', $stale['facts'][0]['state']);
        $this->assertSame(false, $stale['location']['identify_light']['value']);
        $this->assertNotContains('identify_light', array_column($stale['facts'], 'field'));
        $unknownId = ComponentEvidence::parse('{"boards":[{"asic_count":108}]}', 0, 0, 45000);
        $this->assertSame('malformed', $unknownId['groups']['boards']);
        $this->assertContains('$.boards[0]:missing_component_id', $unknownId['warnings']);
    }

    public function test_existing_pinned_corpus_has_the_same_component_values(): void
    {
        foreach (['healthy-pass', 'dead-hashboard-startup', 'failed-asic-chain', 'dead-chip', 'dead-fan-startup'] as $name) {
            $fixture = json_decode(file_get_contents(__DIR__.'/../fixtures/s21/'.$name.'.json'), true);
            $raw = $fixture['replayInputs']['rawArtifacts'][0];
            $document = ComponentEvidence::parse(json_encode($raw['payload']), 0, 0, 45000);
            $this->assertNotEmpty($document['facts']);
            $this->assertEmpty($document['warnings']);
        }
    }

    public function test_unreadable_collections_location_states_and_captured_runtime_aliases(): void
    {
        $this->assertSame('unreadable', ComponentEvidence::parse('{"boards":null}', 0, 0, 45000)['groups']['boards']);
        $this->assertSame('malformed', ComponentEvidence::parse('{', 0, 0, 45000)['location']['identify_light']['state']);
        $this->assertSame('unsupported', ComponentEvidence::parse('{"apiVersion":"future"}', 0, 0, 45000)['location']['identify_light']['state']);
        $this->assertSame('malformed', ComponentEvidence::parse('{"apiVersion":"synthetic-vnish-status-v1","minerStatus":[]}', 0, 0, 45000)['groups']['boards']);
        $this->assertSame('absent', ComponentEvidence::parse('{"apiVersion":"synthetic-vnish-status-v1","minerStatus":{}}', 0, 0, 45000)['groups']['boards']);
        $document = ComponentEvidence::parse('{"apiVersion":"synthetic-vnish-status-v1","minerStatus":{"isMining":true,"isPaused":false}}', 0, 0, 45000);
        $runtime = array_column(array_filter($document['facts'], fn ($fact) => $fact['kind'] === 'runtime'), null, 'field');
        $this->assertSame(true, $runtime['mining']['value']);
        $this->assertSame(false, $runtime['paused']['value']);
        $fixture = json_decode(file_get_contents(__DIR__.'/../fixtures/s21/healthy-pass.json'), true);
        foreach ($fixture['replayInputs']['rawArtifacts'] as $artifact) {
            if (isset($artifact['payload']['minerStatus']['isMining'])) {
                $parsed = ComponentEvidence::parse(json_encode($artifact['payload']), 0, 0, 45000);
                $mining = array_values(array_filter($parsed['facts'], fn ($fact) => $fact['field'] === 'mining'))[0];
                $this->assertSame($artifact['payload']['minerStatus']['isMining'], $mining['value']);
                $this->assertSame('present', $mining['state']);
            }
        }
    }

    public function test_conflicting_aliases_have_no_selected_value_and_message_lists_are_malformed(): void
    {
        $parsed = ComponentEvidence::parse('{"mining":true,"isMining":false}', 0, 0, 45000);
        $mining = array_values(array_filter($parsed['facts'], fn ($fact) => $fact['field'] === 'mining'))[0];
        $this->assertSame('conflicting', $mining['state']);
        $this->assertNull($mining['value']);
        $this->assertSame('malformed', ComponentEvidence::parse('{"messages":[["fatal"]]}', 0, 0, 45000)['groups']['messages']);
        $this->assertSame('unsupported', ComponentEvidence::parse('{"apiVersion":null}', 0, 0, 45000)['groups']['boards']);
        $board = ComponentEvidence::parse('{"boards":[{"chain":0}]}', 0, 0, 45000)['facts'][0];
        $this->assertSame('board', $board['kind']);
    }

    public function test_runtime_group_preserves_absent_unreadable_and_conflicting_states(): void
    {
        $this->assertSame('absent', ComponentEvidence::parse('{}', 0, 0, 45000)['groups']['runtime']);
        $this->assertSame('absent', ComponentEvidence::parse('{}', 0, 50000, 45000)['groups']['runtime']);
        $this->assertSame('unreadable', ComponentEvidence::parse('{"mining":null}', 0, 0, 45000)['groups']['runtime']);
        $this->assertSame('conflicting', ComponentEvidence::parse('{"mining":true,"isMining":false}', 0, 0, 45000)['groups']['runtime']);
        $this->assertSame('present', ComponentEvidence::parse('{"paused":false}', 0, 0, 45000)['groups']['runtime']);
    }

    public function test_chip_counts_are_independent_of_unrelated_malformed_chain_fields(): void
    {
        foreach (['chains', 'boards'] as $group) {
            foreach (['status' => false, 'active' => 'malformed'] as $field => $value) {
                $json = json_encode([$group => [['chain' => 0, 'asicCount' => 108, $field => $value]]], JSON_THROW_ON_ERROR);
                $result = ComponentEvidence::parse($json, 0, 0, 45000);
                $this->assertSame('malformed', $result['groups']['chains']);
                $this->assertSame('present', $result['groups']['chips']);
                $count = array_values(array_filter($result['facts'], fn ($fact) => $fact['field'] === 'observed_chips'))[0];
                $this->assertSame('present', $count['state']);
                $this->assertSame(108, $count['value']);
            }
        }
    }

    public function test_sensor_measurements_are_independent_of_unrelated_board_errors(): void
    {
        foreach (['status' => false, 'active' => 'malformed'] as $field => $value) {
            $raw = json_encode(['boards' => [['chain' => 0, 'chip_temp_c' => 50, $field => $value]]], JSON_THROW_ON_ERROR);
            $result = ComponentEvidence::parse($raw, 0, 0, 45000);
            $this->assertSame('malformed', $result['groups']['boards']);
            $this->assertSame('present', $result['groups']['sensors']);
        }
    }

    public function test_sensor_identity_errors_are_scoped_to_reporting_boards(): void
    {
        foreach ([
            [[[]], 'malformed'],
            [[['chain' => null]], 'unreadable'],
            [[['chain' => 'bad']], 'malformed'],
            [[['chain' => 2, 'boardId' => 3]], 'conflicting'],
            [[['chain' => 2], ['chain' => 2]], 'conflicting'],
        ] as [$unrelatedBoards, $state]) {
            foreach (['chip_temp_c' => 50, 'pcb_temp_c' => 0] as $sensor => $value) {
                $boards = [...$unrelatedBoards, ['chain' => 1, $sensor => $value]];
                foreach ([$boards, array_reverse($boards)] as $orderedBoards) {
                    $result = ComponentEvidence::parse(json_encode(['boards' => $orderedBoards]), 0, 0, 45000);
                    $this->assertSame($state, $result['groups']['boards']);
                    $this->assertSame('present', $result['groups']['sensors']);
                    $reading = array_values(array_filter($result['facts'], fn ($fact) => $fact['field'] === 'temperature' && $fact['state'] === 'present'))[0];
                    $this->assertSame($value, $reading['value']);
                }
            }
        }
        foreach ([[], [4000]] as $fans) {
            $boards = [['chain' => 1, 'chip_temp_c' => 50, 'fan_rpm' => $fans], ['chain' => 1, 'boardId' => 2]];
            foreach ([$boards, array_reverse($boards)] as $orderedBoards) {
                $result = ComponentEvidence::parse(json_encode(['boards' => $orderedBoards]), 0, 0, 45000);
                $this->assertSame('conflicting', $result['groups']['sensors']);
                $this->assertSame('conflicting', $result['groups']['fans']);
            }
        }
    }

    public function test_chip_and_sensor_groups_remain_absent_without_measurements(): void
    {
        $parsed = ComponentEvidence::parse('{"boards":[{"boardId":1,"active":true}]}', 0, 0, 45000);
        $this->assertSame('absent', $parsed['groups']['chips']);
        $this->assertSame('absent', $parsed['groups']['sensors']);
        $parsed = ComponentEvidence::parse('{"boards":[{"boardId":1,"asic_count":0,"chip_temp_c":null}]}', 0, 0, 45000);
        $this->assertSame('present', $parsed['groups']['chips']);
        $this->assertSame('unreadable', $parsed['groups']['sensors']);
    }

    public function test_chip_identity_errors_are_scoped_to_components_reporting_counts(): void
    {
        foreach (['boards', 'chains'] as $group) {
            foreach ([[], ['chain' => null], ['chain' => 'bad'], ['chain' => 2, 'boardId' => 3]] as $unrelated) {
                foreach (['asic_count', 'asicCount', 'chipCount', 'expectedChipCount'] as $field) {
                    $items = [$unrelated, ['chain' => 1, $field => 0]];
                    foreach ([$items, array_reverse($items)] as $ordered) {
                        $parsed = ComponentEvidence::parse(json_encode([$group => $ordered]), 0, 0, 45000);
                        $this->assertSame('present', $parsed['groups']['chips']);
                        $counts = array_values(array_filter($parsed['facts'], fn ($fact) => $fact['field'] === ($field === 'expectedChipCount' ? 'expected_chips' : 'observed_chips') && $fact['state'] === 'present'));
                        $this->assertSame(0, $counts[0]['value']);
                    }
                }
            }
            foreach ([['chain' => 1], ['chain' => 1, 'boardId' => 2]] as $overlap) {
                $items = [['chain' => 1, 'asicCount' => 108], $overlap];
                foreach ([$items, array_reverse($items)] as $ordered) {
                    $parsed = ComponentEvidence::parse(json_encode([$group => $ordered]), 0, 0, 45000);
                    $this->assertSame('conflicting', $parsed['groups']['chips']);
                }
            }
        }
    }

    public function test_later_valid_fans_cannot_clear_malformed_collection_state(): void
    {
        foreach ([false, true] as $reverse) {
            $boards = [['boardId' => 0, 'fan_rpm' => 'broken'], ['boardId' => 1, 'fan_rpm' => [4000]]];
            $parsed = ComponentEvidence::parse(json_encode(['boards' => $reverse ? array_reverse($boards) : $boards]), 0, 0, 45000);
            $this->assertSame('malformed', $parsed['groups']['fans']);
            $this->assertNotEmpty($parsed['warnings']);
        }
    }

    public function test_identity_conflicts_survive_missing_ids_and_propagate_to_chains(): void
    {
        $entries = [['chain' => 0, 'asic_count' => 108], ['chain' => 0, 'asic_count' => 108], ['active' => true]];
        foreach ([$entries, array_reverse($entries)] as $boards) {
            $result = ComponentEvidence::parse(json_encode(['boards' => $boards]), 0, 0, 45000);
            $this->assertSame('conflicting', $result['groups']['boards']);
            $this->assertSame('conflicting', $result['groups']['chains']);
            $this->assertSame('conflicting', $result['groups']['chips']);
        }
    }

    public function test_null_nested_fans_and_invalid_rpm_keep_their_states(): void
    {
        $result = ComponentEvidence::parse('{"boards":[{"chain":0,"fan_rpm":null},{"chain":1,"fan_rpm":[4000]}]}', 0, 0, 45000);
        $this->assertSame('unreadable', $result['groups']['fans']);
        $result = ComponentEvidence::parse('{"boards":[{"chain":0,"fan_rpm":[100001]}]}', 0, 0, 45000);
        $this->assertSame('malformed', $result['groups']['fans']);
        $rpm = array_values(array_filter($result['facts'], fn ($fact) => $fact['field'] === 'rpm'))[0];
        $this->assertNull($rpm['value']);
        $this->assertSame('malformed', $rpm['state']);
    }

    public function test_json_node_types_limits_and_exact_warning_paths(): void
    {
        $result = ComponentEvidence::parse('{"boards":{"0":{"chain":0,"asic_count":108}}}', 0, 0, 45000);
        $this->assertSame('malformed', $result['groups']['boards']);
        $result = ComponentEvidence::parse(json_encode(['boards' => array_map(fn ($id) => ['chain' => $id], range(0, 16))]), 0, 0, 45000);
        $this->assertSame('malformed', $result['groups']['boards']);
        $result = ComponentEvidence::parse('{"boards":[{"asic_count":108}]}', 0, 0, 45000);
        $this->assertSame('malformed', $result['groups']['chips']);
        $result = ComponentEvidence::parse('{"boards":[{"chain":0,"fan_rpm":["bad"]}]}', 0, 0, 45000);
        $this->assertContains('$.boards[0].fan_rpm[0]:malformed', $result['warnings']);
    }

    public function test_empty_board_fan_collections_inherit_identity_errors(): void
    {
        foreach ([
            [[['fan_rpm' => []]], 'malformed'],
            [[['chain' => null, 'fan_rpm' => []]], 'unreadable'],
            [[['chain' => 'bad', 'fan_rpm' => []]], 'malformed'],
            [[['chain' => 0, 'boardId' => 1, 'fan_rpm' => []]], 'conflicting'],
            [[['chain' => 0, 'fan_rpm' => []], ['chain' => 0, 'fan_rpm' => []]], 'conflicting'],
        ] as [$boards, $state]) {
            foreach ([false, true] as $standalone) {
                $raw = ['boards' => $boards];
                if ($standalone) {
                    $raw['fans'] = [['fan' => 99, 'rpm' => 4000]];
                }
                $result = ComponentEvidence::parse(json_encode($raw), 0, 0, 45000);
                $this->assertSame($state, $result['groups']['fans']);
                $this->assertEmpty(array_filter($result['facts'], fn ($fact) => $fact['kind'] === 'fan' && str_starts_with($fact['component'], 'board/')));
            }
        }
        foreach ([['boards' => [['chain' => 0, 'fan_rpm' => []]]], ['boards' => [['chain' => 0, 'active' => 'bad', 'fan_rpm' => []]]], ['boards' => [[]], 'fans' => [['fan' => 99, 'rpm' => 4000]]]] as $raw) {
            $this->assertSame('present', ComponentEvidence::parse(json_encode($raw), 0, 0, 45000)['groups']['fans']);
        }
    }

    public function test_fan_identity_errors_are_scoped_to_reporting_boards(): void
    {
        foreach ([
            [[[]], 'malformed'],
            [[['chain' => null]], 'unreadable'],
            [[['chain' => 'bad']], 'malformed'],
            [[['chain' => 2, 'boardId' => 3]], 'conflicting'],
            [[['chain' => 2], ['chain' => 2]], 'conflicting'],
        ] as [$unrelatedBoards, $state]) {
            foreach ([[], [4000]] as $fans) {
                $boards = [...$unrelatedBoards, ['chain' => 1, 'fan_rpm' => $fans]];
                foreach ([$boards, array_reverse($boards)] as $orderedBoards) {
                    $result = ComponentEvidence::parse(json_encode(['boards' => $orderedBoards]), 0, 0, 45000);
                    $this->assertSame($state, $result['groups']['boards']);
                    $this->assertSame('present', $result['groups']['fans']);
                }
            }
        }
        foreach ([[], [4000]] as $fans) {
            $boards = [['chain' => 1], ['chain' => 1, 'fan_rpm' => $fans]];
            foreach ([$boards, array_reverse($boards)] as $orderedBoards) {
                $result = ComponentEvidence::parse(json_encode(['boards' => $orderedBoards]), 0, 0, 45000);
                $this->assertSame('conflicting', $result['groups']['fans']);
            }
        }
    }

    public function test_conflicting_alias_candidates_taint_overlapping_fan_reporters(): void
    {
        foreach ([['chain' => 1, 'boardId' => 2], ['chain' => 2, 'boardId' => 1], ['chainId' => 1, 'boardId' => 2], ['chain' => null, 'boardId' => 1]] as $ambiguous) {
            foreach ([[], [4000]] as $fans) {
                $boards = [['chain' => 1, 'fan_rpm' => $fans], $ambiguous];
                foreach ([$boards, array_reverse($boards)] as $orderedBoards) {
                    $result = ComponentEvidence::parse(json_encode(['boards' => $orderedBoards]), 0, 0, 45000);
                    $this->assertSame('conflicting', $result['groups']['fans']);
                    $ids = array_filter($result['facts'], fn ($fact) => $fact['field'] === 'id' && $fact['state'] === 'conflicting');
                    $this->assertCount(1, $ids);
                    $this->assertNull(array_values($ids)[0]['value']);
                    foreach (array_filter($result['facts'], fn ($fact) => $fact['kind'] === 'fan') as $fan) {
                        $this->assertSame('conflicting', $fan['state']);
                        $this->assertNull($fan['value']);
                    }
                }
            }
        }
    }

    public function test_unusable_board_identity_taints_derived_measurements(): void
    {
        foreach ([['asic_count' => 108, 'chip_temp_c' => 50, 'fan_rpm' => [4000]], ['chain' => 0, 'boardId' => 1, 'asic_count' => 108, 'chip_temp_c' => 50, 'fan_rpm' => [4000]]] as $board) {
            $expected = isset($board['chain']) ? 'conflicting' : 'malformed';
            $result = ComponentEvidence::parse(json_encode(['boards' => [$board]]), 0, 0, 45000);
            foreach (['boards', 'chains', 'chips', 'sensors', 'fans'] as $group) {
                $this->assertSame($expected, $result['groups'][$group], $group);
            }
        }
        $result = ComponentEvidence::parse('{"boards":[{"chain":0,"boardId":1}]}', 0, 0, 45000);
        $this->assertSame('absent', $result['groups']['sensors']);
        $this->assertSame('absent', $result['groups']['fans']);
    }

    public function test_message_field_failures_propagate_to_the_collection(): void
    {
        foreach (['[]' => 'malformed', 'null' => 'unreadable'] as $code => $expected) {
            $result = ComponentEvidence::parse('{"messages":[{"code":'.$code.',"text":"synthetic","level":"error","chain":0}]}', 0, 0, 45000);
            $this->assertSame($expected, $result['groups']['messages']);
        }
    }

    public function test_conflicting_and_out_of_order_samples_are_explicit_component_context(): void
    {
        foreach (['conflicting' => 'conflicting', 'out_of_order' => 'stale'] as $ordering => $expected) {
            $result = ComponentEvidence::parse('{"boards":[{"chain":0,"asic_count":108,"fan_rpm":[4000],"chip_temp_c":50}]}', 0, 0, 45000, $ordering);
            $this->assertSame($ordering, $result['ordering']);
            foreach (['boards', 'chains', 'chips', 'fans', 'sensors'] as $group) {
                $this->assertSame($expected, $result['groups'][$group]);
            }
            $this->assertSame(108, array_values(array_filter($result['facts'], fn ($fact) => $fact['field'] === 'observed_chips'))[0]['value']);
            $this->assertArrayNotHasKey('outcome', $result);
        }
    }

    public function test_supplied_malformed_board_facts_taint_the_collection(): void
    {
        $result = ComponentEvidence::parse('{"boards":[{"chain":0,"active":"yes"}]}', 0, 0, 45000);
        $this->assertSame('malformed', $result['groups']['boards']);
        $this->assertSame('malformed', $result['groups']['chains']);
        $this->assertSame('present', ComponentEvidence::parse('{"boards":[{"chain":0}]}', 0, 0, 45000)['groups']['boards']);
    }

    public function test_direct_fan_metadata_and_location_ordering_remain_unusable(): void
    {
        foreach (['"yes"' => 'malformed', 'null' => 'unreadable'] as $required => $expected) {
            $parsed = ComponentEvidence::parse('{"fans":[{"fan":0,"rpm":4000,"required":'.$required.'}]}', 0, 0, 45000);
            $this->assertSame($expected, $parsed['groups']['fans']);
        }
        foreach (['conflicting' => 'conflicting', 'out_of_order' => 'stale'] as $ordering => $expected) {
            $parsed = ComponentEvidence::parse('{"identify_light":false}', 0, 0, 45000, $ordering);
            $this->assertSame($expected, $parsed['location']['identify_light']['state']);
            $this->assertSame(false, $parsed['location']['identify_light']['value']);
            $this->assertNotEmpty($parsed['location']['warnings']);
            $this->assertSame('absent', ComponentEvidence::parse('{}', 0, 0, 45000, $ordering)['location']['identify_light']['state']);
        }
    }

    public function test_standalone_fan_identity_errors_taint_only_their_own_facts(): void
    {
        $reading = ['rpm' => 4000, 'required' => true, 'status' => 'running'];
        foreach ([
            [[$reading], 'malformed'],
            [[['fan' => null] + $reading], 'unreadable'],
            [[['fan' => 'bad'] + $reading], 'malformed'],
            [[['fan' => 0] + $reading, ['fan' => 0, 'rpm' => 0, 'required' => false, 'status' => 'failed']], 'conflicting'],
        ] as [$fans, $state]) {
            foreach ([$fans, array_reverse($fans)] as $ordered) {
                foreach ([false, true] as $wrapped) {
                    $data = ['fans' => [...$ordered, ['fan' => 99, 'rpm' => 0, 'required' => false, 'status' => 'running']]];
                    $raw = $wrapped ? ['apiVersion' => 'synthetic-miner-status-v1', 'minerStatus' => $data] : $data;
                    $result = ComponentEvidence::parse(json_encode($raw), 1000, 1000, 45000);
                    $this->assertSame($state, $result['groups']['fans']);
                    $facts = array_filter($result['facts'], fn ($fact) => $fact['kind'] === 'fan' && $fact['component'] !== 'fan/99' && $fact['field'] !== 'id');
                    $this->assertNotEmpty($facts);
                    foreach ($facts as $fact) {
                        $this->assertSame($state, $fact['state']);
                        $this->assertNull($fact['value']);
                        $this->assertSame(1000, $fact['source_at_ms']);
                        $this->assertContains($fact['path'].':'.$state, $result['warnings']);
                    }
                    $valid = array_column(array_filter($result['facts'], fn ($fact) => $fact['component'] === 'fan/99'), null, 'field');
                    $this->assertSame(0, $valid['rpm']['value']);
                    $this->assertSame(false, $valid['required']['value']);
                    $this->assertSame('present', $valid['rpm']['state']);
                    $this->assertSame('present', $valid['required']['state']);
                    $this->assertArrayNotHasKey('outcome', $result);
                }
            }
        }
        $empty = ComponentEvidence::parse('{"fans":[{}]}', 0, 0, 45000);
        $this->assertSame('malformed', $empty['groups']['fans']);
        foreach ($empty['facts'] as $fact) {
            $this->assertSame('absent', $fact['state']);
            $this->assertNull($fact['value']);
        }
    }

    public function test_unversioned_envelopes_and_cross_chain_measurements_fail_closed(): void
    {
        $result = ComponentEvidence::parse('{"minerStatus":{"boards":[{"boardId":1,"active":false}]}}', 0, 0, 45000);
        $this->assertSame('malformed', $result['groups']['boards']);
        $this->assertContains('malformed_payload', $result['warnings']);
        $result = ComponentEvidence::parse('{"boards":[{"chain":0,"asic_count":108}],"chains":[{"chain":0,"asicCount":0}]}', 0, 0, 45000);
        $this->assertSame('conflicting', $result['groups']['chains']);
        $this->assertSame('conflicting', $result['groups']['chips']);
        $counts = array_values(array_filter($result['facts'], fn ($fact) => $fact['field'] === 'observed_chips'));
        $this->assertSame([108, 0], array_column($counts, 'value'));
        $this->assertSame(['conflicting', 'conflicting'], array_column($counts, 'state'));
    }

    public function test_invalid_ordering_and_board_chain_conflicts_taint_board_state(): void
    {
        $result = ComponentEvidence::parse('{"boards":[{"chain":0,"active":true}]}', 0, 0, 45000, 'unexpected');
        $this->assertSame('malformed', $result['groups']['boards']);
        $result = ComponentEvidence::parse('{"boards":[{"chain":0,"active":true}],"chains":[{"chain":0,"active":false}]}', 0, 0, 45000);
        $this->assertSame('conflicting', $result['groups']['boards']);
        $this->assertSame('conflicting', $result['groups']['chains']);
    }
}
