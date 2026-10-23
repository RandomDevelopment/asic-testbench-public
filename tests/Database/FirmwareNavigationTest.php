<?php

namespace Tests\Database;

use App\Application\ExactTargets;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\FirmwareFixtures;
use Tests\Support\ReusesDatabaseSchema;
use Tests\TestCase;

class FirmwareNavigationTest extends TestCase
{
    use FirmwareFixtures;
    use ReusesDatabaseSchema;

    protected function setUp(): void
    {
        parent::setUp();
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
        $target = $this->firmwareTransition();
        $run = $target['run'];
        $manifest = $target['manifest'];
        $this->assertSame('verified', app(ExactTargets::class)->execute($manifest)['state']);
        $this->actingAs($target['actor'])->get('/workflows?run='.$run)->assertOk()->assertSee('Firmware transition history')->assertSee($manifest);
        $response = $this->get('/workflows/'.$run.'/firmware/diagnostics');
        $response->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff')->assertJsonPath('workflow_id', $run)->assertJsonPath('schema_version', 'firmware-audit-1.0');
        $this->assertStringNotContainsString('encrypted_payload', $response->getContent());
        $this->assertSame(1, DB::table('replay_mutation_effects')->count());
        $this->get('/workflows/'.Str::ulid().'/firmware/diagnostics')->assertNotFound();
    }
}
