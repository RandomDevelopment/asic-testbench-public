<?php

namespace App\Http\Controllers;

use Symfony\Component\HttpFoundation\StreamedResponse;

class ApplianceDebugLogsController
{
    public function __invoke(): StreamedResponse
    {
        $archive = @fopen((string) config('appliance.debug_archive'), 'rb');
        abort_if($archive === false, 404);

        return response()->streamDownload(static function () use ($archive): void {
            try {
                fpassthru($archive);
            } finally {
                fclose($archive);
            }
        }, 'testbench-debug-logs.tar.gz', [
            'Cache-Control' => 'private, no-store',
            'Content-Type' => 'application/gzip',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
