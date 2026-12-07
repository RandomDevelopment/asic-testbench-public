<?php

return [
    'mode' => 'replay',
    'bootstrap_version' => '1.0.0',
    'update_status' => '/run/testbench-update/status.json',
    'update_preferences' => '/run/testbench-update-preferences/preferences.json',
    'bench_config' => '/run/testbench-bench/config.json',
    'printer_bridge' => '/run/testbench-printer/queue.json',
    'printer_bridge_status' => '/run/testbench-printer/status.json',
    'printer_bridge_gateway' => '172.30.88.1',
    'address_file' => env('APPLIANCE_ADDRESS_FILE', '/run/testbench-network/address.json'),
    'http_port' => (int) env('TESTBENCH_HTTP_PORT', 80),
    'debug_archive' => '/run/testbench-debug/testbench-debug-logs.tar.gz',
    'backup_root' => storage_path('app/private/backups'),
    'candidate_root' => storage_path('app/private/releases'),
    'trusted_keys' => [],
    'revoked_digests' => [],
    'expected_builder' => env('APPLIANCE_EXPECTED_BUILDER', ''),
    'idle_seconds' => 60,
];
