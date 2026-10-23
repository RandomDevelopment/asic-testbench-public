<?php

namespace Tests\Database;

use App\Application\ExactTargets;
use App\Application\FirmwareTransitions;
use App\Application\Workflows;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\WorkflowFixtures;
use Tests\TestCase;
use Tests\Unit\FirmwareDriverTest;

class FirmwareNavigationTest extends TestCase
{
    use WorkflowFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate:fresh', ['--force' => true]);
        Queue::fake();
    }

    public function test_catalog_requires_an_administrator_and_authentication(): void
    {
        $this->get('/firmware-catalog')->assertRedirect('/login');
        $this->actingAs($this->operator())->get('/firmware-catalog')->assertForbidden();
    }

    public function test_an_administrator_can_read_the_catalog(): void
    {
        $this->actingAs($this->operator(true))->get('/firmware-catalog')->assertOk()->assertSee('Firmware catalog');
    }

    public function test_verified_firmware_has_an_operator_timeline_and_safe_download(): void
    {
        $target = $this->workflowTarget(['firmware_family' => 'stock']);
        $run = app(Workflows::class)->create($target['actor'], $target['miner'], $target['slot'], $target['profile'], (string) Str::uuid());
        $manifest = app(FirmwareTransitions::class)->plan($target['actor'], $run, FirmwareDriverTest::request(), (string) Str::uuid());
        $this->assertSame('verified', app(ExactTargets::class)->execute($manifest)['state']);
        $this->actingAs($target['actor'])->get('/workflows?run='.$run)->assertOk()->assertSee('Firmware transition history')->assertSee($manifest);
        $response = $this->get('/workflows/'.$run.'/firmware/diagnostics');
        $response->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff')->assertJsonPath('workflow_id', $run)->assertJsonPath('schema_version', 'firmware-audit-1.0');
        $this->assertStringNotContainsString('encrypted_payload', $response->getContent());
        $this->assertSame(1, DB::table('replay_mutation_effects')->count());
        $this->get('/workflows/'.Str::ulid().'/firmware/diagnostics')->assertNotFound();
    }
}
