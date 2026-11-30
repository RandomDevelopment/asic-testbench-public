<?php

namespace Tests\Unit;

use App\Infrastructure\Printing\DirectIpp;
use App\Infrastructure\Printing\Ipp;
use App\Infrastructure\Printing\PrinterBackend;
use App\Infrastructure\Printing\PrintFailure;
use App\Infrastructure\Printing\ReplayIpp;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use PHPUnit\Framework\TestCase;

class IppTest extends TestCase
{
    public function test_print_request_appends_the_exact_document_and_requests_fidelity(): void
    {
        $pdf = file_get_contents(dirname(__DIR__, 2).'/resources/printing/test-page.pdf');
        $request = Ipp::request(2, 123, 'ipps://192.0.2.10:631/ipp/print', 'opaque-job', $pdf);
        $this->assertSame(['major' => 1, 'minor' => 1, 'operation' => 2, 'id' => 123], unpack('Cmajor/Cminor/noperation/Nid', substr($request, 0, 8)));
        $this->assertStringContainsString('ipp-attribute-fidelity', $request);
        $this->assertStringEndsWith(chr(3).$pdf, $request);
        $this->assertStringContainsString('application/pdf', $request);
    }

    public function test_response_retains_types_groups_and_exact_job_id(): void
    {
        $raw = pack('CCnN', 1, 1, 0, 123).Ipp::group(1, Ipp::LANGUAGE_ATTRIBUTES).Ipp::group(2, ['job-id' => [0x21, [42]], 'job-state' => [0x23, [3]]]).chr(3);
        $response = Ipp::response($raw, 123);
        $this->assertSame(0, $response['status']);
        $this->assertSame(42, Ipp::one($response['attributes'], 'job-id', 0x21, 2));
        $this->expectException(PrintFailure::class);
        Ipp::one($response['attributes'], 'job-id', 0x23, 2);
    }

    public function test_malformed_truncated_mismatched_or_duplicate_job_attributes_fail_closed(): void
    {
        $valid = pack('CCnN', 1, 1, 0, 123).Ipp::group(1, Ipp::LANGUAGE_ATTRIBUTES).Ipp::group(2, ['job-id' => [0x21, [42]]]).chr(3);
        foreach (['', pack('CCnN', 1, 1, 0, 123).Ipp::group(2, ['job-id' => [0x21, [42]]]).chr(3), substr($valid, 0, -1), $valid.'extra', substr_replace($valid, pack('N', 124), 4, 4), substr($valid, 0, -1).str_repeat('x', 65536), pack('CCnN', 1, 1, 0, 123).Ipp::group(1, Ipp::LANGUAGE_ATTRIBUTES).Ipp::group(2, ['job-id' => [0x21, [42, 43]]]).chr(3)] as $raw) {
            try {
                $result = Ipp::response($raw, 123);
                Ipp::one($result['attributes'], 'job-id', 0x21, 2);
                $this->fail('Invalid response accepted');
            } catch (PrintFailure $failure) {
                $this->assertSame('malformed_response', $failure->reason);
                $this->assertNull($failure->getPrevious());
            }
        }
    }

    public function test_http_rejects_redirects_ambiguous_framing_compression_and_oversized_bodies(): void
    {
        $this->assertSame('abc', DirectIpp::httpBody("HTTP/1.1 200 OK\r\nContent-Type: application/ipp\r\nContent-Length: 3\r\n\r\nabc"));
        foreach (["HTTP/1.1 302 Found\r\nLocation: https://secret.invalid", "HTTP/1.1 200 OK\r\nContent-Type: text/html\r\nContent-Length: 3", "HTTP/1.1 200 OK\r\nContent-Type: application/ipp\r\nContent-Length: 2", "HTTP/1.1 200 OK\r\nContent-Type: application/ipp\r\nContent-Length: 3\r\nContent-Length: 3", "HTTP/1.1 200 OK\r\nContent-Type: application/ipp\r\nTransfer-Encoding: chunked\r\nContent-Length: 3", "HTTP/1.1 200 OK\r\nContent-Type: application/ipp\r\nContent-Encoding: gzip\r\nContent-Length: 3"] as $headers) {
            try {
                DirectIpp::httpBody($headers."\r\n\r\nabc");
                $this->fail('Invalid HTTP accepted');
            } catch (PrintFailure $failure) {
                $this->assertStringNotContainsString('secret.invalid', (string) $failure);
            }
        }
    }

    public function test_partial_capability_success_requires_valid_capabilities_and_keeps_submission_strict(): void
    {
        $previous = Container::getInstance();
        $container = new Container;
        $replay = new class extends ReplayIpp
        {
            public int $partialOperation = 11;

            public bool $omitCapabilities = false;

            public function exchange(array $printer, string $body): string
            {
                $operation = unpack('n', substr($body, 2, 2))[1];
                $response = parent::exchange($printer, $body);
                if ($this->omitCapabilities && $operation === 11) {
                    $response = substr($response, 0, 8).Ipp::group(1, Ipp::LANGUAGE_ATTRIBUTES).chr(3);
                }

                return $operation === $this->partialOperation ? substr_replace($response, pack('n', 1), 2, 2) : $response;
            }
        };
        $container->instance(ReplayIpp::class, $replay);
        Container::setInstance($container);
        try {
            $printer = ['backend' => 'replay', 'uri' => 'ipp://192.0.2.10:631/ipp/print', 'replay_scenario' => 'ready'];
            $backend = new PrinterBackend;
            $this->assertTrue($backend->check($printer)['ready']);
            $this->assertSame(42, $backend->submit($printer, 'synthetic-job', '%PDF-synthetic')['external_job_id']);
            $replay->omitCapabilities = true;
            try {
                $backend->check($printer);
                $this->fail('Missing capabilities accepted');
            } catch (PrintFailure $failure) {
                $this->assertSame('malformed_response', $failure->reason);
            }
            $replay->omitCapabilities = false;
            $replay->partialOperation = 2;
            $this->assertTrue($backend->check($printer)['ready']);
            $this->expectException(PrintFailure::class);
            $this->expectExceptionMessage('malformed_response');
            $backend->submit($printer, 'synthetic-job', '%PDF-synthetic');
        } finally {
            Container::setInstance($previous);
        }
    }

