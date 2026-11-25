<?php

return [
    'dhcp_lease_directory' => env('DISCOVERY_DHCP_LEASE_DIRECTORY', '/run/systemd/netif/leases'),
    'queue' => env('DISCOVERY_QUEUE'),
];
