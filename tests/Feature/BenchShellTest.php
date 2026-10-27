<?php

namespace Tests\Feature;

use App\Livewire\Bench;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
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
        Artisan::call('migrate:fresh', ['--force' => true]);
        $this->actingAs(User::create(['name' => 'Synthetic', 'email' => 'bench-shell@example.invalid', 'password' => 'synthetic-password-42']));
        $response = $this->get('/bench');
        $response->assertOk()->assertSee('Bench')->assertSee('No slots configured');
        $this->get('/inventory')->assertOk()->assertSee('No miners recorded.');
        $this->get('/workflows')->assertOk()->assertSee('No workflows recorded.');
        $this->get('/reports')->assertOk()->assertSee('No reports have been issued.');
        $this->get('/printers')->assertOk()->assertSee('No printers configured.');
        $this->get('/appliance')->assertOk()->assertSee('Not configured');
        $response->assertDontSee('Start miner')->assertDontSee('Resume miner');
    }
}
