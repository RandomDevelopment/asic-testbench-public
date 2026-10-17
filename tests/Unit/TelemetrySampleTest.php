<?php

namespace Tests\Unit;

use App\Domain\TelemetrySample;
use PHPUnit\Framework\TestCase;

class TelemetrySampleTest extends TestCase
{
    public function test_false_zero_and_missing_keep_their_value_states_and_paths(): void
    {
        $sample = TelemetrySample::parse('{"mining":false,"paused":true,"hashrate_ths":0,"power_w":null,"boards":[],"shares":{"accepted":0,"rejected":0}}');
        $this->assertSame(false, $sample['fields']['mining']['value']);
        $this->assertSame(0, $sample['fields']['hashrate_ths']['value']);
        $this->assertSame('present', $sample['fields']['hashrate_ths']['state']);
        $this->assertSame('unreadable', $sample['fields']['power_w']['state']);
        $this->assertSame('absent', $sample['fields']['temperature_c']['state']);
        $this->assertSame('TH/s', $sample['fields']['hashrate_ths']['unit']);
        $this->assertSame('$.hashrate_ths', $sample['fields']['hashrate_ths']['path']);
        $this->assertFalse($sample['complete']);
    }

    public function test_json_objects_cannot_become_present_empty_collections(): void
    {
        foreach (['boards', 'pools', 'faults', 'messages'] as $field) {
            $sample = TelemetrySample::parse('{"'.$field.'":{}}');
            $this->assertSame('malformed', $sample['fields'][$field]['state']);
            $this->assertNull($sample['fields'][$field]['value']);
            $sample = TelemetrySample::parse('{"'.$field.'":[]}');
            $this->assertSame('present', $sample['fields'][$field]['state']);
            $this->assertSame([], $sample['fields'][$field]['value']);
        }
    }

    public function test_duplicate_json_members_are_malformed_in_every_object_scope(): void
    {
        foreach (['{"mining":false,"mining":true}', '{"mining":false,"\\u006dining":true}', '{"boards":[{"chain":0,"chain":1}]}'] as $json) {
            $sample = TelemetrySample::parse($json);
            $this->assertContains('malformed_payload', $sample['warnings']);
            $this->assertSame('malformed', $sample['fields']['mining']['state']);
        }
        $sample = TelemetrySample::parse('{"mining":true,"boards":[{"chain":0},{"chain":1}]}');
        $this->assertSame('present', $sample['fields']['mining']['state']);
        $this->assertSame('present', $sample['fields']['boards']['state']);
    }

    public function test_malformed_and_partial_payloads_are_saved_as_incomplete_facts(): void
    {
        foreach (['{', '[]', '{"boards":"bad","mining":"false","hashrate_ths":-1}'] as $json) {
            $sample = TelemetrySample::parse($json);
            $this->assertFalse($sample['complete']);
            $this->assertNotEmpty($sample['warnings']);
            $this->assertArrayNotHasKey('outcome', $sample);
        }
    }
}
