<?php

return [
    'version' => '0.1.0-dev.1',
    'setup_code' => env('TESTBENCH_SETUP_CODE', ''),
    'observation_token' => env('MINER_AGENT_TOKEN', ''),
    'live_enabled' => (bool) env('TESTBENCH_LIVE_ENABLED', false),
];
