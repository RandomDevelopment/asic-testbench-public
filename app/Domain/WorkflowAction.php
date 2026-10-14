<?php

namespace App\Domain;

use InvalidArgumentException;

final readonly class WorkflowAction
{
    public const ATTEMPT_SECONDS = 10;

    public const WINDOW_SECONDS = 120;

    public const OPERATIONS = ['intake', 'review_identity', 'read', 'plan_firmware', 'firmware', 'configuration', 'resume', 'sample', 'evaluate', 'report', 'print_submit', 'print_check', 'pause', 'verify_stopped'];

    public bool $mutation;

    /** @param array<string, mixed> $input */
    public function __construct(public string $operation, public array $input)
    {
        if (! in_array($operation, self::OPERATIONS, true) || array_diff(array_keys($input), ['manifest_id', 'artifact_id', 'sample_at_ms'])) {
            throw new InvalidArgumentException('invalid_action');
        }
        foreach (['manifest_id', 'artifact_id'] as $field) {
            if (array_key_exists($field, $input) && (! is_string($input[$field]) || ! preg_match('/^[0-7][0-9A-HJKMNP-TV-Z]{25}$/D', $input[$field]))) {
                throw new InvalidArgumentException('invalid_action');
            }
        }
        if (array_key_exists('sample_at_ms', $input) && (! is_int($input['sample_at_ms']) || $input['sample_at_ms'] < 0)) {
            throw new InvalidArgumentException('invalid_action');
        }
        $this->mutation = in_array($operation, ['firmware', 'configuration', 'resume', 'print_submit', 'pause'], true);
    }
}
