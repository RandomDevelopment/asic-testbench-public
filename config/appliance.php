<?php

return [
    'mode' => 'replay',
    'bootstrap_version' => '1.0.0',
    'backup_key' => env('APPLIANCE_BACKUP_KEY', ''),
    'backup_root' => storage_path('app/private/backups'),
    'candidate_root' => storage_path('app/private/releases'),
    'trusted_keys' => [],
    'revoked_digests' => [],
    'expected_builder' => env('APPLIANCE_EXPECTED_BUILDER', ''),
    'idle_seconds' => 60,
];
