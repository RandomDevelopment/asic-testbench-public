<?php

namespace Tests\Unit;

use App\Domain\DestinationAdmission;
use App\Domain\DestinationDenied;
use App\Domain\DestinationPolicy;
use App\Domain\DestinationPurpose;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

class DestinationPolicyTest extends TestCase
{
    public function test_appliance_uses_the_shared_policy_for_print_grants_and_github_peer_checks(): void
    {
        $command = [PHP_BINARY, dirname(__DIR__, 2).'/scripts/appliance/destination-admission.php'];
        $run = static function (array $input) use ($command): Process {
            $process = new Process($command, input: json_encode($input, JSON_THROW_ON_ERROR));
            $process->run();

            return $process;
        };
        $printing = $run(['purpose' => 'printing', 'queues' => [
            'Allowed' => 'ipps://192.168.20.10:631/ipp/print', 'Management' => 'ipp://192.168.20.1:631/ipp/print',
            'Loopback' => 'ipp://127.0.0.1:631/ipp/print', 'Metadata' => 'ipp://169.254.169.254:631/ipp/print',
            'Multicast' => 'ipp://224.0.0.1:631/ipp/print', 'Database' => 'ipp://192.168.20.10:3306/ipp/print',
            'ContainerControl' => 'ipp://192.168.20.10:2375/ipp/print',
        ], 'denied_networks' => ['192.168.20.1/32'], 'denied_hosts' => []]);
        self::assertSame(0, $printing->getExitCode());
        self::assertSame("30000 1048576 Allowed ipps://192.168.20.10:631/ipp/print\n", $printing->getOutput());

        $asset = ['purpose' => 'artifact_acquisition', 'uri' => 'https://release-assets.githubusercontent.com:443/',
            'addresses' => ['185.199.108.133'], 'deadline_ms' => intdiv(hrtime(true), 1000000) + 10000];
        $allowed = $run($asset + ['peer' => ['185.199.108.133', 443]]);
        self::assertSame(0, $allowed->getExitCode());
        self::assertSame(1073872896, json_decode($allowed->getOutput(), true, flags: JSON_THROW_ON_ERROR)['max_response_bytes']);
        foreach ([['peer' => ['185.199.109.133', 443]], ['addresses' => ['185.199.108.133', '127.0.0.1']],
            ['purpose' => 'update_metadata'], ['purpose' => 'miner_mutation']] as $changes) {
            $denied = $run($changes + $asset);
            self::assertSame(1, $denied->getExitCode());
            self::assertSame('', $denied->getOutput());
            self::assertSame('', $denied->getErrorOutput());
        }
    }

    private array $connections = [];

    private array $requests = [];

    private int $credentialReads = 0;

    private int $closedConnections = 0;

    private function rule(DestinationPurpose $purpose = DestinationPurpose::MinerRead, array $changes = []): array
    {
        return array_replace([
            'purpose' => $purpose, 'host' => null, 'networks' => ['192.168.40.0/24'],
            'scheme' => 'http', 'port' => 80, 'timeout_ms' => 1000, 'max_response_bytes' => 8,
        ], $changes);
    }

    private function policy(): DestinationPolicy
    {
        return new DestinationPolicy([
            $this->rule(),
            $this->rule(DestinationPurpose::MinerMutation, ['host' => '192.168.40.20']),
            $this->rule(DestinationPurpose::ArtifactAcquisition, ['host' => 'artifacts.example.invalid', 'networks' => ['203.0.113.0/24'], 'scheme' => 'https', 'port' => 443]),
            $this->rule(DestinationPurpose::UpdateMetadata, ['host' => 'updates.example.invalid', 'networks' => ['198.51.100.0/24'], 'scheme' => 'https', 'port' => 443]),
            $this->rule(DestinationPurpose::Printing, ['host' => 'printer.example.invalid', 'scheme' => 'ipps', 'port' => 631]),
        ], ['192.168.40.1/32', '192.168.40.128/25', '172.18.0.0/16'], ['admin.example.invalid']);
    }

