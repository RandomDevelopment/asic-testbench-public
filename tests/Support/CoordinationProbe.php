<?php

namespace Tests\Support;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

// Synthetic durable work belongs to this test fixture, not the future workflow schema.
class CoordinationProbe implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 10;

    public function __construct(public string $id, public bool $fail = false) {}

    public function handle(): void
    {
        if ($this->fail) {
            throw new \RuntimeException('Synthetic retry probe');
        }
        DB::transaction(function () {
            $row = DB::table('coordination_probes')->where('id', $this->id)->lockForUpdate()->first();
            if ($row && ! $row->completed) {
                DB::table('coordination_probes')->where('id', $this->id)->update(['completed' => true, 'effects' => $row->effects + 1]);
            }
        });
    }
}
