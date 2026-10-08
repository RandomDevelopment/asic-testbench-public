<?php

namespace Tests\Feature;

use Tests\TestCase;

class HealthTest extends TestCase
{
    public function test_kernel_health_returns_only_status(): void
    {
        config(['app.key' => '']);
        $this->getJson('/health')->assertOk()->assertExactJson(['status' => 'ok'])
            ->assertHeaderMissing('Set-Cookie');
    }
}
