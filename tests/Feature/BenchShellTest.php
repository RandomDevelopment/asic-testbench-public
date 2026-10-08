<?php

namespace Tests\Feature;

use Tests\TestCase;

class BenchShellTest extends TestCase
{
    public function test_bench_and_navigation_render_without_mutation_controls(): void
    {
        $response = $this->get('/bench');
        $response->assertOk()->assertSee('Bench')->assertSee('No slots configured');
        foreach (['inventory', 'workflows', 'profiles', 'reports', 'printers', 'appliance', 'administration'] as $page) {
            $this->get('/'.$page)->assertOk()->assertSee('Not configured');
        }
        $response->assertDontSee('Start miner')->assertDontSee('Resume miner');
    }
}
