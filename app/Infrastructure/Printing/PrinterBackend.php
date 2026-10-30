<?php

namespace App\Infrastructure\Printing;

class PrinterBackend
{
    /** @param array<string, mixed> $printer
     * @return array<string, mixed>
     */
    public function check(array $printer): array
    {
        $result = $this->exchange($printer, 11, 'capability-check');
        if (! in_array($result['status'], [0x0000, 0x0001], true)) {
            throw new PrintFailure('printer_unavailable');
        }
        $attributes = $result['attributes'];
        $state = Ipp::one($attributes, 'printer-state', 0x23, 4);
        $accepting = Ipp::one($attributes, 'printer-is-accepting-jobs', 0x22, 4);
        $formats = $attributes['document-format-supported'] ?? [];
        $operations = $attributes['operations-supported'] ?? [];
        foreach ($formats as $value) {
            if ($value['tag'] !== 0x49 || $value['group'] !== 4 || ! is_string($value['value'])) {
                throw new PrintFailure('malformed_response');
            }
        }
        foreach ($operations as $value) {
            if ($value['tag'] !== 0x23 || $value['group'] !== 4 || ! is_int($value['value'])) {
                throw new PrintFailure('malformed_response');
            }
        }
        $pdf = in_array('application/pdf', array_column($formats, 'value'), true);
        $submit = in_array(2, array_column($operations, 'value'), true);
        if (! in_array($state, [3, 4, 5], true)) {
            throw new PrintFailure('malformed_response');
        }

        return ['printer_state' => $state, 'accepting_jobs' => $accepting, 'pdf_supported' => $pdf, 'print_job_supported' => $submit, 'ready' => $accepting && $pdf && $submit && $state !== 5];
    }

    /** @param array<string, mixed> $printer
     * @return array<string, mixed>
     */
    public function submit(array $printer, string $name, string $bytes): array
    {
        $result = $this->exchange($printer, 2, $name, $bytes, null, $printer['copies'] ?? 1);
        if ($result['status'] >= 0x0400 && $result['status'] < 0x0500) {
            throw new PrintFailure('job_rejected');
        }
        if ($result['status'] !== 0) {
            throw new PrintFailure('malformed_response');
        }
        $id = Ipp::one($result['attributes'], 'job-id', 0x21, 2);
        $state = Ipp::one($result['attributes'], 'job-state', 0x23, 2);
        if (! is_int($id) || $id < 1 || $id > 2147483647 || ! in_array($state, [3, 4, 5, 6, 7, 8, 9], true)) {
            throw new PrintFailure('malformed_response');
        }

        return ['external_job_id' => $id, 'initial_job_state' => $state];
    }

    /** @param array<string, mixed> $printer
     * @return array<string, mixed>
     */
    public function status(array $printer, int $jobId, string $name): array
    {
        $result = $this->exchange($printer + ['expected_job_name' => $name], 9, $name, '', $jobId);
        if ($result['status'] === 0x0406) {
            throw new PrintFailure('job_missing');
        }
        if (! in_array($result['status'], [0, 1], true)) {
            throw new PrintFailure('status_unavailable');
        }
        $attributes = $result['attributes'];
        if (Ipp::one($attributes, 'job-id', 0x21, 2) !== $jobId || Ipp::one($attributes, 'job-name', 0x42, 2) !== $name || Ipp::one($attributes, 'job-printer-uri', 0x45, 2) !== $printer['uri']) {
            throw new PrintFailure('job_identity_changed');
        }
        $state = Ipp::one($attributes, 'job-state', 0x23, 2);
        if (! in_array($state, [3, 4, 5, 6, 7, 8, 9], true)) {
            throw new PrintFailure('malformed_response');
        }

        return ['external_job_id' => $jobId, 'job_state' => $state, 'raw_sha256' => $result['raw_sha256'], 'raw' => $result['raw'], 'source' => $printer['backend']];
    }

    /** @param array<string, mixed> $printer */
    public function cancel(array $printer, int $jobId, string $name): void
    {
        // Validate identity immediately before canceling the external job.
        $this->status($printer, $jobId, $name);
        $result = $this->exchange($printer, 8, $name, '', $jobId);
        if ($result['status'] !== 0) {
            throw new PrintFailure('cancel_unconfirmed');
        }
    }

    /** @param array<string, mixed> $printer
     * @return array{status: int, raw_sha256: string, raw: string, attributes: array<string, list<array{tag: int, value: string|int|bool, group: int}>>}
     */
    private function exchange(array $printer, int $operation, string $name, string $document = '', ?int $jobId = null, int $copies = 1): array
    {
        $id = random_int(1, 2147483647);
        $request = Ipp::request($operation, $id, $printer['uri'], $name, $document, $jobId, $copies);
        $response = $printer['backend'] === 'replay' ? app(ReplayIpp::class)->exchange($printer, $request) : app(DirectIpp::class)->exchange($printer, $request);

        return Ipp::response($response, $id) + ['raw_sha256' => hash('sha256', $response), 'raw' => $response];
    }
}
