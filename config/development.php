<?php

return [
    'version' => '0.1.0-dev.3',
    'appliance_mode' => (bool) env('TESTBENCH_APPLIANCE_MODE', false),
    'setup_code' => env('TESTBENCH_SETUP_CODE', ''),
    'observation_token' => env('MINER_AGENT_TOKEN', ''),
    'live_enabled' => (bool) env('TESTBENCH_LIVE_ENABLED', false),
];