    /** A fake adapter conformance example. No resolver or transport here opens a socket. */
    private function exchange(
        DestinationPolicy $policy,
        DestinationPurpose|string $purpose,
        string $uri,
        array $answers,
        ?string $peer = null,
        int $peerPort = 80,
        ?string $proxy = null,
        int $resolvedAt = 0,
        int $connectedAt = 0,
        int $status = 200,
        array $chunks = ['ok'],
        int $receivedAt = 0,
        ?string $failureAt = null,
    ): DestinationAdmission {
        $opened = false;
        try {
            $resolve = function () use ($answers, $failureAt, $uri) {
                if ($failureAt === 'resolve') {
                    throw new RuntimeException($uri.' synthetic-credential');
                }

                return $answers;
            };
            $admission = $policy->admit($purpose, $uri, $resolve(), 0, 1000, $proxy);
            $admission->remainingMs($resolvedAt);
            $connect = function () use ($admission, $peer, $peerPort, $connectedAt, $failureAt, $uri, &$opened) {
                $this->connections[] = [$admission->addresses[0], $admission->port];
                $opened = true;
                if ($failureAt === 'connect') {
                    throw new RuntimeException($uri.' synthetic-credential');
                }
                $admission->assertPeer($peer ?? $admission->addresses[0], $peerPort, $connectedAt);
            };
            $connect();
            $credentials = function () use ($admission) {
                $this->credentialReads++;

                return implode(':', ['synthetic-credential', $admission->purpose->value, $admission->scheme, $admission->host, $admission->port]);
            };
            $this->requests[] = [$admission->host, $admission->purpose, $credentials()];
            if ($failureAt === 'send') {
                throw new RuntimeException($uri.' synthetic-credential');
            }
            $bytes = 0;
            $admission->assertResponse($status, $bytes, $receivedAt);
            foreach ($chunks as $chunk) {
                $bytes += strlen($chunk);
                $admission->assertResponse($status, $bytes, $receivedAt);
            }

            return $admission;
        } catch (Throwable) {
            throw new DestinationDenied;
        } finally {
            if ($opened) {
                $this->closedConnections++;
            }
        }
    }

    public function test_all_typed_purposes_require_their_own_rule(): void
    {
        foreach ([
            [DestinationPurpose::MinerRead, 'http://192.168.40.20:80/', ['192.168.40.20'], 80],
            [DestinationPurpose::MinerMutation, 'http://192.168.40.20:80/', ['192.168.40.20'], 80],
            [DestinationPurpose::Printing, 'ipps://printer.example.invalid:631/printers/report', ['192.168.40.30'], 631],
            [DestinationPurpose::ArtifactAcquisition, 'https://artifacts.example.invalid:443/image', ['203.0.113.10'], 443],
            [DestinationPurpose::UpdateMetadata, 'https://updates.example.invalid:443/release', ['198.51.100.10'], 443],
        ] as [$purpose, $uri, $addresses, $port]) {
            $result = $this->exchange($this->policy(), $purpose, $uri, $addresses, peerPort: $port);
            $this->assertSame($purpose, $result->purpose);
            $this->assertSame($addresses, $result->addresses);
        }
        $this->assertCount(5, $this->requests);
        $this->assertSame(5, $this->credentialReads);
        $this->assertCount(5, array_unique(array_column($this->requests, 2)));
        $this->assertSame(5, $this->closedConnections);
    }

    #[DataProvider('rejectedRequests')]
    public function test_rejection_never_connects_or_retrieves_credentials(string $purpose, string $uri, array $answers): void
    {
        try {
            $this->exchange($this->policy(), $purpose, $uri, $answers);
            $this->fail('Destination reached the fake transport.');
        } catch (DestinationDenied $failure) {
            $this->assertSame('destination_denied', $failure->getMessage());
            $this->assertNull($failure->getPrevious());
            $this->assertSame([], $this->connections);
            $this->assertSame([], $this->requests);
            $this->assertSame(0, $this->credentialReads);
        }
    }

