<?php

namespace App\Infrastructure\Printing;

class ReplayIpp
{
    /** @param array<string, mixed> $printer */
    public function exchange(array $printer, string $body): string
    {
        $header = unpack('noperation/Nid', substr($body, 2, 6));
        if ($printer['replay_scenario'] === 'unavailable') {
            throw new PrintFailure('printer_unavailable');
        }
        if ($header['operation'] === 8) {
            return pack('CCnN', 1, 1, 0, $header['id']).Ipp::group(1, Ipp::LANGUAGE_ATTRIBUTES).chr(3);
        }
        if ($header['operation'] === 9) {
            if ($printer['replay_scenario'] === 'missing') {
                return pack('CCnN', 1, 1, 0x0406, $header['id']).Ipp::group(1, Ipp::LANGUAGE_ATTRIBUTES).chr(3);
            }
            $state = match ($printer['replay_scenario']) {
                'stalled' => 3, 'processing' => 5, 'canceled' => 7, 'aborted' => 8, default => 9,
            };
            $name = $printer['replay_scenario'] === 'restarted' ? 'different-job' : $printer['expected_job_name'];

            return pack('CCnN', 1, 1, 0, $header['id']).Ipp::group(1, Ipp::LANGUAGE_ATTRIBUTES).Ipp::group(2, ['job-id' => [0x21, [42]], 'job-state' => [0x23, [$state]], 'job-name' => [0x42, [$name]], 'job-printer-uri' => [0x45, [$printer['uri']]]]).chr(3);
        }
        if ($header['operation'] === 2) {
            if ($printer['replay_scenario'] === 'timeout') {
                throw new PrintFailure('transport_failed');
            }
            if ($printer['replay_scenario'] === 'malformed') {
                return 'synthetic malformed reply';
            }
            if ($printer['replay_scenario'] === 'rejected') {
                return pack('CCnN', 1, 1, 0x040B, $header['id']).Ipp::group(1, Ipp::LANGUAGE_ATTRIBUTES).chr(3);
            }

            return pack('CCnN', 1, 1, 0, $header['id']).Ipp::group(1, Ipp::LANGUAGE_ATTRIBUTES).Ipp::group(2, ['job-id' => [0x21, [42]], 'job-state' => [0x23, [3]]]).chr(3);
        }

        return pack('CCnN', 1, 1, 0, $header['id']).Ipp::group(1, Ipp::LANGUAGE_ATTRIBUTES).Ipp::group(4, ['printer-state' => [0x23, [3]], 'printer-is-accepting-jobs' => [0x22, [true]], 'document-format-supported' => [0x49, ['application/pdf']], 'operations-supported' => [0x23, [2, 8, 9, 11]]]).chr(3);
    }
}
