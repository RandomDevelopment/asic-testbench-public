<?php

return [
    'live_enabled' => env('PRINT_LIVE_ENABLED', false),
    // The installation must review both exclusion lists before enabling live IPP.
    'topology_reviewed' => env('PRINT_TOPOLOGY_REVIEWED', false),
    'denied_networks' => array_values(array_filter(explode(',', (string) env('PRINT_DENIED_NETWORKS', '')))),
    'denied_hosts' => array_values(array_filter(explode(',', (string) env('PRINT_DENIED_HOSTS', '')))),
    'credentials' => [
        'primary' => [
            'username' => env('PRINT_USERNAME', ''),
            'password' => env('PRINT_PASSWORD', ''),
            'uri' => env('PRINT_CREDENTIAL_URI', ''),
        ],
    ],
];