    public static function rejectedRequests(): array
    {
        $read = DestinationPurpose::MinerRead->value;
        $artifact = DestinationPurpose::ArtifactAcquisition->value;

        return [
            'unsupported purpose' => ['shell', 'http://192.168.40.20:80/', ['192.168.40.20']],
            'unconfigured private range' => [$read, 'http://10.40.0.20:80/', ['10.40.0.20']],
            'loopback' => [$read, 'http://127.0.0.1:80/', ['127.0.0.1']],
            'metadata' => [$read, 'http://169.254.169.254:80/', ['169.254.169.254']],
            'multicast' => [$read, 'http://224.0.0.1:80/', ['224.0.0.1']],
            'management host' => [$read, 'http://192.168.40.1:80/', ['192.168.40.1']],
            'management range' => [$read, 'http://192.168.40.130:80/', ['192.168.40.130']],
            'container gateway' => [$read, 'http://172.18.0.1:80/', ['172.18.0.1']],
            'container control' => [$read, 'http://192.168.40.20:2375/', ['192.168.40.20']],
            'database' => [$read, 'tcp://192.168.40.20:3306/', ['192.168.40.20']],
            'unconfigured port' => [$read, 'http://192.168.40.20:8080/', ['192.168.40.20']],
            'unconfigured scheme' => [$read, 'https://192.168.40.20:80/', ['192.168.40.20']],
            'unsupported scheme' => [$read, 'file://192.168.40.20:80/', ['192.168.40.20']],
            'mutation not an exact target' => ['miner_mutation', 'http://192.168.40.21:80/', ['192.168.40.21']],
            'acquisition is not control' => [$artifact, 'http://192.168.40.20:80/', ['192.168.40.20']],
            'artifact is not update' => ['update_metadata', 'https://artifacts.example.invalid:443/image', ['203.0.113.10']],
            'wrong hostname on admitted network' => [$artifact, 'https://other.example.invalid:443/image', ['203.0.113.10']],
            'hostname suffix lookalike' => [$artifact, 'https://artifacts.example.invalid.attacker.invalid:443/image', ['203.0.113.10']],
            'DNS outside network' => [$artifact, 'https://artifacts.example.invalid:443/image', ['198.51.100.10']],
            'mixed approved and metadata DNS' => [$artifact, 'https://artifacts.example.invalid:443/image', ['203.0.113.10', '169.254.169.254']],
            'mixed metadata and approved DNS' => [$artifact, 'https://artifacts.example.invalid:443/image', ['169.254.169.254', '203.0.113.10']],
            'mixed approved and unconfigured DNS' => [$artifact, 'https://artifacts.example.invalid:443/image', ['203.0.113.10', '198.51.100.10']],
            'mixed IPv4 and IPv6 loopback' => [$artifact, 'https://artifacts.example.invalid:443/image', ['203.0.113.10', '::1']],
            'empty DNS' => [$artifact, 'https://artifacts.example.invalid:443/image', []],
            'malformed DNS' => [$artifact, 'https://artifacts.example.invalid:443/image', ['not-an-address']],
            'non-list DNS' => [$artifact, 'https://artifacts.example.invalid:443/image', ['ip' => '203.0.113.10']],
            'non-string DNS' => [$artifact, 'https://artifacts.example.invalid:443/image', [123]],
            'too many DNS answers' => [$artifact, 'https://artifacts.example.invalid:443/image', array_fill(0, 17, '203.0.113.10')],
            'literal substitution' => [$read, 'http://192.168.40.20:80/', ['192.168.40.21']],
            'userinfo' => [$read, 'http://user:synthetic-secret@192.168.40.20:80/', ['192.168.40.20']],
            'query credentials' => [$read, 'http://192.168.40.20:80/?token=synthetic-secret', ['192.168.40.20']],
            'fragment' => [$read, 'http://192.168.40.20:80/#secret', ['192.168.40.20']],
            'missing explicit port' => [$read, 'http://192.168.40.20/', ['192.168.40.20']],
            'leading zero port' => [$read, 'http://192.168.40.20:080/', ['192.168.40.20']],
            'out of range port' => [$read, 'http://192.168.40.20:65536/', ['192.168.40.20']],
            'backslash confusion' => [$read, 'http://192.168.40.20:80/\\@127.0.0.1', ['192.168.40.20']],
            'CRLF' => [$read, "http://192.168.40.20:80/\r\nsecret", ['192.168.40.20']],
            'encoded host' => [$read, 'http://%31%32%37.0.0.1:80/', ['192.168.40.20']],
            'IPv6 zone' => [$read, 'http://[fe80::1%25eth0]:80/', ['fe80::1']],
            'alternate numeric IP' => [$read, 'http://2130706433:80/', ['192.168.40.20']],
            'octal IP' => [$read, 'http://0300.0250.0050.0024:80/', ['192.168.40.20']],
            'hex IP' => [$read, 'http://0xc0.0xa8.0x28.0x14:80/', ['192.168.40.20']],
            'trailing dot' => [$artifact, 'https://artifacts.example.invalid.:443/image', ['203.0.113.10']],
            'internationalized host' => [$artifact, 'https://artifácts.example.invalid:443/image', ['203.0.113.10']],
        ];
    }

