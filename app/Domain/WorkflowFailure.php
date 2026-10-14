<?php

namespace App\Domain;

use RuntimeException;

final class WorkflowFailure extends RuntimeException
{
    public function __construct(string $message = '', int $code = 0, ?\Throwable $previous = null, public readonly bool $noEffect = false)
    {
        parent::__construct($message, $code, $previous);
    }
}
