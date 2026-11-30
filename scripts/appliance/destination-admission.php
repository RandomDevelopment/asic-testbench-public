<?php

use App\Domain\DestinationDenied;
use App\Domain\DestinationPolicy;
use App\Domain\DestinationPurpose;

foreach (['DestinationDenied', 'DestinationPurpose', 'DestinationAdmission', 'DestinationPolicy'] as $class) {
    $file = __DIR__.'/policy/'.$class.'.php';
    require is_file($file) ? $file : __DIR__.'/../../app/Domain/'.$class.'.php';
}

try {
    $input = json_decode((string) stream_get_contents(STDIN, 32769), true, 16, JSON_THROW_ON_ERROR);
    $purpose = DestinationPurpose::tryFrom($input['purpose']);
    $now = intdiv(hrtime(true), 1000000);
    if ($purpose === DestinationPurpose::Printing) {
        if (count($input['queues']) > 16) {
            throw new DestinationDenied;
        }
        $grants = [];
        foreach ($input['queues'] as $queue => $uri) {
            if (! preg_match('/\A[A-Za-z0-9_-]{1,64}\z/D', (string) $queue)
                || ! preg_match('~\A(ipp|ipps)://([0-9.]+):([1-9][0-9]{0,4})(/[A-Za-z0-9._\~/-]*)\z~D', $uri, $parts)
                || filter_var($parts[2], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false || in_array('..', explode('/', $parts[4]), true)) {
                continue;
            }
            try {
                $policy = new DestinationPolicy([[
                    'purpose' => $purpose, 'host' => $parts[2], 'networks' => [$parts[2].'/32'],
                    'scheme' => $parts[1], 'port' => (int) $parts[3], 'timeout_ms' => 30000, 'max_response_bytes' => 1048576,
                ]], [...$input['denied_networks'], '172.30.88.0/24'], $input['denied_hosts']);
                $admission = $policy->admit($purpose, $uri, [$parts[2]], $now, $now + 30000);
                $grants[] = ($admission->deadlineMs - $admission->startedAtMs).' '.$admission->maxResponseBytes.' '.$queue.' '.$uri;
            } catch (DestinationDenied|InvalidArgumentException) {
                continue;
            }
        }
        echo implode("\n", $grants).($grants === [] ? '' : "\n");
        exit;
    }
    $deadline = $input['deadline_ms'];
    if ($purpose === DestinationPurpose::UpdateMetadata || $purpose === DestinationPurpose::ArtifactAcquisition) {
        $hosts = $purpose === DestinationPurpose::UpdateMetadata
            ? ['api.github.com'] : ['api.github.com', 'release-assets.githubusercontent.com', 'objects.githubusercontent.com'];
        $rules = array_map(static fn (string $host): array => [
            'purpose' => $purpose, 'host' => $host, 'networks' => ['0.0.0.0/1', '128.0.0.0/1', '2000::/3'],
            'scheme' => 'https', 'port' => 443, 'timeout_ms' => $purpose === DestinationPurpose::UpdateMetadata ? 30000 : 300000,
            'max_response_bytes' => $purpose === DestinationPurpose::UpdateMetadata ? 1179648 : 1073872896,
        ], $hosts);
        $policy = new DestinationPolicy($rules);
    } else {
        throw new DestinationDenied;
    }
    $admission = $policy->admit($purpose, $input['uri'], $input['addresses'], $now, $deadline);
    if (isset($input['peer'])) {
        $admission->assertPeer($input['peer'][0], $input['peer'][1], $now);
    }
    echo json_encode(['deadline_ms' => $admission->deadlineMs, 'max_response_bytes' => $admission->maxResponseBytes], JSON_THROW_ON_ERROR);
} catch (Throwable) {
    exit(1);
}
