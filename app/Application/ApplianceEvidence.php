<?php

namespace App\Application;

use App\Domain\CanonicalJson;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ApplianceEvidence
{
    /** @param array<string, mixed> $detail */
    public function record(string $id, string $kind, array $detail): string
    {
        $document = CanonicalJson::encode(['at' => now()->format('Y-m-d H:i:s.v'), 'detail' => $detail]);
        $event = (string) Str::ulid();
        DB::table('appliance_events')->insert(['id' => $event, 'operation_id' => $id, 'kind' => $kind, 'document' => $document, 'content_hash' => hash('sha256', $document), 'recorded_at' => now()]);

        return $event;
    }
}
