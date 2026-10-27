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
        $run = (object) ['id' => 'synthetic-run', 'state' => 'finalizing', 'outcome' => 'ABORTED', 'safety_state' => 'pending', 'current_target' => true];
        $html = view('livewire.bench', ['benchSlots' => collect([$slot]), 'slotRuns' => collect(['synthetic-slot' => $run]), 'history' => [], 'run' => null, 'leases' => []])->render();
        $this->assertStringContainsString('Replay position', $html);
        $this->assertStringNotContainsString('No slots configured', $html);
        $this->assertStringContainsString('ABORTED', $html);
        $this->assertStringContainsString('Safety pending', $html);
        $this->assertStringContainsString('/workflows?run=synthetic-run', $html);
        $this->assertStringNotContainsString('verified_stopped', $html);
    }

    public function test_a_previous_occupants_verified_stop_is_history_and_the_current_miner_is_unknown(): void
    {
        view()->share('errors', new ViewErrorBag);
        $slot = (object) ['id' => 'reused-slot', 'name' => 'Reused position', 'site_name' => 'Replay garage', 'active_miner_id' => 'current-miner', 'model' => 'S21', 'mac_address' => '02:00:00:00:00:02', 'ip_address' => '192.0.2.2', 'candidate_id' => 'current-candidate', 'conflicted' => false];
        $previous = (object) ['id' => 'previous-run', 'miner_id' => 'previous-miner', 'state' => 'complete', 'outcome' => 'PASS', 'safety_state' => 'verified_stopped', 'current_target' => false];
        $html = view('livewire.bench', ['benchSlots' => collect([$slot]), 'slotRuns' => collect(['reused-slot' => $previous]), 'history' => [], 'run' => null, 'leases' => []])->render();
        $this->assertStringContainsString('Current assigned miner stopped state is unknown.', $html);
        $this->assertStringContainsString('Historical workflow for miner previous-miner', $html);
        $this->assertStringContainsString('Historical safety verified_stopped', $html);
        $this->assertStringContainsString('/workflows?run=previous-run', $html);
        $this->assertStringNotContainsString('Latest slot workflow', $html);
    }
}
