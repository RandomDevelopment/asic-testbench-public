<?php

namespace App\Domain;

use RuntimeException;

final class DestinationDenied extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('destination_denied');
    }
}
