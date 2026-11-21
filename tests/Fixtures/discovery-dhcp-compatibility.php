<?php

// Run with the actual DiscoveryScope.php and DhcpNetwork.php paths as arguments.
require $argv[1];
require $argv[2];

use App\Domain\DiscoveryScope;
use App\Infrastructure\DhcpNetwork;

$checks = 0;
$failures = [];
$check = static function (string $case, mixed $expected, mixed $actual) use (&$checks, &$failures): void {
    $checks++;
    if ($actual !== $expected) {
        $failures[] = ['case' => $case, 'expected' => $expected, 'actual' => $actual];
    }
};

foreach ([16 => '192.0.2.0/28', 17 => '192.0.2.0-16', 256 => '192.0.2.0/24'] as $count => $input) {
    $scope = new DiscoveryScope($input, 5000);
    $saved = array_map(static fn (int $index): string => '192.0.2.'.$index, range(0, $count - 1));
    $bounds = ['start' => '192.0.2.0', 'end' => '192.0.2.'.($count - 1)];
    $check("legacy $count exact list", true, $scope->matches($saved));
    $check("scope $count count", $count, $scope->count);
    $check("compact $count bounds", $bounds, $scope->bounds());
    $check("compact $count matching", true, $scope->matches($bounds));

    $reordered = $duplicate = $wrong = $sparse = $typed = $invalid = $saved;
    [$reordered[0], $reordered[1]] = [$reordered[1], $reordered[0]];
    $duplicate[1] = $duplicate[0];
    $wrong[$count - 1] = '192.0.3.0';
    unset($sparse[0]);
    $sparse[$count] = '192.0.2.0';
    $typed[0] = 0;
    $invalid[0] = 'not-an-ip';
    foreach ([
        'missing last' => array_slice($saved, 0, -1),
        'extra address' => [...$saved, '192.0.3.0'],
        'reordered' => $reordered,
        'duplicate' => $duplicate,
        'wrong endpoint' => $wrong,
        'non-list keys' => $sparse,
        'non-string address' => $typed,
        'invalid address' => $invalid,
        'missing compact end' => ['start' => $bounds['start']],
        'wrong compact end' => ['start' => $bounds['start'], 'end' => '192.0.3.0'],
    ] as $kind => $malformed) {
        $check("malformed $count $kind", false, $scope->matches($malformed));
    }
}

foreach ([
    ['192.0.2.143/23', '192.0.2.0', '192.0.3.255', 512],
    ['10.0.0.20-10.0.1.50', '10.0.0.20', '10.0.1.50', 287],
    ['255.255.255.255/0', '0.0.0.0', '255.255.255.255', 4294967296],
] as [$input, $first, $last, $count]) {
    $scope = new DiscoveryScope($input, 5000);
    $check("manual $input count", $count, $scope->count);
    $check("manual $input compact matching", true, $scope->matches(['start' => $first, 'end' => $last]));
    $check("manual $input first cursor", $first, $scope->addressAt(0));
    $check("manual $input last cursor", $last, $scope->addressAt($count - 1));
}

$scope = new DiscoveryScope('192.0.2.0/24', 5000);
foreach (['192.0.2.0' => true, '192.0.2.255-192.0.3.1' => true, '192.0.3.0' => false] as $input => $expected) {
    $other = new DiscoveryScope($input, 5000);
    $check("overlap $input", $expected, $scope->overlaps($other));
    $check("reverse overlap $input", $expected, $other->overlaps($scope));
}

$directory = sys_get_temp_dir().'/discovery-dhcp-regression-'.bin2hex(random_bytes(8));
mkdir($directory, 0700);
try {
    $network = new DhcpNetwork;
    foreach ([
        '255.255.255.0' => '192.0.2.0/24',
        '255.255.255.255' => '192.0.2.143/32',
        '255.255.254.0' => '',
    ] as $mask => $expected) {
        file_put_contents($directory.'/2', "# Synthetic lease\nADDRESS=192.0.2.143\nNETMASK=$mask\n");
        $check("automatic DHCP mask $mask", $expected, $network->scope($directory));
        if ($expected !== '') {
            $derived = new DiscoveryScope($expected, 5000);
            $check("automatic DHCP $expected compact matching", true, $derived->matches($derived->bounds()));
        }
    }
} finally {
    unlink($directory.'/2');
    rmdir($directory);
}

echo json_encode(['checks' => $checks, 'failures' => $failures, 'failed' => count($failures)], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL;
exit($failures === [] ? 0 : 1);
