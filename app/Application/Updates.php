<?php

namespace App\Application;

use App\Domain\CanonicalJson;
use App\Domain\SignedRelease;
use App\Infrastructure\Appliance\ReplayRuntime;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class Updates
{
    public function request(User $actor, string $candidateId): string
    {
        Gate::forUser($actor)->authorize('administrative-configuration');
        app(Releases::class)->verify($candidateId);

        return DB::transaction(function () use ($actor, $candidateId): string {
            DB::table('identity_registry')->where('id', 1)->lockForUpdate()->first();
            $control = DB::table('appliance_control')->where('id', 1)->lockForUpdate()->first();
            $unfinished = DB::table('appliance_updates')->whereNotIn('state', ['complete_replay', 'rolled_back_replay', 'rejected'])->lockForUpdate()->get();
            $failed = $unfinished->count() === 1 ? $unfinished->first() : null;
            $recovering = $control->state === 'maintenance' && $control->recovery_candidate_id === $candidateId && $failed !== null && $failed->state === 'recovery_required' && $failed->id === $control->owner_id && $failed->fence === $control->fence && $failed->step_token === null;
            if ((! $recovering && ($control->state !== 'idle' || $unfinished->isNotEmpty())) || ($recovering && app(Maintenance::class)->blockers() !== [])) {
                throw new RuntimeException('update_already_pending');
            }
            $id = (string) Str::ulid();
            $document = CanonicalJson::encode(['mode' => 'replay', 'previous_manifest' => $control->installed_manifest, 'candidate_id' => $candidateId, 'requested_by' => $actor->getKey()]);
            $fence = $recovering ? $control->fence + 1 : null;
            DB::table('appliance_updates')->insert(['id' => $id, 'state' => $recovering ? 'prefetch' : 'waiting_idle', 'fence' => $fence, 'candidate_id' => $candidateId, 'document' => $document, 'content_hash' => hash('sha256', $document), 'created_by' => $actor->getKey(), 'created_at' => now(), 'updated_at' => now()]);
            if ($recovering) {
                DB::table('appliance_updates')->where('id', $failed->id)->update(['state' => 'rejected', 'updated_at' => now()]);
                DB::table('appliance_control')->where('id', 1)->update(['owner_id' => $id, 'fence' => $fence, 'idle_since' => null]);
                app(ApplianceEvidence::class)->record($failed->id, 'recovery_superseded', ['actor_id' => $actor->getKey(), 'replacement_id' => $id, 'candidate_id' => $candidateId, 'fence' => $fence]);
            }
            app(ApplianceEvidence::class)->record($id, 'update_requested', ['actor_id' => $actor->getKey(), 'mode' => 'replay']);

            return $id;
        });
    }

    public function schedule(User $actor, string $channel, ?string $at): void
    {
        Gate::forUser($actor)->authorize('administrative-configuration');
        Validator::make(['channel' => $channel, 'at' => $at], ['channel' => 'required|in:stable,beta', 'at' => 'nullable|date|after_or_equal:now'])->validate();
        DB::transaction(function () use ($actor, $channel, $at): void {
            DB::table('identity_registry')->where('id', 1)->lockForUpdate()->first();
            $control = DB::table('appliance_control')->where('id', 1)->lockForUpdate()->first();
            if ($control->state !== 'idle' || DB::table('appliance_updates')->whereNotIn('state', ['complete_replay', 'rolled_back_replay', 'rejected'])->exists()) {
                throw new RuntimeException('maintenance_active');
            }
            DB::table('appliance_control')->where('id', 1)->update(['channel' => $channel, 'scheduled_at' => $at]);
            app(ApplianceEvidence::class)->record((string) Str::ulid(), 'update_policy_changed', ['actor_id' => $actor->getKey(), 'channel' => $channel, 'scheduled_at' => $at]);
        });
    }

    /** Each call performs at most one bounded persisted step. */
    public function advance(string $id): void
    {
        $row = DB::table('appliance_updates')->where('id', $id)->first();
        if ($row === null || in_array($row->state, ['complete_replay', 'rolled_back_replay', 'rejected', 'recovery_required'], true)) {
            return;
        }
        if ($row->state === 'waiting_idle') {
            $control = DB::table('appliance_control')->where('id', 1)->first();
            if ($control->scheduled_at !== null && now()->lessThan($control->scheduled_at)) {
                return;
            }
            $fence = app(Maintenance::class)->acquire($id, (int) config('appliance.idle_seconds'));
            if ($fence === 0) {
                return;
            }
            DB::table('appliance_updates')->where('id', $id)->where('state', 'waiting_idle')->update(['fence' => $fence, 'state' => 'prefetch', 'updated_at' => now()]);
            app(ApplianceEvidence::class)->record($id, 'maintenance_acquired', ['fence' => $fence]);

            return;
        }
        $token = (string) Str::uuid();
        $claimed = DB::transaction(function () use ($id, $token): ?\stdClass {
            $control = DB::table('appliance_control')->where('id', 1)->lockForUpdate()->first();
            $row = DB::table('appliance_updates')->where('id', $id)->lockForUpdate()->first();
            if ($row->fence !== $control->fence || $control->owner_id !== $id || $control->state !== 'maintenance' || ($row->step_deadline !== null && now()->lessThan($row->step_deadline))) {
                return null;
            }
            if ($row->step_token !== null) {
                // Reconcile ambiguous interrupted execution through rollback; never repeat activation.
                if ($row->state === 'backup') {
                    app(Backups::class)->reconcile();
                }
                DB::table('appliance_updates')->where('id', $id)->update(['state' => 'rollback', 'step_token' => null, 'step_deadline' => null]);
                app(ApplianceEvidence::class)->record($id, 'step_interrupted', ['state' => $row->state]);

                return null;
            }
            DB::table('appliance_updates')->where('id', $id)->update(['step_token' => $token, 'step_deadline' => now()->addSeconds(30)]);

            return $row;
        });
        if ($claimed === null) {
            return;
        }
        $result = [];
        $manifest = null;
        $backupId = $claimed->backup_id;
        try {
            if ($claimed->state === 'rollback') {
                $previous = CanonicalJson::decode($claimed->document)['previous_manifest'];
                if ($backupId !== null) {
                    $snapshot = app(Backups::class)->verify($backupId);
                    if ($snapshot['metadata']['installed_manifest'] !== $previous) {
                        throw new RuntimeException('rollback_backup_target_mismatch');
                    }
                }
                if ($previous !== null) {
                    $saved = DB::table('release_candidates')->where('manifest_hash', $previous)->first();
                    if ($saved === null) {
                        throw new RuntimeException('rollback_manifest_unavailable');
                    }
                    app(Releases::class)->verify($saved->id, installedRollback: true);
                }
                $manifestHash = $previous;
            } else {
                $manifest = app(Releases::class)->verify($claimed->candidate_id);
                $manifestHash = hash('sha256', CanonicalJson::encode($manifest));
            }
            if ($claimed->state === 'backup') {
                $actor = User::query()->findOrFail($claimed->created_by);
                $backupId = app(Backups::class)->create($actor, 'pre_update', $id, $claimed->fence);
                app(Backups::class)->verify($backupId);
                $result = ['backup_id' => $backupId, 'verified' => true, 'mode' => 'replay'];
            } elseif ($claimed->state !== 'commit') {
                $result = app(ReplayRuntime::class)->step($claimed->state, ['id' => $id, 'fence' => $claimed->fence, 'manifest_hash' => $manifestHash]);
                if (($result['verified'] ?? null) !== true || ($result['mode'] ?? null) !== 'replay' || ($result['deployed'] ?? null) !== false || ($result['operation_id'] ?? null) !== $id || ($result['fence'] ?? null) !== $claimed->fence || ($result['manifest_hash'] ?? null) !== $manifestHash) {
                    throw new RuntimeException('invalid_runtime_result');
                }
            }
            $next = match ($claimed->state) {
                'prefetch' => 'quiesce', 'quiesce' => 'backup', 'backup' => 'migrate', 'migrate' => 'health', 'health' => 'commit', 'commit' => 'complete_replay', 'rollback' => 'rolled_back_replay',
            };
        } catch (Throwable) {
            $next = $claimed->state === 'rollback' ? 'recovery_required' : 'rollback';
            $result = ['reason' => 'step_failed', 'state' => $claimed->state, 'mode' => 'replay'];
        }
        DB::transaction(function () use ($id, $token, $claimed, $backupId, $next, $result, $manifest): void {
            $control = DB::table('appliance_control')->where('id', 1)->lockForUpdate()->first();
            $current = DB::table('appliance_updates')->where('id', $id)->lockForUpdate()->first();
            if ($current->step_token !== $token || $control->owner_id !== $id || $control->fence !== $claimed->fence) {
                return;
            }
            DB::table('appliance_updates')->where('id', $id)->update(['state' => $next, 'backup_id' => $backupId, 'step_token' => null, 'step_deadline' => null, 'updated_at' => now()]);
            app(ApplianceEvidence::class)->record($id, 'update_step', ['from' => $claimed->state, 'to' => $next, 'evidence' => $result]);
            if ($next === 'complete_replay') {
                DB::table('appliance_control')->where('id', 1)->update(['installed_manifest' => hash('sha256', CanonicalJson::encode($manifest)), 'installed_version' => $manifest['version'], 'recovery_candidate_id' => null, 'minimum_sequence' => max($control->minimum_sequence, $manifest['sequence']), 'minimum_version' => SignedRelease::compareVersions($manifest['version'], $control->minimum_version) > 0 ? $manifest['version'] : $control->minimum_version]);
            }
            if (in_array($next, ['complete_replay', 'rolled_back_replay'], true)) {
                app(Maintenance::class)->release($id, $claimed->fence);
            }
        });
    }
}
