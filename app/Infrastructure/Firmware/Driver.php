<?php

namespace App\Infrastructure\Firmware;

use Closure;

interface Driver
{
    /** @return array<string, mixed> */
    public function capabilities(): array;

    /** @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public function plan(array $request): array;

    /** @param array<string, mixed> $manifest
     * @param  array<string, mixed>  $plan
     */
    public function validate(array $manifest, array $plan): void;

    /** @param array<string, mixed> $plan
     * @return array<string, mixed>
     */
    public function dryRun(array $plan): array;

    /** @param array<string, mixed> $manifest
     * @param  array<string, mixed>  $plan
     * @return array<string, mixed>
     */
    public function execute(array $manifest, array $plan, Session $session, Closure $cancelled, int $deadlineMs): array;

    /** @param array<string, mixed> $manifest
     * @param  array<string, mixed>  $plan
     * @return array<string, mixed>
     */
    public function reconcile(array $manifest, array $plan, Session $session, Closure $cancelled, int $deadlineMs): array;

    /** @param array<string, mixed> $manifest
     * @param  array<string, mixed>  $plan
     * @param  array<string, mixed>  $observation
     */
    public function verify(array $manifest, array $plan, array $observation): void;
}