    public function test_default_policy_denies_every_purpose(): void
    {
        foreach (DestinationPurpose::cases() as $purpose) {
            try {
                $this->exchange(new DestinationPolicy, $purpose, 'http://192.168.40.20:80/', ['192.168.40.20']);
                $this->fail('An empty policy admitted a destination.');
            } catch (DestinationDenied) {
                $this->assertSame([], $this->connections);
                $this->assertSame(0, $this->credentialReads);
            }
        }
    }

    public function test_private_miner_addresses_ipv6_and_raw_api_ports_require_explicit_admission(): void
    {
        foreach ([['10.40.0.20', '10.40.0.0/24'], ['172.20.0.20', '172.20.0.0/24'], ['192.168.40.20', '192.168.40.0/24'], ['fd12::20', 'fd12::/64']] as [$ip, $network]) {
            $policy = new DestinationPolicy([$this->rule(changes: ['networks' => [$network], 'scheme' => 'tcp', 'port' => 4028])]);
            $host = str_contains($ip, ':') ? '['.$ip.']' : $ip;
            $result = $this->exchange($policy, 'miner_read', 'tcp://'.$host.':4028/', [$ip], peerPort: 4028);
            $this->assertSame([$ip], $result->addresses);
        }
    }

    public function test_intrinsic_denials_override_even_explicit_host_and_network_rules(): void
    {
        foreach (['0.0.0.0', '127.1.2.3', '169.254.1.1', '100.100.100.200', '168.63.129.16', '224.0.0.1', '255.255.255.255', '::', '::1', 'fe80::1', 'ff02::1', '::ffff:192.168.40.20', '64:ff9b::a00:1', '2002:a00:1::', '2001::1', 'fd00:ec2::254', 'fd20:ce::254'] as $ip) {
            $network = $ip.(str_contains($ip, ':') ? '/128' : '/32');
            $host = str_contains($ip, ':') ? '['.$ip.']' : $ip;
            $policy = new DestinationPolicy([$this->rule(changes: ['host' => $ip, 'networks' => [$network]])]);
            try {
                $this->exchange($policy, 'miner_read', 'http://'.$host.':80/', [$ip]);
                $this->fail('An intrinsic address denial was overridden.');
            } catch (DestinationDenied) {
                $this->assertSame([], $this->connections);
                $this->assertSame(0, $this->credentialReads);
            }
        }
    }

    public function test_ipv6_metadata_cannot_use_private_exceptions_or_mixed_dns_in_either_order(): void
    {
        $policy = new DestinationPolicy([
            $this->rule(changes: ['networks' => ['fd00::/8']]),
            $this->rule(changes: ['host' => 'miner.example.invalid', 'networks' => ['fd00::/8']]),
        ]);
        foreach (['fd00:ec2::254', 'fd20:ce::254'] as $metadata) {
            foreach ([
                ['http://['.$metadata.']:80/', [$metadata]],
                ['http://miner.example.invalid:80/', ['fd12::20', $metadata]],
                ['http://miner.example.invalid:80/', [$metadata, 'fd12::20']],
            ] as [$uri, $addresses]) {
                try {
                    $this->exchange($policy, 'miner_read', $uri, $addresses);
                    $this->fail('IPv6 metadata reached the fake transport.');
                } catch (DestinationDenied) {
                    $this->assertSame([], $this->connections);
                    $this->assertSame(0, $this->credentialReads);
                }
            }
        }
        foreach (['fd00:ec2::253', 'fd20:ce::253'] as $approved) {
            $result = $this->exchange($policy, 'miner_read', 'http://['.$approved.']:80/', [$approved]);
            $this->assertSame([$approved], $result->addresses);
        }
    }

