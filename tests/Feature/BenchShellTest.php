<?php

namespace Tests\Feature;

use App\Livewire\Bench;
use App\Models\User;
use Livewire\Livewire;
use Tests\Support\ReusesDatabaseSchema;
use Tests\TestCase;

class BenchShellTest extends TestCase
{
    use ReusesDatabaseSchema;

    public function test_layout_shows_the_image_revision_in_the_footer(): void
    {
        $revision = '0123456789abcdef0123456789abcdef01234567';
        config(['app.revision' => $revision]);

        $this->get('/login')->assertOk()
            ->assertSeeInOrder(['</main>', '<footer>', 'Build', '0123456789ab', '</footer>'], false)
            ->assertSeeHtml('title="'.$revision.'"');
    }

    public function test_unversioned_layout_identifies_a_development_build(): void
    {
        $this->get('/login')->assertOk()
            ->assertSeeInOrder(['<footer>', 'Build', 'development', '</footer>'], false);
    }

    public function test_dhcp_default_is_editable_and_refresh_does_not_replace_the_override(): void
    {
        config(['discovery.dhcp_lease_directory' => base_path('tests/Fixtures/dhcp-leases')]);
        Livewire::test(Bench::class)->assertSet('scope', '192.0.2.0/24')
            ->set('scope', '198.51.100.0/28')->call('$refresh')->assertSet('scope', '198.51.100.0/28');
        config(['discovery.dhcp_lease_directory' => '/nonexistent-testbench-dhcp']);
        Livewire::test(Bench::class)->assertSet('scope', '')->assertSee('If empty, enter an IPv4 address');
    }

    public function test_feedback_is_rendered_in_the_reactive_component(): void
    {
        session()->flash('status', 'Synthetic component status');
        Livewire::test(Bench::class)->call('$refresh')->assertSee('Synthetic component status')->assertSeeHtml('role="status"');
    }

    public function test_bench_and_navigation_render_without_mutation_controls(): void
    {
        $this->actingAs(User::create(['name' => 'Synthetic', 'email' => 'bench-shell@example.invalid', 'password' => 'synthetic-password-42']));
        $response = $this->get('/bench');
        $response->assertOk()->assertSee('Bench')->assertSee('No observations recorded.')->assertDontSee('Replay mode');
        $this->get('/inventory')->assertOk()->assertSee('No miners recorded.');
        $this->get('/workflows')->assertOk()->assertSee('No workflows recorded.');
        $this->get('/reports')->assertOk()->assertSee('No reports have been issued.');
        $this->get('/printers')->assertOk()->assertSee('No printers configured.');
        $this->get('/appliance')->assertForbidden();
        $response->assertDontSee('Start miner')->assertDontSee('Resume miner');
    }
}
