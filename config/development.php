<?php

return [
    'version' => '0.1.0-dev.6',
    'appliance_mode' => (bool) env('TESTBENCH_APPLIANCE_MODE', false),
    'setup_code' => env('TESTBENCH_SETUP_CODE', ''),
    'observation_token' => env('MINER_AGENT_TOKEN', ''),
    'bench_enabled' => (bool) env('TESTBENCH_BENCH_ENABLED', false),
    'live_enabled' => (bool) env('TESTBENCH_LIVE_ENABLED', false),
];