    public function test_denied_hostnames_override_explicit_rules(): void
    {
        foreach (['localhost', 'miner.localhost', 'metadata.google.internal', 'host.docker.internal', 'mariadb', 'admin.example.invalid'] as $host) {
            $policy = new DestinationPolicy([$this->rule(changes: ['host' => $host])], deniedHosts: ['admin.example.invalid']);
            try {
                $this->exchange($policy, 'miner_read', 'http://'.$host.':80/', ['192.168.40.20']);
                $this->fail('A denied host reached transport.');
            } catch (DestinationDenied) {
                $this->assertSame([], $this->connections);
            }
        }
    }

    public function test_acquisition_and_updates_cannot_use_private_addresses_even_if_configured(): void
    {
        foreach ([DestinationPurpose::ArtifactAcquisition, DestinationPurpose::UpdateMetadata] as $purpose) {
            foreach ([['10.40.0.20', '10.40.0.0/24'], ['fd12::20', 'fd12::/64']] as [$ip, $network]) {
                $policy = new DestinationPolicy([$this->rule($purpose, ['host' => 'source.example.invalid', 'networks' => [$network], 'scheme' => 'https', 'port' => 443])]);
                try {
                    $this->exchange($policy, $purpose, 'https://source.example.invalid:443/', [$ip], peerPort: 443);
                    $this->fail('An acquisition destination used a control network.');
                } catch (DestinationDenied) {
                    $this->assertSame([], $this->connections);
                }
            }
        }
    }

    public function test_one_rule_must_admit_the_entire_dns_set_without_combining_grants(): void
    {
        $rules = [];
        foreach (['203.0.113.10/32', '203.0.113.11/32'] as $network) {
            $rules[] = $this->rule(DestinationPurpose::ArtifactAcquisition, ['host' => 'source.example.invalid', 'networks' => [$network], 'scheme' => 'https', 'port' => 443]);
        }
        $this->expectException(DestinationDenied::class);
        $this->exchange(new DestinationPolicy($rules), 'artifact_acquisition', 'https://source.example.invalid:443/', ['203.0.113.10', '203.0.113.11'], peerPort: 443);
    }

    public function test_approved_mixed_a_and_aaaa_answers_are_canonicalized_and_deduplicated(): void
    {
        $policy = new DestinationPolicy([$this->rule(DestinationPurpose::ArtifactAcquisition, [
            'host' => 'source.example.invalid', 'networks' => ['203.0.113.0/24', '2001:db8::/32'], 'scheme' => 'https', 'port' => 443,
        ])]);
        $result = $this->exchange($policy, 'artifact_acquisition', 'https://SOURCE.EXAMPLE.INVALID:443/image',
            ['203.0.113.10', '2001:DB8:0:0::10', '203.0.113.10'], peer: '2001:db8::10', peerPort: 443);
        $this->assertSame(['203.0.113.10', '2001:db8::10'], $result->addresses);
        $this->assertSame('source.example.invalid', $result->host);
    }

    public function test_scheme_and_port_cannot_be_assembled_from_different_rules(): void
    {
        $policy = new DestinationPolicy([$this->rule(), $this->rule(changes: ['scheme' => 'https', 'port' => 443])]);
        $this->expectException(DestinationDenied::class);
        $this->exchange($policy, 'miner_read', 'http://192.168.40.20:443/', ['192.168.40.20'], peerPort: 443);
    }

