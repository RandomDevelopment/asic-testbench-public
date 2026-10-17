<?php

use App\Domain\TestTiming;

return [
    'defaults' => [
        'firmware_catalog' => [],
        'pools' => [],
        'worker_template' => '{{miner}}',
        'settings' => [],
        'report_template' => 'standard',
        'test_policy' => TestTiming::defaults(),
        'print_default' => false,
        'final_state' => 'paused',
    ],
    'names' => ['MegaMiner', 'Random Development', 'Generic/custom'],
];
