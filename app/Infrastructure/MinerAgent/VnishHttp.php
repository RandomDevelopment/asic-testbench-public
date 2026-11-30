<?php

namespace App\Infrastructure\MinerAgent;

use App\Domain\DestinationAdmission;
use App\Domain\DestinationDenied;
use Closure;
use CurlHandle;

final class VnishHttp
{
    /**
     * @param  list<string>  $headers
     * @return array{status: int, body: string}
     */
    public static function exchange(DestinationAdmission $admission, string $path, Closure $clock, int $connectMs, ?string $payload = null, array $headers = [], ?int $sampleMs = null): array
    {
        $websocket = $admission->scheme === 'ws';
        $remaining = $admission->remainingMs($clock());
        $request = curl_init($admission->scheme.'://'.$admission->host.':'.$admission->port.$path);
        $body = '';
        $bytes = 0;
        $checkedPeer = false;
        $options = [
            CURLOPT_PROXY => '',
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS_STR => $admission->scheme,
            CURLOPT_FRESH_CONNECT => true,
            CURLOPT_FORBID_REUSE => true,
            CURLOPT_NETRC => false,
            CURLOPT_HTTP_CONTENT_DECODING => false,
            CURLOPT_HTTPHEADER => [...$headers, 'Accept-Encoding: identity'],
            CURLOPT_CONNECTTIMEOUT_MS => min($connectMs, $remaining),
            CURLOPT_TIMEOUT_MS => min($remaining, $sampleMs ?? $remaining),
            CURLOPT_PREREQFUNCTION => static function (CurlHandle $handle, string $peer, string $local, int $port) use ($admission, $clock, &$checkedPeer): int {
                try {
                    $admission->assertPeer($peer, $port, $clock());
                } catch (DestinationDenied) {
                    return CURL_PREREQFUNC_ABORT;
                }
                $checkedPeer = true;

                return CURL_PREREQFUNC_OK;
            },
        ] + self::responseOptions($admission, $body, $bytes);
        if ($payload !== null) {
            $options[CURLOPT_POSTFIELDS] = $payload;
        }
        if (! curl_setopt_array($request, $options)) {
            throw new DestinationDenied;
        }
        $success = curl_exec($request);
        $status = curl_getinfo($request, CURLINFO_RESPONSE_CODE);
        if ($success === false && curl_errno($request) === CURLE_ABORTED_BY_CALLBACK) {
            throw new DestinationDenied;
        }
        if ($success === false && ! ($websocket && $status === 101 && curl_errno($request) === CURLE_OPERATION_TIMEDOUT)) {
            return ['status' => 0, 'body' => ''];
        }
        if (! $checkedPeer) {
            throw new DestinationDenied;
        }
        $admission->remainingMs($clock());
        if (($websocket && $status === 101) || ($status >= 200 && $status < 300)) {
            $admission->assertResponse($websocket ? 200 : $status, $bytes, $clock());
        }

        return ['status' => $status, 'body' => $body];
    }

    /** @return array<int, mixed> */
    public static function responseOptions(DestinationAdmission $admission, string &$body, int &$bytes): array
    {
        return [
            CURLOPT_VERBOSE => true,
            CURLOPT_NOPROGRESS => false,
            CURLOPT_DEBUGFUNCTION => static function (CurlHandle $handle, int $type, string $chunk) use (&$bytes): void {
                if ($type === CURLINFO_HEADER_IN || $type === CURLINFO_DATA_IN) {
                    $bytes += strlen($chunk);
                }
            },
            CURLOPT_XFERINFOFUNCTION => static function () use ($admission, &$bytes): int {
                return (int) ($bytes > $admission->maxResponseBytes);
            },
            CURLOPT_HEADERFUNCTION => static function (CurlHandle $handle, string $line) use ($admission, &$bytes): int {
                if ($bytes > $admission->maxResponseBytes
                    || (str_starts_with(strtolower($line), 'content-encoding:') && strtolower(trim(substr($line, 17))) !== 'identity')) {
                    return 0;
                }

                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function (CurlHandle $handle, string $chunk) use ($admission, &$body, &$bytes): int {
                if ($bytes > $admission->maxResponseBytes) {
                    return 0;
                }
                $body .= $chunk.($admission->scheme === 'ws' ? "\n" : '');

                return strlen($chunk);
            },
        ];
    }
}