    public function test_transport_checks_peer_and_tls_before_credentials_or_request_bytes(): void
    {
        $previous = Container::getInstance();
        $container = new Container;
        $container->instance('config', new Repository(['printing' => ['live_enabled' => true, 'topology_reviewed' => true, 'denied_networks' => ['198.51.100.0/24'], 'denied_hosts' => [], 'credentials' => ['primary' => ['uri' => 'ipps://192.0.2.10:631/ipp/print', 'username' => 'synthetic-user', 'password' => 'synthetic-private-value']]]]));
        Container::setInstance($container);
        try {
            foreach (['peer', 'tls', 'identity', 'ok', 'denied', 'disabled', 'oversized'] as $scenario) {
                $container['config']->set('printing.denied_networks', $scenario === 'denied' ? ['192.0.2.10/32'] : ['198.51.100.0/24']);
                $container['config']->set('printing.live_enabled', $scenario !== 'disabled');
                $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
                $body = $scenario === 'oversized' ? str_repeat('x', 65537) : 'abc';
                $reply = "HTTP/1.1 200 OK\r\nContent-Type: application/ipp\r\nContent-Length: ".strlen($body)."\r\n\r\n".$body;
                fwrite($pair[1], $reply);
                stream_socket_shutdown($pair[1], STREAM_SHUT_WR);
                $transport = new class($pair[0], $scenario) extends DirectIpp
                {
                    public bool $connected = false;

                    public function __construct(private mixed $stream, private string $scenario) {}

                    protected function connect(string $authority, int $milliseconds, $context)
                    {
                        $this->connected = true;

                        return $this->stream;
                    }

                    protected function peer($socket): string|false
                    {
                        return $this->scenario === 'peer' ? '192.0.2.11:631' : '192.0.2.10:631';
                    }

                    protected function encrypt($socket): bool
                    {
                        return $this->scenario !== 'tls';
                    }

                    protected function validatePrinterCertificate($socket, string $host): bool
                    {
                        return $this->scenario !== 'identity';
                    }
                };
                try {
                    $result = $transport->exchange(['uri' => 'ipps://192.0.2.10:631/ipp/print', 'credential_ref' => 'primary'], 'opaque-body');
                    $this->assertSame('ok', $scenario);
                    $this->assertSame('abc', $result);
                } catch (PrintFailure $failure) {
                    $this->assertNotSame('ok', $scenario);
                    $this->assertStringNotContainsString('synthetic-private-value', (string) $failure);
                    $this->assertNull($failure->getPrevious());
                }
                stream_set_blocking($pair[1], false);
                $sent = stream_get_contents($pair[1]);
                if (in_array($scenario, ['ok', 'oversized'], true)) {
                    $this->assertStringContainsString('Authorization: Basic '.base64_encode('synthetic-user:synthetic-private-value'), $sent);
                    $this->assertStringEndsWith('opaque-body', $sent);
                } else {
                    $this->assertSame('', $sent);
                }
                if (in_array($scenario, ['denied', 'disabled'], true)) {
                    $this->assertFalse($transport->connected);
                }
                foreach ($pair as $stream) {
                    if (is_resource($stream)) {
                        fclose($stream);
                    }
                }
            }
        } finally {
            Container::setInstance($previous);
        }
    }

    public function test_literal_ipps_identity_requires_an_ip_subject_alternative_name(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'ipp-cert-');
        try {
            foreach (['DNS:192.0.2.10' => false, 'DNS:printer.invalid,IP:192.0.2.10' => true, 'IP:192.0.2.11' => false] as $names => $expected) {
                file_put_contents($file, "[req]\ndistinguished_name = name\n[name]\n[v3]\nsubjectAltName = $names\n");
                $options = ['config' => $file, 'digest_alg' => 'sha256', 'private_key_bits' => 2048, 'x509_extensions' => 'v3'];
                $key = null;
                $request = openssl_csr_new(['commonName' => '192.0.2.10'], $key, $options);
                $certificate = openssl_csr_sign($request, null, $key, 1, $options);
                self::assertSame($expected, DirectIpp::certificateMatchesIp($certificate, '192.0.2.10'));
            }
        } finally {
            unlink($file);
        }
    }

    public function test_exact_job_queries_and_cancellation_carry_only_the_required_operation_attributes(): void
    {
        $query = Ipp::request(9, 1, 'ipp://192.0.2.10:631/ipp/print', 'opaque-job', '', 42);
        $cancel = Ipp::request(8, 2, 'ipp://192.0.2.10:631/ipp/print', 'opaque-job', '', 42);
        $this->assertStringContainsString('job-id', $query);
        $this->assertStringContainsString('requested-attributes', $query);
        $this->assertStringContainsString('job-id', $cancel);
        $this->assertStringContainsString('requesting-user-name', $cancel);
        $this->assertStringNotContainsString('requested-attributes', $cancel);
        $this->assertStringNotContainsString('document-format', $cancel);
    }
}
