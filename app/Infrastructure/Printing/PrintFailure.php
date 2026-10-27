<?php

namespace App\Infrastructure\Printing;

use RuntimeException;

final class PrintFailure extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
