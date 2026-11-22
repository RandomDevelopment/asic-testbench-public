<?php

namespace Tests\Database;

use App\Application\ExactTargets;
use App\Application\Profiles;
use App\Domain\TargetManifest;
use App\Livewire\Inventory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Support\ReusesDatabaseSchema;
use Tests\Support\WorkflowFixtures;
use Tests\TestCase;

class ProfileSettingsTest extends TestCase
{
    use ReusesDatabaseSchema;
    use WorkflowFixtures;

    public function test_frozen_profile_settings_reach_verified_replay_without_losing_false(): void
    {
        Queue::fake();
        $target = $this->workflowTarget();
        $profiles = app(Profiles::class);
        $data = config('profiles.defaults');
        $data['settings'] = ['ignore_broken_sensors' => false];
        $profile = $profiles->create($target['actor'], 'Replay settings', $data);
        $version = DB::table('profile_versions')->where('profile_id', $profile)->sole();
        $this->assertSame(3, $version->schema_version);
        $original = $version->configuration;

        Livewire::actingAs($target['actor'])->test(Inventory::class)
            ->set('candidate', $target['candidate'])->call('review')
            ->assertViewHas('profiles', fn ($versions) => $versions->pluck('id')->contains($target['profile']) && $versions->pluck('id')->contains($version->id))
            ->set('workflowSlot', $target['slot'])->set('workflowProfile', $version->id)
            ->call('startAttempt')->assertHasNoErrors();
        $run = DB::table('workflow_runs')->sole();
        $this->assertSame($version->id, $run->profile_version_id);
        $data['settings']['ignore_broken_sensors'] = true;
        $newVersion = $profiles->publish($target['actor'], $profile, $data);
        $this->assertTrue($profiles->configuration($newVersion)['settings']['ignore_broken_sensors']);
        $settings = $profiles->configuration($run->profile_version_id)['settings'];
        $this->assertSame(['ignore_broken_sensors' => false], $settings);

        $targets = app(ExactTargets::class);
        $manifest = $targets->plan($target['actor'], $run->id, 'settings_apply', $settings, (string) Str::uuid());
        $this->assertSame('verified', $targets->execute($manifest)['state']);
        $state = json_decode(DB::table('replay_target_states')->where('workflow_id', $run->id)->value('state'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($settings, $state['settings']);
        $this->assertSame(TargetManifest::payloadHash($settings, (string) config('app.key')), $state['settings_hash']);
        $this->assertSame($original, DB::table('profile_versions')->where('id', $version->id)->value('configuration'));
    }

    public function test_profile_settings_reject_unsupported_fields_and_preserve_legacy_validators(): void
    {
        $data = config('profiles.defaults');
        foreach ([['ignore_broken_sensors' => 'false'], ['ignore_broken_sensors' => 0], ['ignore_broken_sensors' => null], ['ignore_broken_fans' => false], ['ignore_broken_sensors' => false, 'extra' => true], 'invalid'] as $settings) {
            $data['settings'] = $settings;
            try {
                Profiles::validate($data, 3);
                $this->fail('An unsupported setting was accepted.');
            } catch (ValidationException $failure) {
                $this->assertArrayHasKey('settings', $failure->errors());
            }
        }
        foreach ([1, 2] as $schema) {
            $legacy = config('profiles.defaults');
            if ($schema === 1) {
                $legacy['test_policy'] = ['duration_seconds' => 1800];
            }
            Profiles::validate($legacy, $schema);
            $legacy['settings'] = ['ignore_broken_sensors' => false];
            try {
                Profiles::validate($legacy, $schema);
                $this->fail('A legacy settings contract changed.');
            } catch (ValidationException $failure) {
                $this->assertArrayHasKey('settings', $failure->errors());
            }
        }
    }
}
