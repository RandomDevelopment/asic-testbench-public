<?php

namespace App\Livewire;

use App\Application\Printing;
use App\Application\Reports;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('components.layouts.app')]
#[Title('Reports')]
class ReportIndex extends Component
{
    use WithPagination;

    #[Locked]
    public string $workflow = '';

    #[Locked]
    public string $expectedCurrent = '';

    public string $printer = '';

    public string $stickerModel = '';

    public string $stickerRating = '';

    public string $owner = '';

    public string $condition = '';

    public string $reason = '';

    public bool $confirmed = false;

    public function inspect(string $workflow): void
    {
        Gate::authorize('report-export');
        $this->workflow = $workflow;
        $this->expectedCurrent = '';
        $this->resetValidation();
    }

    public function edit(): void
    {
        Gate::authorize('report-correction');
        $current = DB::table('report_heads')->where('workflow_id', $this->workflow)->value('current_id');
        abort_unless(is_string($current), 404);
        $data = app(Reports::class)->document(DB::table('report_versions')->where('id', $current)->first());
        $this->expectedCurrent = $current;
        foreach (['stickerModel' => 'sticker_model', 'stickerRating' => 'sticker_hashrate_ths', 'owner' => 'owner', 'condition' => 'visual_condition'] as $property => $field) {
            $this->{$property} = $data['physical_facts'][$field]['value'] === null ? '' : (string) $data['physical_facts'][$field]['value'];
        }
        $this->reason = '';
        $this->confirmed = false;
    }

    public function correct(): void
    {
        $actor = auth()->guard()->user();
        if (! $actor instanceof User) {
            abort(403);
        }
        $this->validate(['confirmed' => 'accepted', 'stickerRating' => 'nullable|numeric|min:0|max:1000000']);
        $nullable = fn (string $value) => trim($value) === '' ? null : trim($value);
        app(Reports::class)->correct($actor, $this->workflow, $this->expectedCurrent, ['sticker_model' => $nullable($this->stickerModel), 'sticker_hashrate_ths' => $this->stickerRating === '' ? null : (float) $this->stickerRating, 'owner' => $nullable($this->owner), 'visual_condition' => $nullable($this->condition)], $this->reason);
        $this->expectedCurrent = '';
        $this->confirmed = false;
        session()->flash('status', 'A corrected report version was recorded. No print was requested.');
    }

    public function printReport(string $report, string $audience): void
    {
        $actor = auth()->guard()->user();
        if (! $actor instanceof User) {
            abort(403);
        }
        abort_unless(in_array($audience, ['customer', 'internal'], true) && DB::table('report_versions')->where('id', $report)->where('workflow_id', $this->workflow)->exists(), 404);
        $artifact = DB::table('report_artifacts')->where('report_version_id', $report)->where('audience', $audience)->where('format', 'pdf')->value('id');
        abort_unless(is_string($artifact), 404);
        $this->validate(['printer' => 'required|ulid|exists:printers,id']);
        $id = app(Printing::class)->request($actor, $this->printer, $artifact);
        session()->flash('status', 'Print request '.$id.' recorded. View Printers for submission status.');
    }

    public function render(): View
    {
        Gate::authorize('report-export');

        return view('livewire.reports', ['printers' => DB::table('printers')->orderBy('name')->get(['id', 'name', 'backend']), 'runs' => DB::table('report_heads')->whereNotNull('current_id')->orderByDesc('current_id')->simplePaginate(50), 'printJobs' => $this->workflow === '' ? [] : DB::table('print_jobs')->join('report_artifacts', 'report_artifacts.id', '=', 'print_jobs.artifact_id')->join('report_versions', 'report_versions.id', '=', 'report_artifacts.report_version_id')->where('report_versions.workflow_id', $this->workflow)->select('print_jobs.*', 'report_versions.version as report_version', 'report_artifacts.audience')->orderBy('print_jobs.id')->get(), 'history' => $this->workflow === '' ? [] : app(Reports::class)->history($this->workflow, 'internal')]);
    }
}
