<?php

namespace App\Infrastructure\Printing;

use App\Domain\DestinationPolicy;
use App\Domain\DestinationPurpose;
use OpenSSLCertificate;
use Throwable;

class DirectIpp
{
    public static function enabled(): bool
    {
        $denied = config('printing.denied_networks');

        return config('printing.live_enabled') === true && config('printing.topology_reviewed') === true && is_array($denied) && $denied !== [];
    }

    /** @param array<string, mixed> $printer */
    public function exchange(array $printer, string $body): string
    {
        $socket = null;
        try {
            if (! self::enabled()) {
                throw new PrintFailure('live_printing_disabled');
            }
            $parts = parse_url($printer['uri']);
            $host = trim($parts['host'] ?? '', '[]');
            if (filter_var($host, FILTER_VALIDATE_IP) === false) {
                throw new PrintFailure('destination_denied');
            }
            $start = self::nowMs();
            $policy = new DestinationPolicy([['purpose' => DestinationPurpose::Printing, 'host' => $host, 'networks' => [$host.(str_contains($host, ':') ? '/128' : '/32')], 'scheme' => $parts['scheme'], 'port' => $parts['port'], 'timeout_ms' => 5000, 'max_response_bytes' => 65536]], config('printing.denied_networks'), config('printing.denied_hosts'));
            $admission = $policy->admit(DestinationPurpose::Printing, $printer['uri'], [$host], $start, $start + 5000);
            $authority = (str_contains($host, ':') ? '['.$host.']' : $host).':'.$admission->port;
            $context = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => false, 'capture_peer_cert' => true, 'disable_compression' => true, 'SNI_enabled' => false]]);
            $socket = $this->connect($authority, $admission->remainingMs(self::nowMs()), $context);
            if ($socket === false) {
                throw new PrintFailure('printer_unavailable');
            }
            $peer = $this->peer($socket);
            if ($peer === false || ! preg_match('/\A\[?(.+?)\]?:([0-9]+)\z/D', $peer, $peerParts)) {
                throw new PrintFailure('destination_denied');
            }
            $admission->assertPeer($peerParts[1], (int) $peerParts[2], self::nowMs());
            self::timeout($socket, $admission->remainingMs(self::nowMs()));
            if ($admission->scheme === 'ipps' && (! $this->encrypt($socket) || ! $this->validatePrinterCertificate($socket, $host))) {
                throw new PrintFailure('tls_failed');
            }
            $authorization = '';
            if ($printer['credential_ref'] !== null) {
                if ($admission->scheme !== 'ipps') {
                    throw new PrintFailure('credentials_require_ipps');
                }
                $credentials = config('printing.credentials.'.$printer['credential_ref']);
                if (! is_array($credentials) || ($credentials['uri'] ?? null) !== $printer['uri'] || ! is_string($credentials['username'] ?? null) || ! is_string($credentials['password'] ?? null) || $credentials['username'] === '' || $credentials['password'] === '' || str_contains($credentials['username'], ':')) {
                    throw new PrintFailure('credentials_unavailable');
                }
                $authorization = 'Authorization: Basic '.base64_encode($credentials['username'].':'.$credentials['password'])."\r\n";
            }
            $admission->remainingMs(self::nowMs());
            $request = 'POST '.($parts['path'] ?? '/')." HTTP/1.1\r\nHost: ".$authority."\r\nContent-Type: application/ipp\r\nAccept-Encoding: identity\r\nConnection: close\r\n".$authorization.'Content-Length: '.strlen($body)."\r\n\r\n".$body;
            $offset = 0;
            while ($offset < strlen($request)) {
                self::timeout($socket, $admission->remainingMs(self::nowMs()));
                $sent = @fwrite($socket, substr($request, $offset, 16384));
                if ($sent === false || $sent === 0) {
                    throw new PrintFailure('transport_failed');
                }
                $offset += $sent;
            }
            $response = '';
            while (! feof($socket)) {
                self::timeout($socket, $admission->remainingMs(self::nowMs()));
                $chunk = @fread($socket, min(8192, 65537 - strlen($response)));
                if ($chunk === false || ($chunk === '' && ! feof($socket))) {
                    throw new PrintFailure('transport_failed');
                }
                $admission->assertResponse(200, strlen($response) + strlen($chunk), self::nowMs());
                $response .= $chunk;
            }

            return self::httpBody($response);
        } catch (Throwable $failure) {
            throw new PrintFailure($failure instanceof PrintFailure ? $failure->reason : 'destination_or_transport_failed');
        } finally {
            if (is_resource($socket)) {
                fclose($socket);
            }
        }
    }

    public static function httpBody(string $response): string
    {
        if (strlen($response) > 65536 || ! str_contains($response, "\r\n\r\n")) {
            throw new PrintFailure('malformed_response');
        }
        [$headers, $body] = explode("\r\n\r\n", $response, 2);
        $lines = explode("\r\n", $headers);
        if (! preg_match('~\AHTTP/1\.[01] 200(?: [\x20-\x7e]*)?\z~D', array_shift($lines))) {
            throw new PrintFailure('http_rejected');
        }
        $fields = [];
        foreach ($lines as $line) {
            if (! preg_match('/\A([a-zA-Z0-9-]+):[ \t]*([^\r\n]*)\z/D', $line, $match)) {
                throw new PrintFailure('malformed_response');
            }
            $key = strtolower($match[1]);
            if (isset($fields[$key])) {
                throw new PrintFailure('malformed_response');
            }
            $fields[$key] = trim($match[2]);
        }
        if (($fields['content-type'] ?? '') !== 'application/ipp' || isset($fields['transfer-encoding']) || isset($fields['content-encoding']) || ! isset($fields['content-length']) || ! ctype_digit($fields['content-length']) || (int) $fields['content-length'] !== strlen($body)) {
            throw new PrintFailure('malformed_response');
        }

        return $body;
    }

    /** @param resource $context
     * @return resource|false
     */
    protected function connect(string $authority, int $milliseconds, $context)
    {
        return @stream_socket_client('tcp://'.$authority, $errorCode, $errorText, $milliseconds / 1000, STREAM_CLIENT_CONNECT, $context);
    }

    /** @param resource $socket */
    protected function peer($socket): string|false
    {
        return stream_socket_get_name($socket, true);
    }

    /** @param resource $socket */
    protected function encrypt($socket): bool
    {
        return @stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT) === true;
    }

    /** @param resource $socket */
    protected function validatePrinterCertificate($socket, string $host): bool
    {
        $certificate = stream_context_get_params($socket)['options']['ssl']['peer_certificate'] ?? null;

        return $certificate instanceof OpenSSLCertificate && self::certificateMatchesIp($certificate, $host);
    }

    public static function certificateMatchesIp(OpenSSLCertificate $certificate, string $host): bool
    {
        if (! openssl_x509_export($certificate, $pem)) {
            return false;
        }
        $der = base64_decode(str_replace(['-----BEGIN CERTIFICATE-----', '-----END CERTIFICATE-----'], '', $pem), true);
        $expected = inet_pton($host);
        if ($der === false || $expected === false) {
            return false;
        }
        try {
            [, $certificateFields] = self::derField($der);
            [, $tbs] = self::derField($certificateFields);
            while ($tbs !== '') {
                [$tag, $field] = self::derField($tbs);
                if ($tag !== 0xA3) {
                    continue;
                }
                [, $extensions] = self::derField($field);
                while ($extensions !== '') {
                    [, $extension] = self::derField($extensions);
                    [, $oid] = self::derField($extension);
                    if ($oid !== "\x55\x1d\x11") {
                        continue;
                    }
                    [$tag, $value] = self::derField($extension);
                    if ($tag === 1) {
                        [$tag, $value] = self::derField($extension);
                    }
                    if ($tag !== 4) {
                        return false;
                    }
                    [, $names] = self::derField($value);
                    while ($names !== '') {
                        [$tag, $value] = self::derField($names);
                        if ($tag === 0x87 && $value === $expected) {
                            return true;
                        }
                    }
                }
            }
        } catch (PrintFailure) {
            return false;
        }

        return false;
    }

    /** @return array{int, string} */
    private static function derField(string &$bytes): array
    {
        if (strlen($bytes) < 2) {
            throw new PrintFailure('tls_failed');
        }
        $tag = ord($bytes[0]);
        $length = ord($bytes[1]);
        $offset = 2;
        if ($length >= 128) {
            $lengthBytes = $length - 128;
            if ($lengthBytes < 1 || $lengthBytes > 4 || strlen($bytes) < $offset + $lengthBytes) {
                throw new PrintFailure('tls_failed');
            }
            $length = 0;
            for ($end = $offset + $lengthBytes; $offset < $end; $offset++) {
                $length = ($length << 8) | ord($bytes[$offset]);
            }
        }
        if ($length > strlen($bytes) - $offset) {
            throw new PrintFailure('tls_failed');
        }
        $value = substr($bytes, $offset, $length);
        $bytes = substr($bytes, $offset + $length);

        return [$tag, $value];
    }

    /** @param resource $socket */
    private static function timeout($socket, int $milliseconds): void
    {
        stream_set_timeout($socket, intdiv($milliseconds, 1000), ($milliseconds % 1000) * 1000);
    }

    private static function nowMs(): int
    {
        return (int) floor(hrtime(true) / 1000000);
    }
}
