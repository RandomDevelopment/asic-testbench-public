<?php

namespace Tests\Feature;

use Illuminate\Support\ViewErrorBag;
use Tests\TestCase;

class BenchRenderingTest extends TestCase
{
    public function test_populated_bench_shows_the_slot_and_independent_workflow_safety(): void
    {
        view()->share('errors', new ViewErrorBag);
        $slot = (object) ['id' => 'synthetic-slot', 'name' => 'Replay position', 'site_name' => 'Replay garage', 'active_miner_id' => 'synthetic-miner', 'model' => 'S21', 'mac_address' => '02:00:00:00:00:01', 'ip_address' => '192.0.2.1', 'decision_id' => 'reviewed-decision', 'candidate_id' => 'synthetic-candidate', 'conflicted' => false];
        $run = (object) ['id' => 'synthetic-run', 'state' => 'finalizing', 'outcome' => 'ABORTED', 'safety_state' => 'pending'];
        $html = view('livewire.bench', ['slots' => collect([$slot]), 'slotRuns' => collect(['synthetic-slot' => $run]), 'history' => [], 'run' => null, 'leases' => []])->render();
        $this->assertStringContainsString('Replay position', $html);
        $this->assertStringNotContainsString('No slots configured', $html);
        $this->assertStringContainsString('ABORTED', $html);
        $this->assertStringContainsString('Safety pending', $html);
        $this->assertStringContainsString('/workflows?run=synthetic-run', $html);
        $this->assertStringNotContainsString('verified_stopped', $html);
    }
}
