<?php

namespace App\Infrastructure\Printing;

use App\Application\Printing;
use Illuminate\Validation\ValidationException;

class PrinterDiscovery
{
    /** @return array{printers: list<array{name: string, model: string, uri: string}>, error: ?string} */
    public function scan(): array
    {
        $socket = @stream_socket_client('unix:///run/testbench-printer/discovery.sock', timeout: 1);
        if ($socket === false) {
            return ['printers' => [], 'error' => 'The appliance printer discovery service is unavailable.'];
        }

        try {
            stream_set_timeout($socket, 12);
            $response = stream_get_contents($socket, 262145);
            $timedOut = stream_get_meta_data($socket)['timed_out'];
        } finally {
            fclose($socket);
        }

        if ($timedOut) {
            return ['printers' => [], 'error' => 'The appliance printer scan timed out.'];
        }
        $data = is_string($response) && strlen($response) <= 262144 ? json_decode($response, true) : null;
        if (! is_array($data['printers'] ?? null)) {
            return ['printers' => [], 'error' => 'The appliance printer discovery service returned an invalid response.'];
        }

        $printers = [];
        foreach ($data['printers'] as $printer) {
            if (! is_string($printer['name'] ?? null) || ! is_string($printer['model'] ?? null) || ! is_string($printer['uri'] ?? null)) {
                continue;
            }
            try {
                app(Printing::class)->configuration([
                    'name' => $printer['name'],
                    'uri' => $printer['uri'],
                    'backend' => 'direct_ipp',
                    'replay_scenario' => 'ready',
                ]);
            } catch (ValidationException) {
                continue;
            }
            $printers[] = ['name' => $printer['name'], 'model' => $printer['model'], 'uri' => $printer['uri']];
        }

        return ['printers' => $printers, 'error' => is_string($data['error'] ?? null) ? $data['error'] : null];
    }
}
