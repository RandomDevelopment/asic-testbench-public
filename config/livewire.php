<?php

return [
    'temporary_file_upload' => [
        // Catalog bytes and original-filename metadata must never follow public or remote defaults.
        'disk' => 'firmware-temporary',
        'directory' => 'livewire-tmp',
        'rules' => ['required', 'file', 'max:12288'],
        'middleware' => ['auth', 'can:administrative-configuration', 'throttle:60,1'],
        'preview_mimes' => [],
    ],
];
