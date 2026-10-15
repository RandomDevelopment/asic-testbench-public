<?php

namespace App\Infrastructure\Firmware;

use Closure;

interface Session
{
    public function guard(): void;

    /** @return array<string, mixed> */
    public function observe(int $deadlineMs, Closure $cancelled): array;

    /** @param array<string, mixed> $plan
     * @param  array<string, mixed>  $before
     */
    public function apply(string $stage, array $plan, array $before, int $deadlineMs, Closure $cancelled): void;

    /** @param array<string, mixed> $event */
    public function record(array $event): void;
}
