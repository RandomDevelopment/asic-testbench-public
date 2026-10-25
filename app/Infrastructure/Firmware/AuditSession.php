<?php

namespace App\Infrastructure\Firmware;

interface AuditSession extends Session
{
    /** @param array<string, mixed> $event */
    public function recordAudit(array $event, string $phase): void;
}
