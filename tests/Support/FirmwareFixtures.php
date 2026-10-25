<?php

namespace Tests\Support;

use App\Application\FirmwareCatalog;
use App\Application\FirmwareTransitions;
use App\Application\Profiles;
use App\Application\Workflows;
use App\Infrastructure\Firmware\ReplayFirmware;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Unit\FirmwareDriverTest;

trait FirmwareFixtures
{
    use WorkflowFixtures;

    protected function firmwareTransition(string $source = 'stock', array $facts = []): array
    {
        $target = $this->workflowTarget($facts + ['firmware_family' => $source]);
        $target['run'] = app(Workflows::class)->create($target['actor'], $target['miner'], $target['slot'], $target['profile'], (string) Str::uuid());
        $target['request'] = FirmwareDriverTest::request($source);
        $target['plan'] = app(ReplayFirmware::class)->driver()->plan($target['request']);
        $target['manifest'] = app(FirmwareTransitions::class)->plan($target['actor'], $target['run'], $target['request'], (string) Str::uuid());

        return $target;
    }

    protected function intakeFirmware(User $actor, ?array $metadata = null, ?string $bytes = null): string
    {
        $file = tempnam(sys_get_temp_dir(), 'firmware-text-');
        file_put_contents($file, $bytes ?? CatalogArtifacts::BYTES);
        try {
            return app(FirmwareCatalog::class)->intake($actor, $metadata ?? CatalogArtifacts::manifest(), $file, true);
        } finally {
            unlink($file);
        }
    }

    protected function catalogTransition(?string $artifact = null, bool $plan = true, array $facts = []): array
    {
        $target = $this->workflowTarget($facts + ['firmware_family' => 'stock']);
        $artifact ??= $this->intakeFirmware($target['actor']);
        $data = config('profiles.defaults');
        $data['firmware_catalog'] = [$artifact];
        $profile = DB::table('profile_versions')->where('id', $target['profile'])->value('profile_id');
        $version = app(Profiles::class)->publish($target['actor'], $profile, $data);
        $run = app(Workflows::class)->create($target['actor'], $target['miner'], $target['slot'], $version, (string) Str::uuid());
        $request = FirmwareDriverTest::request();
        $resolved = app(FirmwareCatalog::class)->resolve($target['actor'], $version, $artifact, 'S21', 'synthetic-board');
        $request['destination'] = $resolved['artifact'];
        $manifest = $plan ? app(FirmwareTransitions::class)->plan($target['actor'], $run, $request, (string) Str::uuid()) : null;

        return $target + compact('artifact', 'version', 'run', 'request', 'manifest', 'resolved');
    }
}
