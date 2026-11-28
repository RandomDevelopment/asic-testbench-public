<?php

namespace App\Application;

use App\Domain\WorkflowFailure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class Maintenance
{
    public function assertAvailable(): void
    {
        DB::table('identity_registry')->where('id', 1)->lockForUpdate()->first();
        $control = DB::table('appliance_control')->where('id', 1)->lockForUpdate()->first();
        if ($control === null || $control->state !== 'idle') {
            throw new WorkflowFailure('maintenance_active');
        }
        DB::table('appliance_control')->where('id', 1)->update(['idle_since' => null]);
    }

    /**
     * Call inside a transaction, before acquiring the maintenance lease.
     *
     * @return list<string>
     */
    public function blockers(): array
    {
        $checks = [
            'observation_active' => DB::table('observation_runs')->whereIn('state', ['active', 'safety_attention'])->lockForUpdate()->exists(),
            'workflow_or_safety_attention' => DB::table('workflow_runs')->where(fn ($q) => $q->where('state', '!=', 'complete')->orWhere('safety_state', '!=', 'verified_stopped'))->lockForUpdate()->exists(),
            'incomplete_final_pause' => DB::table('terminal_safety_requests')->where('state', '!=', 'verified_stopped')->lockForUpdate()->exists(),
            'active_or_stale_lease' => DB::table('workflow_lease_claims')->where('state', 'active')->lockForUpdate()->exists(),
            'queue_work' => DB::table('jobs')->lockForUpdate()->exists(),
            'discovery_work' => DB::table('discovery_runs')->whereIn('state', ['pending', 'running'])->lockForUpdate()->exists(),
            'workflow_action' => DB::table('workflow_actions')->whereIn('state', ['pending', 'running', 'unknown'])->lockForUpdate()->exists(),
            'print_or_recovery_work' => DB::table('print_jobs')->whereIn('state', ['requested', 'submitting', 'accepted', 'processing', 'unknown', 'timed_out'])->lockForUpdate()->exists(),
            'missing_report' => DB::table('workflow_runs')->whereNotNull('outcome')->whereNotExists(fn ($q) => $q->selectRaw('1')->from('report_heads')->whereColumn('report_heads.workflow_id', 'workflow_runs.id')->whereNotNull('current_id'))->lockForUpdate()->exists(),
            'report_work' => DB::table('report_versions')->whereRaw('(SELECT COUNT(*) FROM report_artifacts WHERE report_version_id = report_versions.id) < 4')->lockForUpdate()->exists(),
            'backup_work' => DB::table('appliance_backups')->where('state', 'creating')->lockForUpdate()->exists(),
        ];

        return array_keys(array_filter($checks));
    }

    public function acquire(string $owner, int $idleSeconds): int
    {
        return DB::transaction(function () use ($owner, $idleSeconds): int {
            DB::table('identity_registry')->where('id', 1)->lockForUpdate()->first();
            $control = DB::table('appliance_control')->where('id', 1)->lockForUpdate()->first();
            if ($control->owner_id === $owner && $control->state === 'maintenance') {
                return $control->fence;
            }
            $blocked = $this->blockers();
            if ($control->state !== 'idle' || $blocked !== []) {
                DB::table('appliance_control')->where('id', 1)->update(['idle_since' => null]);

                return 0;
            }
            if ($control->idle_since === null) {
                DB::table('appliance_control')->where('id', 1)->update(['idle_since' => now()]);
                if ($idleSeconds > 0) {
                    return 0;
                }
            } elseif (now()->lessThan(Carbon::parse($control->idle_since)->addSeconds($idleSeconds))) {
                return 0;
            }
            $fence = $control->fence + 1;
            DB::table('appliance_control')->where('id', 1)->update(['state' => 'maintenance', 'owner_id' => $owner, 'fence' => $fence]);

            return $fence;
        });
    }

    public function release(string $owner, int $fence): void
    {
        DB::table('appliance_control')->where('id', 1)->where('owner_id', $owner)->where('fence', $fence)->update(['state' => 'idle', 'owner_id' => null, 'idle_since' => null]);
    }
}
