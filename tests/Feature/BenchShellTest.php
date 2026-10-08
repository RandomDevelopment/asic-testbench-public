<?php

namespace Tests\Feature;

use Illuminate\Auth\GenericUser;
use Tests\TestCase;

class BenchShellTest extends TestCase
{
    public function test_bench_and_navigation_render_without_mutation_controls(): void
    {
        $this->actingAs(new GenericUser(['id' => 1]));
        $response = $this->get('/bench');
        $response->assertOk()->assertSee('Bench')->assertSee('No slots configured');
        foreach (['inventory', 'workflows', 'profiles', 'reports', 'printers', 'appliance'] as $page) {
            $this->get('/'.$page)->assertOk()->assertSee('Not configured');
        }
        $response->assertDontSee('Start miner')->assertDontSee('Resume miner');
    }
}
