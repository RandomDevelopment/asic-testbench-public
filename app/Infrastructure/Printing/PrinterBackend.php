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
        $result = $this->exchange($printer, 2, $name, $bytes);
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
     * @return array{status: int, attributes: array<string, list<array{tag: int, value: string|int|bool, group: int}>>}
     */
    private function exchange(array $printer, int $operation, string $name, string $document = ''): array
    {
        $id = random_int(1, 2147483647);
        $request = Ipp::request($operation, $id, $printer['uri'], $name, $document);
        $response = $printer['backend'] === 'replay' ? app(ReplayIpp::class)->exchange($printer, $request) : app(DirectIpp::class)->exchange($printer, $request);

        return Ipp::response($response, $id);
    }
}