    public function test_dns_changes_require_new_admission_and_peers_are_pinned_before_credentials(): void
    {
        $policy = $this->policy();
        $uri = 'https://artifacts.example.invalid:443/image';
        $old = $this->exchange($policy, 'artifact_acquisition', $uri, ['203.0.113.10', '203.0.113.11'], peer: '203.0.113.11', peerPort: 443);
        $new = $this->exchange($policy, 'artifact_acquisition', $uri, ['203.0.113.12'], peerPort: 443);
        $this->assertSame(['203.0.113.10', '203.0.113.11'], $old->addresses);
        $this->assertSame(['203.0.113.12'], $new->addresses);
        foreach (['203.0.113.12', '169.254.169.254', '127.0.0.1'] as $changedPeer) {
            try {
                $this->exchange($policy, 'artifact_acquisition', $uri, $old->addresses, peer: $changedPeer, peerPort: 443);
                $this->fail('A peer outside the pinned snapshot received credentials.');
            } catch (DestinationDenied) {
                $this->assertCount(2, $this->requests);
                $this->assertSame(2, $this->credentialReads);
            }
        }
        try {
            $this->exchange($policy, 'artifact_acquisition', $uri, ['169.254.169.254'], peerPort: 443);
            $this->fail('A rebound DNS result reached connect.');
        } catch (DestinationDenied) {
            $this->assertCount(5, $this->connections);
            $this->assertSame(2, $this->credentialReads);
        }
    }

    public function test_peer_port_and_connect_deadline_are_checked_before_credentials(): void
    {
        foreach ([[81, 0], [80, 1000], [80, -1]] as [$port, $now]) {
            try {
                $this->exchange($this->policy(), 'miner_read', 'http://192.168.40.20:80/', ['192.168.40.20'], peerPort: $port, connectedAt: $now);
                $this->fail('An invalid peer or deadline received credentials.');
            } catch (DestinationDenied) {
                $this->assertSame([], $this->requests);
                $this->assertSame(0, $this->credentialReads);
            }
        }
    }

    public function test_proxy_settings_including_inherited_proxies_are_always_rejected(): void
    {
        foreach (['http://proxy.example.invalid:8080', 'socks5://proxy.example.invalid:1080', ''] as $proxy) {
            try {
                $this->exchange($this->policy(), 'miner_read', 'http://192.168.40.20:80/', ['192.168.40.20'], proxy: $proxy);
                $this->fail('A proxy widened admission.');
            } catch (DestinationDenied) {
                $this->assertSame([], $this->connections);
                $this->assertSame(0, $this->credentialReads);
            }
        }
    }

    public function test_redirects_never_create_a_second_connection_or_forward_credentials(): void
    {
        foreach ([301, 302, 303, 307, 308] as $status) {
            try {
                $this->exchange($this->policy(), 'miner_read', 'http://192.168.40.20:80/', ['192.168.40.20'], status: $status);
                $this->fail('A redirect was accepted.');
            } catch (DestinationDenied) {
                $this->assertCount($this->credentialReads, $this->connections);
                $this->assertCount($this->credentialReads, $this->requests);
                $this->assertSame('192.168.40.20', $this->requests[array_key_last($this->requests)][0]);
            }
        }
        $this->assertSame(5, $this->credentialReads);
        $this->assertSame(5, $this->closedConnections);
    }

    public function test_resolver_and_transport_errors_are_redacted_without_exception_chains(): void
    {
        foreach (['resolve', 'connect', 'send'] as $stage) {
            try {
                $this->exchange($this->policy(), 'miner_read', 'http://192.168.40.20:80/private-path', ['192.168.40.20'], failureAt: $stage);
                $this->fail('A failed exchange succeeded.');
            } catch (DestinationDenied $failure) {
                $this->assertSame('destination_denied', $failure->getMessage());
                $this->assertNull($failure->getPrevious());
                $this->assertSame($stage === 'send' ? 1 : 0, $this->credentialReads);
                $this->assertCount($stage === 'resolve' ? 0 : ($stage === 'connect' ? 1 : 2), $this->connections);
                $this->assertSame(count($this->connections), $this->closedConnections);
            }
        }
    }

