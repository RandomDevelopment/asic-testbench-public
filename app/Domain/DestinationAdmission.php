<?php

namespace App\Domain;

final readonly class DestinationAdmission
{
    /** @param non-empty-list<string> $addresses */
    public function __construct(
        public DestinationPurpose $purpose,
        public string $scheme,
        public string $host,
        public int $port,
        public array $addresses,
        public int $startedAtMs,
        public int $deadlineMs,
        public int $maxResponseBytes,
    ) {}

    public function remainingMs(int $nowMs): int
    {
        if ($nowMs < $this->startedAtMs || $nowMs >= $this->deadlineMs) {
            throw new DestinationDenied;
        }

        return $this->deadlineMs - $nowMs;
    }

    public function assertPeer(string $address, int $port, int $nowMs): void
    {
        $this->remainingMs($nowMs);
        if ($port !== $this->port || ! in_array(DestinationPolicy::address($address), $this->addresses, true)) {
            throw new DestinationDenied;
        }
    }

    public function assertResponse(int $status, int $receivedBytes, int $nowMs): void
    {
        $this->remainingMs($nowMs);
        if ($status < 200 || $status >= 300 || $receivedBytes < 0 || $receivedBytes > $this->maxResponseBytes) {
            throw new DestinationDenied;
        }
    }
}
