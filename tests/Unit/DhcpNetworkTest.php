<?php

namespace Tests\Unit;

use App\Infrastructure\DhcpNetwork;
use PHPUnit\Framework\TestCase;

class DhcpNetworkTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/testbench-dhcp-'.bin2hex(random_bytes(8));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory.'/*') ?: [] as $path) {
            unlink($path);
        }
        rmdir($this->directory);
    }

    public function test_network_comes_from_the_leased_address_and_subnet_mask(): void
    {
        file_put_contents($this->directory.'/2', "ADDRESS=10.0.3.116\nNETMASK=255.255.252.0\n");
        $this->assertSame('10.0.0.0/22', (new DhcpNetwork)->scope($this->directory, 22));
        $this->assertSame('', (new DhcpNetwork)->scope($this->directory));
        foreach (['255.255.255.0' => '192.0.2.0/24', '255.255.255.128' => '192.0.2.128/25', '255.255.255.252' => '192.0.2.140/30'] as $mask => $expected) {
            file_put_contents($this->directory.'/2', "# Synthetic networkd lease\nADDRESS=192.0.2.143\nNETMASK=$mask\nROUTER=192.0.2.1\n");
            $this->assertSame($expected, (new DhcpNetwork)->scope($this->directory));
        }
    }

    public function test_missing_invalid_or_ambiguous_leases_require_manual_input(): void
    {
        $network = new DhcpNetwork;
        $this->assertSame('', $network->scope($this->directory.'/missing'));
        $this->assertSame('', $network->scope($this->directory));
        foreach (["ADDRESS=192.0.2.143\n", "ADDRESS=bad\nNETMASK=255.255.255.0\n", "ADDRESS=192.0.2.143\nNETMASK=255.0.255.0\n", "ADDRESS=192.0.2.143\nNETMASK=255.255.0.0\n", "ADDRESS=127.0.0.1\nNETMASK=255.255.255.0\n", "ADDRESS=169.254.1.2\nNETMASK=255.255.255.0\n", str_repeat('x', 4097)] as $lease) {
            file_put_contents($this->directory.'/2', $lease);
            $this->assertSame('', $network->scope($this->directory));
        }
        file_put_contents($this->directory.'/2', "ADDRESS=192.0.2.143\nNETMASK=255.255.255.0\n");
        file_put_contents($this->directory.'/3', "ADDRESS=198.51.100.2\nNETMASK=255.255.255.0\n");
        $this->assertSame('', $network->scope($this->directory));
        file_put_contents($this->directory.'/3', "ADDRESS=192.0.2.2\nNETMASK=255.255.255.0\n");
        $this->assertSame('192.0.2.0/24', $network->scope($this->directory));
    }

    public function test_addresses_extracts_unique_usable_ipv4_addresses_only(): void
    {
        $network = new DhcpNetwork;
        $this->assertSame([], $network->addresses($this->directory.'/missing'));

        file_put_contents($this->directory.'/2', "ADDRESS=192.0.2.143\nNETMASK=255.255.0.0\n");
        file_put_contents($this->directory.'/3', "ADDRESS=10.0.3.116\nNETMASK=255.255.255.0\n");
        file_put_contents($this->directory.'/4', "ADDRESS=169.254.1.2\nNETMASK=255.255.0.0\n");
        file_put_contents($this->directory.'/5', "ADDRESS=127.0.0.1\nNETMASK=255.0.0.0\n");
        file_put_contents($this->directory.'/6', "ADDRESS=10.0.3.116\nNETMASK=255.255.255.0\n");
        $this->assertSame(['10.0.3.116', '192.0.2.143'], $network->addresses($this->directory));
    }
}
