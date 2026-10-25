<?php

namespace Tests\Unit;

use App\Domain\NetworkReadiness;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class NetworkReadinessTest extends TestCase
{
    /** @return array<string, mixed> */
    private function snapshot(): array
    {
        return ['schema_version' => 1, 'platform' => 'virtualbox', 'attachment' => 'bridged', 'dns_ready' => true,
            'interfaces' => [['name' => 'eth0', 'address' => '192.0.2.2', 'prefix' => 24, 'link_up' => true]],
            'routes' => [['network' => '0.0.0.0/0', 'gateway' => '192.0.2.1', 'interface' => 'eth0']],
            'container_networks' => ['198.51.100.0/24'], 'miner_ranges' => ['192.0.2.16/28']];
    }

    public function test_snapshot_classifies_likely_lan_without_granting_contact_authority(): void
    {
        $result = NetworkReadiness::classify($this->snapshot());
        $this->assertSame('likely_lan', $result['classification']);
        $this->assertFalse($result['contact_authorized']);
        $this->assertNotEmpty($result['guidance']);
        $this->assertStringNotContainsString('192.0.2', json_encode($result, JSON_THROW_ON_ERROR));
    }

    public function test_nat_disconnection_overlap_routing_and_ambiguity_remain_distinct(): void
    {
        foreach (['nat' => 'nat_only', 'unknown' => 'ambiguous', 'disconnected' => 'disconnected'] as $attachment => $expected) {
            $snapshot = $this->snapshot();
            $snapshot['attachment'] = $attachment;
            $this->assertSame($expected, NetworkReadiness::classify($snapshot)['classification']);
        }
        $snapshot = $this->snapshot();
        $snapshot['interfaces'][0]['link_up'] = false;
        $this->assertSame('disconnected', NetworkReadiness::classify($snapshot)['classification']);
        $snapshot = $this->snapshot();
        $snapshot['container_networks'] = ['192.0.2.0/24'];
        $this->assertSame('overlap', NetworkReadiness::classify($snapshot)['classification']);
        $snapshot = $this->snapshot();
        $snapshot['miner_ranges'] = ['203.0.113.16/28'];
        $this->assertSame('routed', NetworkReadiness::classify($snapshot)['classification']);
        $snapshot['routes'] = [];
        $this->assertSame('ambiguous', NetworkReadiness::classify($snapshot)['classification']);
    }

    public function test_partial_routes_missing_dns_and_multiple_interfaces_do_not_claim_readiness(): void
    {
        $snapshot = $this->snapshot();
        $snapshot['dns_ready'] = false;
        $this->assertSame('ambiguous', NetworkReadiness::classify($snapshot)['classification']);
        $snapshot = $this->snapshot();
        $snapshot['interfaces'][] = ['name' => 'eth1', 'address' => '192.0.2.3', 'prefix' => 24, 'link_up' => true];
        $this->assertSame('ambiguous', NetworkReadiness::classify($snapshot)['classification']);
        $snapshot = $this->snapshot();
        $snapshot['miner_ranges'][] = '203.0.113.16/28';
        $snapshot['routes'] = [];
        $this->assertSame('ambiguous', NetworkReadiness::classify($snapshot)['classification']);
    }

    public function test_snapshot_rejects_unknown_fields_invalid_addresses_and_scalar_coercion(): void
    {
        foreach (['schema_version' => true, 'interfaces' => 'eth0', 'dns_ready' => 1, 'platform' => 'untrusted', 'password' => 'never-echo'] as $key => $value) {
            $snapshot = $this->snapshot();
            $snapshot[$key] = $value;
            try {
                NetworkReadiness::classify($snapshot);
                $this->fail('Malformed snapshot was accepted.');
            } catch (InvalidArgumentException $failure) {
                $this->assertSame('invalid_network_snapshot', $failure->getMessage());
            }
        }
        $snapshot = $this->snapshot();
        $snapshot['interfaces'][0]['address'] = '127.0.0.999';
        $this->expectException(InvalidArgumentException::class);
        NetworkReadiness::classify($snapshot);
    }
}