    public function test_deadline_caps_dns_connection_and_response_without_refreshing_budget(): void
    {
        $policy = $this->policy();
        $admission = $policy->admit('miner_read', 'http://192.168.40.20:80/', ['192.168.40.20'], 100, 10000);
        $this->assertSame(1100, $admission->deadlineMs);
        $this->assertSame(1, $admission->remainingMs(1099));
        $this->assertSame(200, $policy->admit('miner_read', 'http://192.168.40.20:80/', ['192.168.40.20'], 100, 200)->deadlineMs);
        try {
            $this->exchange($policy, 'miner_read', 'http://192.168.40.20:80/', ['192.168.40.20'], resolvedAt: 1000);
            $this->fail('DNS exhaustion reached transport.');
        } catch (DestinationDenied) {
            $this->assertSame([], $this->connections);
        }
        foreach ([0, -1] as $deadline) {
            try {
                $policy->admit('miner_read', 'http://192.168.40.20:80/', ['192.168.40.20'], 0, $deadline);
                $this->fail('An expired deadline was admitted.');
            } catch (DestinationDenied) {
                $this->addToAssertionCount(1);
            }
        }
        $this->expectException(DestinationDenied::class);
        $this->exchange($policy, 'miner_read', 'http://192.168.40.20:80/', ['192.168.40.20'], receivedAt: 1000);
    }

    public function test_streamed_response_limits_count_all_chunks_and_fail_at_the_boundary(): void
    {
        $admission = $this->exchange($this->policy(), 'miner_read', 'http://192.168.40.20:80/', ['192.168.40.20'], chunks: ['1234', '5678']);
        $this->assertSame(8, $admission->maxResponseBytes);
        $this->expectException(DestinationDenied::class);
        $this->exchange($this->policy(), 'miner_read', 'http://192.168.40.20:80/', ['192.168.40.20'], chunks: ['1234', '5678', '9']);
    }

    public function test_configuration_rejects_wildcards_coercion_bad_networks_and_unknown_options(): void
    {
        foreach ([
            ['purpose' => 'miner_read'], ['host' => '*'], ['host' => 'Miner.EXAMPLE.invalid'],
            ['purpose' => DestinationPurpose::MinerMutation],
            ['purpose' => DestinationPurpose::MinerMutation, 'host' => 'miner.example.invalid'],
            ['purpose' => DestinationPurpose::Printing, 'host' => null],
            ['scheme' => 'ftp'], ['port' => 3306], ['port' => '80'], ['port' => 0], ['port' => 65536],
            ['timeout_ms' => 0], ['timeout_ms' => 30001], ['max_response_bytes' => 0], ['max_response_bytes' => 67108865],
            ['networks' => []], ['networks' => ['192.168.40.20/24']], ['networks' => ['0.0.0.0/0']],
            ['networks' => ['192.168.40.0/33']], ['networks' => ['192.168.40.0/024']],
            ['redirects' => true],
        ] as $changes) {
            try {
                new DestinationPolicy([$this->rule(changes: $changes)]);
                $this->fail('An invalid policy was accepted.');
            } catch (InvalidArgumentException $failure) {
                $this->assertSame('invalid_destination_policy', $failure->getMessage());
                $this->assertNull($failure->getPrevious());
            }
        }
    }

    public function test_configuration_rejects_incomplete_rules_and_malformed_exclusions(): void
    {
        $incomplete = $this->rule();
        unset($incomplete['port']);
        foreach ([
            [[$incomplete], [], []], [[null], [], []], [['rule' => $this->rule()], [], []],
            [[$this->rule(changes: ['networks' => [123]])], [], []],
            [[], [123], []], [[], ['192.168.40.1/24'], []], [[], [], [123]],
            [[], [], ['Admin.EXAMPLE.invalid']], [[], [], ['bad' => 'admin.example.invalid']],
        ] as [$rules, $deniedNetworks, $deniedHosts]) {
            try {
                new DestinationPolicy($rules, $deniedNetworks, $deniedHosts);
                $this->fail('Malformed configuration was accepted.');
            } catch (InvalidArgumentException $failure) {
                $this->assertSame('invalid_destination_policy', $failure->getMessage());
                $this->assertNull($failure->getPrevious());
            }
        }
    }
}
