<?php

namespace App\Domain;

use RuntimeException;

final class WorkflowFailure extends RuntimeException
{
    public const ACTION_CODES = ['interrupted', 'retryable', 'unsupported', 'cancelled', 'identity_conflict', 'unknown', 'invalid_manifest', 'expired', 'changed_plan', 'target_mismatch', 'timeout', 'readback_mismatch', 'unreachable', 'invalid_destination', 'unauthorized', 'malformed_result', 'stale_lease', 'unresolved_outcome', 'busy', 'internal_error', 'unauthenticated', 'unsupported_version', 'unsupported_operation', 'unsupported_target', 'stale_data', 'transport_error', 'invalid_request'];

    public function __construct(string $message = '', int $code = 0, ?\Throwable $previous = null, public readonly bool $noEffect = false)
    {
        parent::__construct($message, $code, $previous);
    }
}
