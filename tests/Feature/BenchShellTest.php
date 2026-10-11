<?php

namespace Tests\Feature;

use App\Livewire\Bench;
use Illuminate\Auth\GenericUser;
use Livewire\Livewire;
use Tests\TestCase;

class BenchShellTest extends TestCase
{
    public function test_feedback_is_rendered_in_the_reactive_component(): void
    {
        session()->flash('status', 'Synthetic component status');
        Livewire::test(Bench::class)->call('$refresh')->assertSee('Synthetic component status')->assertSeeHtml('role="status"');
    }

    public function test_bench_and_navigation_render_without_mutation_controls(): void
    {
        $this->actingAs(new GenericUser(['id' => 1]));
        $response = $this->get('/bench');
        $response->assertOk()->assertSee('Bench')->assertSee('No slots configured');
        $this->get('/inventory')->assertOk()->assertSee('No miners recorded.');
        foreach (['workflows', 'reports', 'printers', 'appliance'] as $page) {
            $this->get('/'.$page)->assertOk()->assertSee('Not configured');
        }
        $response->assertDontSee('Start miner')->assertDontSee('Resume miner');
    }
}
