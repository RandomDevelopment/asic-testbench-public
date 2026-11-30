<?php

namespace App\Domain;

enum DestinationPurpose: string
{
    case MinerRead = 'miner_read';
    case MinerMutation = 'miner_mutation';
    case ArtifactAcquisition = 'artifact_acquisition';
    case Printing = 'printing';
    case UpdateMetadata = 'update_metadata';

    /** @return list<string> */
    public function schemes(): array
    {
        return match ($this) {
            self::MinerRead => ['http', 'https', 'tcp', 'ws'],
            self::MinerMutation => ['http', 'https', 'tcp'],
            self::Printing => ['ipp', 'ipps'],
            self::ArtifactAcquisition, self::UpdateMetadata => ['https'],
        };
    }
}
