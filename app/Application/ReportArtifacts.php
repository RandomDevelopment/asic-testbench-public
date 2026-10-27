<?php

namespace App\Application;

use App\Domain\TextReport;
use App\Infrastructure\Reporting\PdfReport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

class ReportArtifacts
{
    public function pending(string $workflowId): bool
    {
        return DB::table('report_versions')->where('workflow_id', $workflowId)->whereRaw('(SELECT COUNT(*) FROM report_artifacts WHERE report_version_id = report_versions.id) < 4')->exists();
    }

    public function render(string $workflowId): void
    {
        foreach (DB::table('report_versions')->where('workflow_id', $workflowId)->orderBy('version')->cursor() as $row) {
            $data = app(Reports::class)->document($row);
            foreach (['customer', 'internal'] as $audience) {
                foreach (['text', 'pdf'] as $format) {
                    $existing = DB::table('report_artifacts')->where('report_version_id', $row->id)->where('audience', $audience)->where('format', $format)->first();
                    if ($existing !== null) {
                        $this->bytes($existing);

                        continue;
                    }
                    $bytes = $format === 'text' ? TextReport::render($data, $audience) : app(PdfReport::class)->render($data, $audience);
                    DB::table('report_artifacts')->insertOrIgnore(['id' => (string) Str::ulid(), 'report_version_id' => $row->id, 'audience' => $audience, 'format' => $format, 'template_version' => $data['templates'][$format], 'snapshot_sha256' => $row->content_hash, 'content_hash' => hash('sha256', $bytes), 'byte_count' => strlen($bytes), 'payload' => base64_encode($bytes), 'created_at' => now()->format('Y-m-d H:i:s.v')]);
                    $stored = DB::table('report_artifacts')->where('report_version_id', $row->id)->where('audience', $audience)->where('format', $format)->first();
                    if ($this->bytes($stored) !== $bytes) {
                        throw new InvalidArgumentException('Renderer changed bytes without a template version change.');
                    }
                }
            }
        }
    }

    public function bytes(\stdClass $artifact): string
    {
        $row = DB::table('report_versions')->where('id', $artifact->report_version_id)->first();
        abort_unless($row !== null, 404);
        $data = app(Reports::class)->document($row);
        $bytes = base64_decode($artifact->payload, true);
        if (! in_array($artifact->audience, ['customer', 'internal'], true) || ! in_array($artifact->format, ['text', 'pdf'], true) || $artifact->template_version !== $data['templates'][$artifact->format] || $artifact->snapshot_sha256 !== $row->content_hash || $bytes === false || strlen($bytes) !== $artifact->byte_count || ! hash_equals($artifact->content_hash, hash('sha256', $bytes))) {
            throw new InvalidArgumentException('Report artifact failed integrity verification.');
        }

        return $bytes;
    }
}
