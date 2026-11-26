<?php

return [
    'mode' => 'replay',
    'bootstrap_version' => '1.0.0',
    'update_status' => '/run/testbench-update/status.json',
    'update_preferences' => '/run/testbench-update-preferences/preferences.json',
    'debug_archive' => '/run/testbench-debug/testbench-debug-logs.tar.gz',
    'backup_root' => storage_path('app/private/backups'),
    'candidate_root' => storage_path('app/private/releases'),
    'trusted_keys' => [],
    'revoked_digests' => [],
    'expected_builder' => env('APPLIANCE_EXPECTED_BUILDER', ''),
    'idle_seconds' => 60,
];
